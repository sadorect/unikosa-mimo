<?php

namespace App\Mcp\Tools;

use App\Models\Loan;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Loan scheme totals only: number of loans and amounts requested/approved by status and by programme. No individual borrowers; loan officers use the admin panel for case work.')]
class LoansSummary extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        // Officers of one set must never see another set's figures, so only
        // the scheme-wide roles get the totals.
        return $user->hasRole('super_admin') || $user->can('manage loans') && $user->hasRole('finance_admin');
    }

    protected function run(Request $request, User $user): Response
    {
        $rows = Loan::query()
            ->leftJoin('loan_programs', 'loan_programs.id', '=', 'loans.loan_program_id')
            ->selectRaw('loans.status, loan_programs.name as programme, count(*) as loans, sum(loans.amount_requested) as requested, sum(loans.amount_approved) as approved')
            ->groupBy('loans.status', 'loan_programs.name')
            ->get();

        return $this->json([
            'currency' => 'NGN',
            'by_status_and_programme' => $rows->map(fn ($r) => [
                'status' => $r->status,
                'programme' => $r->programme,
                'loans' => (int) $r->loans,
                'amount_requested' => (int) $r->requested,
                'amount_approved' => (int) $r->approved,
            ]),
            'total_loans' => (int) $rows->sum('loans'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
