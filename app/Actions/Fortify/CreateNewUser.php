<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Notifications\MemberPendingApprovalNotification;
use App\Services\MembershipReviewNotifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    public function create(array $input): User
    {
        // Invite links open the form on the inviter's set. Keeping it has to be
        // a choice, or classmates from other years end up in the wrong set.
        $inviter = \App\Http\Controllers\InviteController::inviterFor(request());
        $keptInvitersSet = $inviter && $inviter->graduating_set_id
            && (int) ($input['graduating_set_id'] ?? 0) === (int) $inviter->graduating_set_id;

        $validator = \Illuminate\Support\Facades\Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            'phone' => ['nullable', 'string', 'max:20'],
            'graduating_set_id' => ['required', 'exists:sets,id'],
            'chapter_id' => ['nullable', Rule::exists('chapters', 'id')->whereNull('deleted_at')],
            'set_confirmed' => $keptInvitersSet ? ['accepted'] : ['nullable'],
        ], [
            'set_confirmed.accepted' => 'Please confirm this is your own graduating set, or choose the year you graduated.',
        ]);

        if ($validator->fails()) {
            throw \Illuminate\Validation\ValidationException::withMessages($validator->errors()->toArray());
        }

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => Hash::make($input['password']),
            'phone' => $input['phone'] ?? null,
            'graduating_set_id' => $input['graduating_set_id'],
            'chapter_id' => $input['chapter_id'] ?? null,
            'status' => 'pending',
        ]);

        $user->forceFill(['joined_via' => $inviter ? \App\Support\JoinRoute::INVITE : \App\Support\JoinRoute::WEBSITE])->save();
        $user->assignRole('member');

        // Followed a classmate's invite link: the coordinator sees who vouched for them.
        if ($inviter) {
            $user->forceFill(['invited_by_id' => $inviter->id])->save();
            request()->session()->forget('invited_by');
        }

        $user->notify(new MemberPendingApprovalNotification());
        MembershipReviewNotifier::notify($user);

        return $user;
    }
}
