<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Swap this binding for a real scanner (ClamAV, a cloud API, ...) without touching the controllers.
        $this->app->bind(\App\Services\Attachments\AttachmentScanner::class, \App\Services\Attachments\NullScanner::class);
        // Support hours come from config/support.php; AI help is an interface with a null implementation (nothing calls out).
        $this->app->bind(\App\Services\Support\SlaCalculator::class, fn () => \App\Services\Support\SlaCalculator::fromConfig());
        $this->app->bind(\App\Services\Support\TicketAssistant::class, \App\Services\Support\NullTicketAssistant::class);
        // The ticket draft helper (config/ai.php). Anything unknown means no writer.
        $this->app->bind(\App\Services\Ai\ClaudeTicketWriter::class, fn () => new \App\Services\Ai\ClaudeTicketWriter());
        $this->app->bind(\App\Services\Ai\TicketWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeTicketWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakeTicketWriter::class),
            default => new \App\Services\Ai\NullTicketWriter(),
        });
        // The draft review of a scorecard, with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeReviewWriter::class, fn () => new \App\Services\Ai\ClaudeReviewWriter());
        $this->app->bind(\App\Services\Ai\ReviewWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeReviewWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakeReviewWriter::class),
            default => new \App\Services\Ai\NullReviewWriter(),
        });
        // "Write the update for my client", with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeUpdateWriter::class, fn () => new \App\Services\Ai\ClaudeUpdateWriter());
        $this->app->bind(\App\Services\Ai\UpdateWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeUpdateWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakeUpdateWriter::class),
            default => new \App\Services\Ai\NullUpdateWriter(),
        });
        // The AI-worded check-in sent when an owner asks for an update on a late project.
        $this->app->bind(\App\Services\Ai\ClaudeAlertWriter::class, fn () => new \App\Services\Ai\ClaudeAlertWriter());
        $this->app->bind(\App\Services\Ai\AlertWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeAlertWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakeAlertWriter::class),
            default => new \App\Services\Ai\NullAlertWriter(),
        });
        // "Today's brief" on the owner dashboard, with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeBriefWriter::class, fn () => new \App\Services\Ai\ClaudeBriefWriter());
        $this->app->bind(\App\Services\Ai\BriefWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeBriefWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakeBriefWriter::class),
            default => new \App\Services\Ai\NullBriefWriter(),
        });
        // The support copilot for our own staff, with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeThreadAssistant::class, fn () => new \App\Services\Ai\ClaudeThreadAssistant());
        $this->app->bind(\App\Services\Ai\ThreadAssistant::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeThreadAssistant::class),
            'fake' => $app->make(\App\Services\Ai\FakeThreadAssistant::class),
            default => new \App\Services\Ai\NullThreadAssistant(),
        });
        // "Paste an email, get the work", with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeEmailSplitter::class, fn () => new \App\Services\Ai\ClaudeEmailSplitter());
        $this->app->bind(\App\Services\Ai\EmailSplitter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeEmailSplitter::class),
            'fake' => $app->make(\App\Services\Ai\FakeEmailSplitter::class),
            default => new \App\Services\Ai\NullEmailSplitter(),
        });
        // The suggested reply on the away desk, with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeReplyWriter::class, fn () => new \App\Services\Ai\ClaudeReplyWriter());
        $this->app->bind(\App\Services\Ai\ReplyWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeReplyWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakeReplyWriter::class),
            default => new \App\Services\Ai\NullReplyWriter(),
        });
        // The prompt assistants (new employee, department tasks), with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudePromptWriter::class, fn () => new \App\Services\Ai\ClaudePromptWriter());
        $this->app->bind(\App\Services\Ai\PromptWriter::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudePromptWriter::class),
            'fake' => $app->make(\App\Services\Ai\FakePromptWriter::class),
            default => new \App\Services\Ai\NullPromptWriter(),
        });
        // Typed chat questions Claude is asked to place, with the same driver setting.
        $this->app->bind(\App\Services\Ai\ClaudeRequest::class, fn () => new \App\Services\Ai\ClaudeRequest());
        $this->app->bind(\App\Services\Ai\QuestionMatcher::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeQuestionMatcher::class),
            'fake' => $app->make(\App\Services\Ai\FakeQuestionMatcher::class),
            default => new \App\Services\Ai\NullQuestionMatcher(),
        });
        $this->app->bind(\App\Services\Ai\ChatModel::class, fn ($app) => match (config('ai.driver')) {
            'claude' => $app->make(\App\Services\Ai\ClaudeChatModel::class),
            'fake' => $app->make(\App\Services\Ai\FakeChatModel::class),
            default => new \App\Services\Ai\NullChatModel(),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Services\Support\SupportSettings::apply();
        // However a ticket gets its owner, the open assignee suggestion (if any) records who it was. Never in the way.
        \App\Models\Ticket::updated(function (\App\Models\Ticket $ticket): void {
            if ($ticket->wasChanged('assigned_to_id') && $ticket->assigned_to_id !== null) {
                rescue(fn () => app(\App\Services\Support\AssigneeSuggestions::class)->decided($ticket));
            }
        });
        // Read from config here: in bootstrap/app.php the .env file has not been loaded yet.
        if ($proxies = config('attendance.trusted_proxies')) {
            \Illuminate\Http\Middleware\TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies)));
        }
        RateLimiter::for('auth-login', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower($email) : '';

            $slug = $request->input('agency_slug');
            $slug = is_string($slug) ? Str::lower($slug) : '';

            return Limit::perMinute(5)->by(Str::lower(trim($email)).'|'.$slug.'|'.$request->ip());
        });

        // The anonymous portal brand lookup: 30 a minute per IP.
        RateLimiter::for('public-branding', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('auth-admin-signup', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('project-create', fn (Request $request) => Limit::perMinute(30)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Queue reorders replan an employee's whole schedule: 20 a minute per signed-in user.
        // Rush requests ask the platform for paid work: 5 a minute per signed-in user.
        // Asking for more hours on a ticket: 10 a minute per signed-in user.
        RateLimiter::for('work-order', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('hours-request', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('rush-create', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('queue-reorder',fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('attachments',fn (Request $request) => Limit::perMinute(30)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Changing a password: 5 attempts a minute per signed-in user (wrong guesses count).
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('heartbeat', fn (Request $request) => Limit::perMinute(6)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // The extension sends batches of up to 200 events; allow a batch every few seconds, not a flood.
        // Snapshots are a few a minute at most; the controller also spaces them out.
        RateLimiter::for('work-snapshots', fn (Request $request) => Limit::perMinute(6)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('browser-history-sync', fn (Request $request) => Limit::perMinute(30)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Check-in, check-out and break actions: 30 a minute per signed-in user (a retry or a second device is fine, a flood is not).
        RateLimiter::for('attendance', fn (Request $request) => Limit::perMinute(30)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Setting up a phone asks for the password, so guesses are held to a few a minute.
        RateLimiter::for('attendance-phone', fn (Request $request) => Limit::perMinute(6)->by('phone|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('notifications', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // "Request more hours / upgrade / renewal": a few a minute per signed-in user, so admins are never flooded.
        RateLimiter::for('agency-requests', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Revealing a full CNIC: 10 a minute per signed-in admin (each call is also audited).
        RateLimiter::for('sensitive-reveal', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Making a letter exposes salary and the full CNIC (and costs CPU): 20 a minute per signed-in admin.
        RateLimiter::for('letters', fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('auth-password-reset', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));

        RateLimiter::for('insights', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        ResetPassword::createUrlUsing(function ($user, string $token): string {
            $query = http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);

            // Agency users set and reset their password on their own portal; staff use the platform address.
            if ($user instanceof \App\Models\User && ($brandAgency = $user->brandAgency())?->slug) {
                return \App\Support\MailBrand::portalUrl($brandAgency->slug, '/reset-password?'.$query);
            }

            return rtrim(config('app.frontend_url'), '/').'/reset-password?'.$query;
        });
    }
}
