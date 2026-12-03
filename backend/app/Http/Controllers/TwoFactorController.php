<?php

namespace App\Http\Controllers;

use App\Services\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** An administrator turning their own second sign-in step on and off. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactor $codes) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['enabled' => $user->two_factor_enabled_at !== null, 'recovery_left' => count($user->two_factor_recovery ?? [])]);
    }

    public function start(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:web']]);
        $user = $request->user();
        abort_if($user->two_factor_enabled_at !== null, 422, 'The second step is already on.');
        $secret = $this->codes->newSecret();
        $user->forceFill(['two_factor_secret' => $secret])->save();
        $label = rawurlencode(config('app.name').':'.$user->email);

        return response()->json(['secret' => $secret, 'uri' => "otpauth://totp/{$label}?secret={$secret}&issuer=".rawurlencode((string) config('app.name'))]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();
        abort_if($user->two_factor_enabled_at !== null || $user->two_factor_secret === null, 422, 'Start again.');
        $step = $this->codes->match($user->two_factor_secret, $data['code']);
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
        }

        return response()->json(['recovery_codes' => $this->codes->enable($user, $step)]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'current_password:web'], 'code' => ['required', 'string', 'max:20']]);
        if (! $this->codes->accept($request->user(), $data['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }
        $this->codes->disable($request->user()->fresh());

        return response()->json(['enabled' => false]);
    }
}
