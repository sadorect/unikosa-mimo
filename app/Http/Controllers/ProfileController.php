<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Set;
use App\Models\User;
use App\Support\ServiceCategories;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        $user = $request->user();
        $privacy = $user->profilePrivacy ?? $user->profilePrivacy()->create([]);

        return Inertia::render('Profile/Edit', [
            'user' => $user->ownProfile(),
            'membershipLocked' => $user->membershipLocked(),
            'sets' => Set::orderBy('year', 'desc')->get(['id', 'name']),
            'chapters' => Chapter::orderBy('name')->get(['id', 'name']),
            'privacy' => $privacy->only([
                'show_email', 'show_phone', 'show_dob',
                'show_profession', 'show_skills', 'show_social_links', 'show_location', 'show_on_leaderboard',
                'notify_email_messages', 'notify_business_inapp', 'notify_business_email', 'notify_set_messages',
                'email_tips', 'email_digest', 'email_invite_asks', 'email_birthday',
            ]) + ['email_opt_out' => $user->email_opt_out_at !== null],
            'emailBounced' => $user->email_bounced_at !== null,
            'serviceCategories' => ServiceCategories::options(),
            'maxServiceCategories' => ServiceCategories::MAX_PER_LISTING,
            'serviceListing' => $user->serviceListing?->only(
                'is_active', 'categories', 'description', 'areas', 'portfolio_url', 'removed_at', 'removal_reason',
            ),
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date'],
            'wedding_anniversary' => ['nullable', 'date'],
            'gender' => ['nullable', 'string', 'max:30'],
            'graduating_set_id' => ['nullable', 'exists:sets,id'],
            'chapter_id' => ['nullable', 'exists:chapters,id'],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'profession' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'skills' => ['nullable', 'array'],
            'skills.*' => ['string', 'max:60'],
            'social_links' => ['nullable', 'array'],
            'social_links.*' => ['nullable', 'string', 'url', 'max:255'],
            'avatar' => ['nullable', 'image', 'max:2048'],
        ]);

        // Checked here, not just disabled on the page. An approved account may
        // send its current values back; anything else is refused, blanks too.
        if ($user->membershipLocked()) {
            foreach (User::MEMBERSHIP_FIELDS as $field) {
                if (array_key_exists($field, $validated) && (string) $validated[$field] !== (string) $user->{$field}) {
                    throw ValidationException::withMessages([
                        $field => 'Only an administrator can change this after your account is approved.',
                    ]);
                }

                unset($validated[$field]);
            }
        }

        if ($request->hasFile('avatar')) {
            $disk = config('filesystems.media_disk');
            $path = $request->file('avatar')->store('avatars', $disk);
            $validated['avatar'] = Storage::disk($disk)->url($path);
        } else {
            unset($validated['avatar']);
        }

        $user->fill($validated)->save();

        return back()->with('success', 'Profile updated.');
    }

    /** The opt-in "Available for hire" entry. Shows to members as soon as it is saved. */
    public function updateServices(Request $request)
    {
        $on = $request->boolean('is_active');
        $required = $on ? 'required' : 'nullable';

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
            'categories' => [$required, 'array', 'max:'.ServiceCategories::MAX_PER_LISTING],
            'categories.*' => ['string', 'distinct', Rule::in(ServiceCategories::keys())],
            'description' => [$required, 'string', 'max:600'],
            'areas' => [$required, 'string', 'max:255'],
            'portfolio_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
        ], [
            'categories.required' => 'Choose at least one service.',
            'description.required' => 'Say briefly what you offer.',
            'areas.required' => 'Say where you work, for example "Lagos and Ogun" or "Nationwide".',
        ]);

        $user = $request->user();
        $listing = $user->serviceListing()->firstOrNew();

        // Takedown fields are not fillable, so saving cannot undo an admin's removal.
        $listing->fill($validated)->save();

        return back()->with('success', match (true) {
            $listing->removed_at !== null => 'Saved. Your listing stays hidden until an administrator restores it.',
            $listing->is_active && $user->status === 'approved' => 'You are now listed as available for hire.',
            $listing->is_active => 'Saved. Your listing will show once your account is approved.',
            default => 'Saved. You are not listed as available for hire.',
        });
    }

    public function updatePrivacy(Request $request)
    {
        $validated = $request->validate([
            'show_email' => 'boolean',
            'show_phone' => 'boolean',
            'show_dob' => 'boolean',
            'show_profession' => 'boolean',
            'show_skills' => 'boolean',
            'show_social_links' => 'boolean',
            'show_location' => 'boolean',
            'show_on_leaderboard' => 'boolean',
            'notify_email_messages' => 'boolean',
            'notify_business_inapp' => 'boolean',
            'notify_business_email' => 'boolean',
            'notify_set_messages' => 'boolean',
            'email_tips' => 'boolean',
            'email_digest' => 'boolean',
            'email_invite_asks' => 'boolean',
            'email_birthday' => 'boolean',
            'email_opt_out' => 'boolean',
        ]);

        $user = $request->user();

        if (array_key_exists('email_opt_out', $validated)) {
            $user->forceFill(['email_opt_out_at' => $validated['email_opt_out'] ? ($user->email_opt_out_at ?? now()) : null])->save();
            unset($validated['email_opt_out']);
        }

        $user->profilePrivacy()->updateOrCreate([], $validated);

        return back()->with('success', 'Privacy settings updated.');
    }
}
