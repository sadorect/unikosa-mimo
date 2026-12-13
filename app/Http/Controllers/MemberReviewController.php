<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MemberReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MemberReviewController extends Controller
{
    public function approve(Request $request, User $user, MemberReview $review): RedirectResponse
    {
        abort_unless($request->user()->canReviewMember($user), 403);

        return $review->approve($user, $request->user())
            ? back()->with('success', "{$user->name} has been approved.")
            : back()->with('error', "{$user->name} had already been reviewed.");
    }

    public function reject(Request $request, User $user, MemberReview $review): RedirectResponse
    {
        abort_unless($request->user()->canReviewMember($user), 403);

        return $review->reject($user, $request->user())
            ? back()->with('success', "{$user->name} has been rejected.")
            : back()->with('error', "{$user->name} had already been reviewed.");
    }
}
