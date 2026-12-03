<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Time-based codes from an authenticator app (RFC 6238: SHA-1, 30 seconds, 6 digits) and one-time recovery codes. */
class TwoFactor
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    private const RECOVERY = 8;

    public function newSecret(): string
    {
        return collect(range(1, 32))->map(fn (): string => self::ALPHABET[random_int(0, 31)])->implode('');
    }

    public function codeAt(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $key .= chr((int) bindec($byte));
            }
        }
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function step(): int
    {
        return intdiv(now()->getTimestamp(), self::PERIOD);
    }

    /** The step a code belongs to, allowing a phone clock half a minute out; null: wrong. */
    public function match(string $secret, string $code, ?int $after = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        foreach ([0, -1, 1] as $drift) {
            $step = $this->step() + $drift;
            if (($after === null || $step > $after) && hash_equals($this->codeAt($secret, $step), (string) $code)) {
                return $step;
            }
        }

        return null;
    }

    /** Accepts an app code or a recovery code, each only once. */
    public function accept(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $row = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($row->two_factor_secret === null) {
                return false;
            }
            $step = $this->match($row->two_factor_secret, $code, $row->two_factor_last_step);
            if ($step !== null) {
                $row->forceFill(['two_factor_last_step' => $step])->saveQuietly();

                return true;
            }
            $left = $row->two_factor_recovery ?? [];
            $found = array_search($this->hash($code), $left, true);
            if ($found === false) {
                return false;
            }
            unset($left[$found]);
            $row->forceFill(['two_factor_recovery' => array_values($left)])->saveQuietly();

            return true;
        });
    }

    /** Turns the step on once the app has shown it knows the secret. @return list<string> the recovery codes, shown this once */
    public function enable(User $user, int $step): array
    {
        $codes = collect(range(1, self::RECOVERY))->map(fn (): string => Str::lower(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery' => array_map(fn (string $c): string => $this->hash($c), $codes), 'two_factor_enabled_at' => now(), 'two_factor_last_step' => $step])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_enabled_at' => null, 'two_factor_last_step' => null])->save();
    }

    private function hash(string $code): string
    {
        return hash('sha256', Str::lower(trim($code)));
    }
}
