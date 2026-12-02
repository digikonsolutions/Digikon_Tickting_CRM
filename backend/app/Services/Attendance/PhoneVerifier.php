<?php

namespace App\Services\Attendance;

use App\Models\AttendanceChallenge;
use App\Models\AttendancePhone;
use App\Models\AttendancePhoneExemption;
use App\Models\User;
use Cose\Algorithms;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Phone confirmation with passkeys (WebAuthn). The phone unlocks its key with the owner's fingerprint, face or screen
 * lock and signs a one-time challenge; the server checks the signature against the public key saved at set-up. No
 * biometric ever reaches the server, so it cannot know whose finger was used. See docs/thumb-attendance-plan.md.
 */
class PhoneVerifier
{
    /** The device the browser must ask: its built-in unlock, with the owner verified. */
    private const VERIFY = AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED;

    private ?SerializerInterface $serializer = null;

    /* ------------------------------------------------------------- set-up */

    /**
     * A person may set up only a few new devices a day (switched-off ones count), so a stolen session cannot keep adding
     * devices and an employee cannot flood the administrators with approvals.
     */
    public function ensureCanRegister(User $user, string $kind): void
    {
        $limit = max(1, (int) config('attendance.passkey.max_new_per_day', 3));
        $recent = AttendancePhone::query()->where('user_id', $user->id)->ofKind($kind)->where('created_at', '>=', now()->subDay())->count();
        if ($recent >= $limit) {
            throw ValidationException::withMessages([$kind => ['You have set up '.($kind === 'computer' ? 'work computers' : 'phones')." {$recent} times today, which is the limit. Try again tomorrow or ask an administrator."]]);
        }
    }

    /** @return array{challenge_id: int, options: array<string, mixed>} */
    public function registrationOptions(User $user, string $kind = 'phone'): array
    {
        $challenge = $this->newChallenge($user, 'register', null);

        return ['challenge_id' => $challenge->id, 'options' => $this->json($this->creationOptions($user, $challenge, $kind))];
    }

    /**
     * Saves a new phone as waiting for approval.
     *
     * @param  array<string, mixed>  $credential  what the browser answered
     */
    public function register(User $user, int $challengeId, array $credential, string $label, string $kind = 'phone'): AttendancePhone
    {
        $challenge = $this->openChallenge($user, $challengeId, 'register', null);
        try {
            $answer = $this->read($credential);
            if ($challenge === null || ! $answer->response instanceof AuthenticatorAttestationResponse) {
                throw new \RuntimeException('Not a set-up answer for an open challenge.');
            }
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($answer->response, $this->creationOptions($user, $challenge, $kind), $this->rpId());
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages([$kind => [$kind === 'computer' ? 'The computer could not be set up. Start again, and confirm with Windows Hello, Touch ID or your computer PIN.' : 'The phone could not be set up. Start again, and confirm with your fingerprint, face or screen lock.']]);
        }

        return DB::transaction(function () use ($user, $challenge, $record, $label, $kind): AttendancePhone {
            $this->useChallenge($challenge->id);
            $hash = hash('sha256', $record->publicKeyCredentialId);
            if (AttendancePhone::query()->where('credential_hash', $hash)->exists()) {
                throw ValidationException::withMessages([$kind => [$kind === 'computer' ? 'This computer is already set up.' : 'This phone is already set up.']]);
            }
            // Only the newest request waits for approval.
            AttendancePhone::query()->where('user_id', $user->id)->ofKind($kind)->waiting()->update(['revoked_at' => now(), 'revoke_reason' => 'Replaced by a newer set-up']);

            return AttendancePhone::query()->create([
                'user_id' => $user->id, 'kind' => $kind, 'credential_hash' => $hash, 'record' => $this->serializer()->serialize($record, 'json'),
                'label' => mb_substr($label, 0, 120), 'backup_eligible' => (bool) $record->backupEligible, 'backed_up' => (bool) $record->backupStatus,
            ]);
        });
    }

    /* ------------------------------------------------------------ punching */

    /** @return array{challenge_id: int, options: array<string, mixed>}|null null when there is no approved phone */
    public function punchOptions(User $user, string $action, string $kind = 'phone'): ?array
    {
        $phones = AttendancePhone::query()->where('user_id', $user->id)->ofKind($kind)->usable()->get();
        if ($phones->isEmpty()) {
            return null;
        }
        $challenge = $this->newChallenge($user, 'punch', $action);
        $options = $this->requestOptions($challenge, $phones->map(fn (AttendancePhone $p) => $this->record($p))->all());

        return ['challenge_id' => $challenge->id, 'options' => $this->json($options)];
    }

    /**
     * Checks a phone's answer without using the challenge up: that happens when the punch is saved (`consume`), so a
     * punch that first needs a note or a reason still needs only one touch.
     *
     * @param  array<string, mixed>  $proof  {challenge_id, credential}
     * @return array{phone: AttendancePhone, record: CredentialRecord, challenge_id: int, attachment: ?string}|null
     */
    public function verify(User $user, string $action, array $proof, string $kind = 'phone'): ?array
    {
        try {
            $challenge = $this->openChallenge($user, (int) ($proof['challenge_id'] ?? 0), 'punch', $action);
            $credential = $proof['credential'] ?? null;
            if ($challenge === null || ! is_array($credential)) {
                return null;
            }
            $answer = $this->read($credential);
            if (! $answer->response instanceof AuthenticatorAssertionResponse) {
                return null;
            }
            $phone = AttendancePhone::query()->where('user_id', $user->id)->ofKind($kind)->usable()->where('credential_hash', hash('sha256', $answer->rawId))->first();
            if ($phone === null) {
                return null;
            }
            $record = $this->record($phone);
            $updated = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                ->check($record, $answer->response, $this->requestOptions($challenge, [$record]), $this->rpId(), $record->userHandle);
            $attachment = $credential['authenticatorAttachment'] ?? null;

            return [
                'phone' => $phone, 'record' => $updated, 'challenge_id' => $challenge->id,
                // Reported by the browser, so it describes and never decides.
                'attachment' => in_array($attachment, ['platform', 'cross-platform'], true) ? $attachment : null,
            ];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Uses the challenge up and remembers the phone's new state. Call inside the punch's transaction. */
    public function consume(array $verified): void
    {
        $this->useChallenge($verified['challenge_id']);
        $record = $verified['record'];
        $verified['phone']->forceFill([
            'record' => $this->serializer()->serialize($record, 'json'), 'backed_up' => (bool) $record->backupStatus, 'last_used_at' => now(),
        ])->save();
    }

    /* ----------------------------------------------------------- questions */

    public function exemption(User $user, string $kind = 'phone'): ?AttendancePhoneExemption
    {
        return AttendancePhoneExemption::query()->where('user_id', $user->id)->where('kind', $kind)->active(AttendancePolicy::for($user)->today())->latest('id')->first();
    }

    /** Where this person stands: exempt, ready (approved phone), pending (waiting) or none. */
    public function status(User $user, string $kind = 'phone'): string
    {
        if ($this->exemption($user, $kind) !== null) {
            return 'exempt';
        }
        $phones = AttendancePhone::query()->where('user_id', $user->id)->ofKind($kind)->whereNull('revoked_at')->get();

        return $phones->contains(fn (AttendancePhone $p) => $p->approved_at !== null) ? 'ready' : ($phones->isEmpty() ? 'none' : 'pending');
    }

    /* -------------------------------------------------------------- pieces */

    private function creationOptions(User $user, AttendanceChallenge $challenge, string $kind = 'phone'): PublicKeyCredentialCreationOptions
    {
        $existing = AttendancePhone::query()->where('user_id', $user->id)->ofKind($kind)->whereNull('revoked_at')->get()
            ->map(fn (AttendancePhone $p) => $this->descriptor($this->record($p)))->all();

        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create((string) config('attendance.passkey.name'), $this->rpId()),
            // An opaque handle: nothing that identifies the person is stored on the phone beside their sign-in name.
            PublicKeyCredentialUserEntity::create($user->email, hash_hmac('sha256', ($kind === 'computer' ? 'attendance-computer|' : 'attendance-phone|').$user->id, (string) config('app.key'), true), $user->name),
            Base64UrlSafe::decodeNoPadding($challenge->challenge),
            [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            AuthenticatorSelectionCriteria::create(
                AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_PLATFORM,
                self::VERIFY,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $existing,
            $this->seconds() * 1000,
        );
    }

    /** @param list<CredentialRecord> $records */
    private function requestOptions(AttendanceChallenge $challenge, array $records): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            Base64UrlSafe::decodeNoPadding($challenge->challenge),
            $this->rpId(),
            array_map(fn (CredentialRecord $r) => $this->descriptor($r), $records),
            self::VERIFY,
            $this->seconds() * 1000,
        );
    }

    private function descriptor(CredentialRecord $record): PublicKeyCredentialDescriptor
    {
        // "hybrid" lets a laptop's browser offer the QR code, so the phone can confirm a punch started there.
        return PublicKeyCredentialDescriptor::create($record->type, $record->publicKeyCredentialId, array_values(array_unique([...$record->transports, 'internal', 'hybrid'])));
    }

    private function newChallenge(User $user, string $purpose, ?string $action): AttendanceChallenge
    {
        // Old ones are tidied here, so nothing depends on a scheduled job.
        AttendanceChallenge::query()->where('user_id', $user->id)->where('expires_at', '<', now()->subHour())->delete();

        return AttendanceChallenge::query()->create([
            'user_id' => $user->id, 'purpose' => $purpose, 'action' => $action,
            'challenge' => Base64UrlSafe::encodeUnpadded(random_bytes(32)), 'expires_at' => now()->addSeconds($this->seconds()),
        ]);
    }

    private function openChallenge(User $user, int $id, string $purpose, ?string $action): ?AttendanceChallenge
    {
        return AttendanceChallenge::query()->where('id', $id)->where('user_id', $user->id)->where('purpose', $purpose)
            ->where(fn ($q) => $action === null ? $q->whereNull('action') : $q->where('action', $action))
            ->whereNull('used_at')->where('expires_at', '>', now())->first();
    }

    /** Marks a challenge used exactly once, even when two requests arrive together. */
    private function useChallenge(int $id): void
    {
        if (AttendanceChallenge::query()->where('id', $id)->whereNull('used_at')->update(['used_at' => now()]) !== 1) {
            throw ValidationException::withMessages(['phone' => ['That confirmation was already used. Try again.']]);
        }
    }

    /** @param array<string, mixed> $credential */
    private function read(array $credential): PublicKeyCredential
    {
        return $this->serializer()->deserialize((string) json_encode($credential), PublicKeyCredential::class, 'json');
    }

    private function record(AttendancePhone $phone): CredentialRecord
    {
        return $this->serializer()->deserialize($phone->record, CredentialRecord::class, 'json');
    }

    /** @return array<string, mixed> */
    private function json(object $options): array
    {
        return json_decode($this->serializer()->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]), true);
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(new AttestationStatementSupportManager([new NoneAttestationStatementSupport])))->create();
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins((array) config('attendance.passkey.origins'));

        return $factory;
    }

    private function rpId(): string
    {
        return (string) config('attendance.passkey.rp_id');
    }

    private function seconds(): int
    {
        return max(30, (int) config('attendance.passkey.challenge_seconds', 120));
    }
}
