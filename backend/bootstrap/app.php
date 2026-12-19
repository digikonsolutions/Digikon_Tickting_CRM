<?php

use App\Http\Middleware\EnsureActiveAgency;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureTeamMember;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\UnauthorizedException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Agency users see employees by first name only.
        $middleware->api(append: [\App\Http\Middleware\ShortStaffNames::class]);
        $middleware->web(append: [\App\Http\Middleware\ShortStaffNames::class]);
        $middleware->alias([
            'role' => EnsureRole::class,
            'agency.active' => EnsureActiveAgency::class,
            'team' => EnsureTeamMember::class,
            'contacts.guard' => \App\Http\Middleware\BlockContactDetails::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->report(function (Throwable $exception): void {
            app(\App\Services\ErrorAlerts::class)->send($exception);
        });

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $exception->errors(),
            ], $exception->status);
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = match (true) {
                $exception instanceof AuthenticationException => 401,
                $exception instanceof AuthorizationException, $exception instanceof UnauthorizedException => 403,
                $exception instanceof TokenMismatchException => 419,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };

            // Log full exception details for any 500‑level error (or any unexpected error).
            if ($status >= 500) {
                \Log::error('Unhandled exception', [
                    'class' => get_class($exception),
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);
            }

            $message = match ($status) {
                401 => 'Unauthenticated.',
                403 => 'You are not authorized to perform this action.',
                404 => 'The requested resource was not found.',
                419 => 'Your session expired. Refresh and try again.',
                429 => 'Too many requests. Please wait before trying again.',
                default => $status >= 500
                    ? 'The server encountered an error. Please try again.'
                    : 'The request could not be completed.',
            };

            if (
                $exception instanceof HttpExceptionInterface
                && in_array($status, [403, 422], true)
                && trim($exception->getMessage()) !== ''
            ) {
                $message = $exception->getMessage();
            }

            $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];

            return response()->json(['message' => $message], $status, $headers);
        });
    })->create();
