<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\MemberReview;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/** Shared by approve_member and reject_member. */
trait DecidesSignups
{
    protected function allowed(User $user): bool
    {
        return app(MemberReview::class)->isReviewer($user);
    }

    protected function decide(Request $request, User $reviewer, string $decision): Response
    {
        $data = $request->validate([
            'member_id' => 'required|integer',
            'member_name' => 'required|string|max:255',
        ]);

        $member = User::find($data['member_id']);

        if (! $member || ! $reviewer->canReviewMember($member)) {
            return Response::error('No sign-up with that id that you can review.');
        }

        // The name guards against acting on a wrong or invented id.
        if (mb_strtolower(trim($data['member_name'])) !== mb_strtolower(trim((string) $member->name))) {
            return Response::error("Member {$member->id} is not called \"{$data['member_name']}\". Check the id with list_pending_members.");
        }

        if ($member->status !== 'pending') {
            return Response::error("{$member->name} is no longer pending (status: {$member->status}). Nothing was changed.");
        }

        $review = app(MemberReview::class);
        $done = $decision === 'approved' ? $review->approve($member, $reviewer) : $review->reject($member, $reviewer);

        if (! $done) {
            return Response::error("Someone else decided {$member->name}'s sign-up first. Nothing was changed.");
        }

        activity('mcp')
            ->causedBy($reviewer)
            ->performedOn($member)
            ->withProperties(['decision' => $decision])
            ->log($decision === 'approved' ? 'member approved via MCP' : 'member rejected via MCP');

        return Response::text($decision === 'approved'
            ? "Approved {$member->name}. They have been emailed that their membership is approved."
            : "Rejected {$member->name}'s sign-up. They have been emailed that it was declined.");
    }
}
