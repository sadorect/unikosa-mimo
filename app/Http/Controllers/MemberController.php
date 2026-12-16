<?php

namespace App\Http\Controllers;

use App\Models\User;
use Inertia\Inertia;

class MemberController extends Controller
{
    public function show(User $user)
    {
        abort_unless($user->status === 'approved', 404);

        $user->load(['graduatingSet', 'chapter', 'profilePrivacy', 'serviceListing', 'badges']);

        return Inertia::render('Members/Show', [
            'member' => $user->publicProfile(detailed: true),
            'relatedMembers' => $this->relatedMembers($user),
        ]);
    }

    /**
     * Other approved members from the same graduating set or chapter, for
     * the "similar members" strip on the profile page.
     */
    private function relatedMembers(User $user): array
    {
        if (! $user->graduating_set_id && ! $user->chapter_id) {
            return [];
        }

        return User::where('status', 'approved')
            ->where('id', '!=', $user->id)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($user) {
                $query->where('graduating_set_id', -1); // always-false base so orWhere below is safe
                if ($user->graduating_set_id) {
                    $query->orWhere('graduating_set_id', $user->graduating_set_id);
                }
                if ($user->chapter_id) {
                    $query->orWhere('chapter_id', $user->chapter_id);
                }
            })
            ->with(['graduatingSet', 'chapter', 'profilePrivacy', 'serviceListing', 'badges'])
            ->inRandomOrder()
            ->limit(10)
            ->get()
            ->map(fn (User $member) => $member->publicProfile())
            ->all();
    }
}
