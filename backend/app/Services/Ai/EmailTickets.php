<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\User;
use App\Services\AgencyBrandingPresenter;
use App\Services\Support\SecretScanner;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Paste an email, get the work": a client's email becomes ticket drafts to look at, never tickets. Owners and clients of
 * an agency may use it; one press is one use of the daily limit, and the same email asked again is answered from the saved
 * drafts at no cost. In order: the switches, the secret check, the saved drafts, the limits, one call, a check of the answer.
 */
class EmailTickets
{
    public const FAILED = 'The email could not be turned into tickets this time. Please write the ticket yourself.';

    public const NOTHING = 'I did not find any work to do in this email.';

    public const SECRET = 'This email holds what looks like a password or key, so it was not sent. Please remove it first.';

    private const PURPOSE = 'email_tickets';

    public function __construct(private EmailSplitter $splitter, private AiBudget $budget, private SecretScanner $secrets) {}

    public function available(User $user): bool
    {
        return (bool) config('ai.email.enabled') && AiAccess::allows($user) && $this->splitter->ready();
    }

    /** What this agency has used and has left today (see AiBudget::allowance). @return array{limit: int, used: int, left: int, paused: bool} */
    public function allowance(User $user): array
    {
        return $this->budget->allowance((int) $user->agency_id, 0.0, $user);
    }

    /**
     * "left_out" says what the email asked for that no ticket covers, so nothing is dropped silently.
     *
     * @return array{tickets: list<array{title: string, description: string}>, left_out: list<string>, message: string|null, reused: bool}
     */
    public function split(User $user, string $email): array
    {
        abort_unless($this->available($user), 404);
        $email = trim($email);
        if ($this->secrets->scan($email) !== []) {
            throw ValidationException::withMessages(['email' => self::SECRET]);
        }
        $request = [
            'team' => $user->agency ? AgencyBrandingPresenter::displayName($user->agency) : 'the agency',
            'email' => mb_substr($email, 0, (int) config('ai.email.max_chars')),
            'max_tickets' => (int) config('ai.email.max_tickets'),
        ];
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-email' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));

        $saved = AiUsage::query()->where('agency_id', $user->agency_id)->where('input_hash', $hash)->where('purpose', self::PURPOSE)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return ['tickets' => (array) ($saved->reply['tickets'] ?? []), 'left_out' => (array) ($saved->reply['left_out'] ?? []), 'message' => null, 'reused' => true];
        }

        $usage = $this->budget->reserve([
            'agency_id' => $user->agency_id, 'user_id' => $user->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash,
        ], $driver === 'fake' ? 0.0 : $this->estimate($request));
        if (is_string($usage)) {
            return ['tickets' => [], 'left_out' => [], 'message' => $usage, 'reused' => false];
        }

        try {
            $answer = $this->splitter->split($request);
        } catch (Throwable $e) {
            report($e);
            // What it cost is unknown, so the estimate stays counted.
            $usage->update(['status' => 'failed']);

            return ['tickets' => [], 'left_out' => [], 'message' => self::FAILED, 'reused' => false];
        }
        $tickets = $this->checked($answer->draft['tickets'] ?? null);
        $leftOut = $this->leftOut($answer->draft['left_out'] ?? []);
        $usage->update([
            'status' => $tickets === null ? 'failed' : 'ok', 'reply' => $tickets === null ? null : ['tickets' => $tickets, 'left_out' => $leftOut],
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return ['tickets' => $tickets ?? [], 'left_out' => $tickets === null ? [] : $leftOut, 'message' => $tickets === null ? self::FAILED : ($tickets === [] ? self::NOTHING : null), 'reused' => false];
    }

    /** Short phrases only, none holding a secret, at most eight. @return list<string> */
    private function leftOut(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }
        $clean = [];
        foreach ($items as $item) {
            $text = is_string($item) ? trim($item) : '';
            if ($text !== '' && mb_strlen($text) <= 200 && $this->secrets->scan($text) === []) {
                $clean[] = $text;
            }
        }

        return array_slice($clean, 0, 8);
    }

    /** The most one call is likely to cost: the text and instructions sent, and an answer of full length. */
    private function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.email.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.email.max_output_tokens'));
    }

    /**
     * Only well-formed tickets, at most as many as allowed, with no secret in them; anything else is dropped. Null when
     * the answer is not a list at all.
     *
     * @return list<array{title: string, description: string}>|null
     */
    private function checked(mixed $tickets): ?array
    {
        if (! is_array($tickets)) {
            return null;
        }
        $clean = [];
        foreach ($tickets as $ticket) {
            $title = is_array($ticket) && is_string($ticket['title'] ?? null) ? trim($ticket['title']) : '';
            $description = is_array($ticket) && is_string($ticket['description'] ?? null) ? trim($ticket['description']) : '';
            if ($title === '' || $description === '' || mb_strlen($title) > 160 || mb_strlen($description) > 5000 || $this->secrets->scan($title, $description) !== []) {
                continue;
            }
            $clean[] = ['title' => $title, 'description' => $description];
        }

        return array_slice($clean, 0, (int) config('ai.email.max_tickets'));
    }
}
