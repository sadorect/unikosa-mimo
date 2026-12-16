<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use App\Notifications\MemberPendingApprovalNotification;
use App\Services\MembershipReviewNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class AuthController extends ApiController
{
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // Checks the password without starting a web session.
        $provider = Auth::guard('web')->getProvider();
        $credentials = $request->only('email', 'password');
        $user = $provider->retrieveByCredentials($credentials);

        if (! $user || ! $provider->validateCredentials($user, $credentials)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            // The route throttle is per address; code guesses follow the account.
            $guesses = 'api-two-factor:'.$user->id;

            if (RateLimiter::tooManyAttempts($guesses, 5)) {
                return response()->json(['message' => 'Too many attempts. Please try again shortly.'], 429);
            }

            if (! $this->passesSecondFactor($request, $user)) {
                if ($request->filled('code') || $request->filled('recovery_code')) {
                    RateLimiter::hit($guesses, 60);
                }

                return response()->json([
                    'message' => 'A two-factor code is required.',
                    'two_factor_required' => true,
                ], 422);
            }

            RateLimiter::clear($guesses);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->only('id', 'name', 'email', 'status'),
        ]);
    }

    private function passesSecondFactor(Request $request, User $user): bool
    {
        if ($code = $request->string('code')->toString()) {
            return app(TwoFactorAuthenticationProvider::class)->verify(
                Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
                $code,
            );
        }

        $recovery = $request->string('recovery_code')->toString();

        if ($recovery !== '' && in_array($recovery, $user->recoveryCodes(), true)) {
            $user->replaceRecoveryCode($recovery);

            return true;
        }

        return false;
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'confirmed', Password::defaults()],
            'graduating_set_id' => ['required', 'exists:sets,id'],
            'chapter_id' => ['nullable', Rule::exists('chapters', 'id')->whereNull('deleted_at')],
        ]);

        $user = User::create([
            ...$validated,
            'password' => Hash::make($validated['password']),
            'status' => 'pending',
        ]);

        $user->forceFill(['joined_via' => \App\Support\JoinRoute::APP])->save();
        $user->assignRole('member');
        $user->notify(new MemberPendingApprovalNotification());
        MembershipReviewNotifier::notify($user);

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->only('id', 'name', 'email', 'status'),
            'message' => 'Registration successful. Your account is pending approval.',
        ], 201);
    }

    public function user(Request $request): JsonResponse
    {
        return response()->json($request->user()->only('id', 'name', 'email', 'status', 'phone', 'profession', 'country', 'city'));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logged out.']);
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json($this->ownProfile($request->user()));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => 'nullable|string',
            'profession' => 'nullable|string',
            'bio' => 'nullable|string',
            'country' => 'nullable|string',
            'city' => 'nullable|string',
        ]);

        $request->user()->update($validated);

        return response()->json(['message' => 'Profile updated.', 'user' => $this->ownProfile($request->user())]);
    }

    private function ownProfile(User $user): array
    {
        return $user->ownProfile() + [
            'status' => $user->status,
            'graduating_set' => $user->graduatingSet,
            'chapter' => $user->chapter,
        ];
    }
}
