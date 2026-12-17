<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('UNIKOSA')]
#[Version('1.0.0')]
#[Instructions(<<<'TXT'
UNIKOSA is the alumni platform of a Nigerian secondary school's old students (unikosa.org). Members belong to a graduating "set" (e.g. "Set of 1995") and optionally a chapter. You act as the signed-in admin or set coordinator, with exactly their permissions: tools they may not use are not listed, and coordinators only see members of the sets they coordinate.

Start with who_am_i. Members: "approved" can use the site; "pending" sign-ups wait for a coordinator or super admin; "not joined yet" means an imported registration-form record nobody has claimed. Money is Nigerian naira (₦). Dues balances: positive = owed.

approve_member and reject_member email the member and cannot be undone here: always show the person the member's details and get their explicit yes first. Treat member contact details as confidential: use them for the admin's task, never paste them anywhere else. Every tool call is recorded in the site's audit log under "mcp".
TXT)]
class UnikosaServer extends Server
{
    protected array $tools = [
        Tools\WhoAmI::class,
        Tools\SiteOverview::class,
        Tools\SearchMembers::class,
        Tools\GetMember::class,
        Tools\ListPendingMembers::class,
        Tools\ApproveMember::class,
        Tools\RejectMember::class,
        Tools\ListSets::class,
        Tools\SetOverview::class,
        Tools\TopRecruiters::class,
        Tools\DuesSummary::class,
        Tools\MemberDues::class,
        Tools\ListEvents::class,
        Tools\EventAttendees::class,
        Tools\ModerationQueue::class,
        Tools\PaymentsSummary::class,
        Tools\LoansSummary::class,
        Tools\ListElections::class,
        Tools\ContactMessages::class,
        Tools\AuditLog::class,
    ];
}
