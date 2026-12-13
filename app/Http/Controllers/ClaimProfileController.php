<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SearchLogger;
use App\Models\Set;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ClaimProfileController extends Controller
{
    /** Wrong guesses allowed against one code, and codes one profile can be sent per hour. */
    private const MAX_CODE_ATTEMPTS = 5;

    private const MAX_CODES_PER_HOUR = 5;

    public function show()
    {
        return Inertia::render('Auth/ClaimProfile', [
            'sets' => Set::orderBy('year', 'desc')->get(),
        ]);
    }

    public function search(Request $request)
    {
        $request->validate([
            'query' => 'required|string|min:2',
            'set_id' => 'nullable|exists:sets,id',
        ]);

        // Note: use input('query'), not $request->query (the reserved InputBag).
        $term = $request->input('query');

        $term = mb_strtolower(trim($term));
        // Typed % and _ are ordinary characters, or "%%" would list everyone.
        // "!" as the escape: PHP 8.3's PDO can misread a quoted backslash.
        $name = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $query = User::where('imported', true)
            ->where('account_claimed', false)
            // An email has to be typed in full. Matching part of one would let
            // a stranger rebuild a masked address a character at a time.
            ->where(function ($q) use ($term, $name) {
                $q->whereRaw('LOWER(email) = ?', [$term])
                    ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$name]);
            });

        if ($request->set_id) {
            $query->where('graduating_set_id', $request->set_id);
        }

        $results = $query->select('id', 'name', 'email', 'graduating_set_id')
            ->with('graduatingSet:id,name')
            ->limit(10)
            ->get()
            // Enough to recognise your own record, not enough to write to anyone.
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $this->maskEmail($user->email),
                'graduating_set' => $user->graduatingSet?->only('id', 'name'),
            ]);

        SearchLogger::record(
            $request,
            'claim_profile',
            $request->input('query'),
            $request->only('set_id'),
            $results->count(),
        );

        return response()->json(['results' => $results]);
    }

    /** The set has its first claimed member and nobody to coordinate it: tell the super admins. */
    private function askForACoordinator(User $user): void
    {
        $set = $user->graduatingSet()->first();

        if (! $set || \Illuminate\Support\Facades\DB::table('set_coordinators')->where('set_id', $set->id)->exists()) {
            return;
        }

        \Illuminate\Support\Facades\Notification::send(
            User::role('super_admin')->where('status', 'approved')->get(),
            new \App\Notifications\SetNeedsCoordinatorNotification($user, $set),
        );
    }

    /** Fixed width, so the mask does not give away how long the name is. */
    private function maskEmail(string $email): string
    {
        $local = Str::beforeLast($email, '@');
        $first = mb_strlen($local) > 1 ? mb_substr($local, 0, 1) : '';

        return $first.'•••@'.Str::afterLast($email, '@');
    }

    public function sendOtp(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $user = User::where('id', $request->user_id)
            ->where('imported', true)
            ->where('account_claimed', false)
            ->firstOrFail();

        $sends = 'claim-code:'.$user->id;

        if (RateLimiter::tooManyAttempts($sends, self::MAX_CODES_PER_HOUR)) {
            return response()->json(['message' => 'Too many codes requested. Please try again in an hour.'], 429);
        }

        RateLimiter::hit($sends, 3600);
        RateLimiter::clear('claim-guess:'.$user->id);

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // Store as "claim_{otp}_{unix_timestamp}" so we can enforce a 15-minute expiry.
        $user->forceFill(['remember_token' => 'claim_' . $otp . '_' . now()->timestamp])->save();

        \Illuminate\Support\Facades\Mail::to($user->email)->send(
            new \App\Mail\ClaimProfileOtp($user, $otp)
        );

        return response()->json(['message' => 'OTP sent to your email.']);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'otp' => 'required|string|size:6',
            'graduating_set_id' => 'required|exists:sets,id',
            'password' => 'required|string|min:8|confirmed',
        ], [
            'graduating_set_id.required' => 'Choose the set you belong to.',
        ]);

        $user = User::where('id', $request->user_id)
            ->where('imported', true)
            ->where('account_claimed', false)
            ->firstOrFail();

        // Token format: "claim_{otp}_{unix_timestamp}"
        $parts = explode('_', (string) $user->remember_token, 3);
        $tokenOtp  = $parts[1] ?? null;
        $createdAt = isset($parts[2]) ? (int) $parts[2] : 0;

        if (($parts[0] ?? null) !== 'claim' || ! hash_equals((string) $tokenOtp, (string) $request->otp)) {
            // The route throttle is per address; this one follows the profile.
            $guesses = 'claim-guess:'.$user->id;
            RateLimiter::hit($guesses, 3600);

            if (($parts[0] ?? null) === 'claim' && RateLimiter::attempts($guesses) >= self::MAX_CODE_ATTEMPTS) {
                $user->forceFill(['remember_token' => null])->save();
            }

            return response()->json(['message' => 'Invalid OTP.'], 422);
        }

        if (now()->timestamp - $createdAt > 900) {
            return response()->json(['message' => 'OTP has expired. Please request a new one.'], 422);
        }

        // The member decides their set: the original (entry) set or the actual
        // graduation year. Takes effect at once; the imported one is kept.
        $chosenSet = (int) $request->graduating_set_id;
        $importedSet = $user->graduating_set_id;
        if ($chosenSet !== (int) $importedSet) {
            $meta = (array) $user->import_meta;
            $meta['set_id_at_import'] = $importedSet;
            $meta['set_changed_at_claim'] = now()->toIso8601String();
            $user->forceFill(['import_meta' => $meta]);
        }

        // remember_token and email_verified_at are guarded, so forceFill them.
        $user->forceFill([
            'graduating_set_id' => $chosenSet,
            'password' => Hash::make($request->password),
            'account_claimed' => true,
            'claimed_at' => now(),
            'remember_token' => null,
            'email_verified_at' => now(),
        ])->save();

        $user->assignRole('member');

        if ($chosenSet !== (int) $importedSet) {
            activity('members')
                ->performedOn($user)
                ->causedBy($user)
                ->withProperties(['from_set_id' => $importedSet, 'to_set_id' => $chosenSet])
                ->log('Chose a different set when claiming their profile');
        }

        if ($inviter = InviteController::inviterFor($request)) {
            if ($inviter->id !== $user->id && $user->invited_by_id === null) {
                $user->forceFill(['invited_by_id' => $inviter->id])->save();
            }
            $request->session()->forget('invited_by');
        }

        $this->askForACoordinator($user);

        \Illuminate\Support\Facades\Auth::login($user);

        return response()->json(['message' => 'Profile claimed successfully!', 'redirect' => '/dashboard']);
    }
}
