<?php

namespace App\Mcp\Tools;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Online payments (Paystack/Stripe): counts and totals by status and currency, and the most recent payments with who paid, what for and the reference. Amounts are as stored in the payments table. Bank transfers recorded against dues are in dues_summary instead.')]
class PaymentsSummary extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->hasAnyPermission(['manage payments', 'view financial reports']);
    }

    protected function run(Request $request, User $user): Response
    {
        $byStatus = Payment::query()
            ->selectRaw('status, currency, count(*) as payments, sum(amount) as total')
            ->groupBy('status', 'currency')->get()
            ->map(fn ($r) => ['status' => $r->status, 'currency' => $r->currency, 'payments' => (int) $r->payments, 'total' => (int) $r->total]);

        $recent = Payment::with('user:id,name')->latest()->limit($this->limit($request, 20))->get();

        return $this->json([
            'by_status' => $byStatus,
            'recent' => $recent->map(fn (Payment $p) => [
                'id' => $p->id,
                'member' => $p->user?->name,
                'for' => class_basename((string) $p->payable_type).' #'.$p->payable_id,
                'amount' => $p->amount,
                'currency' => $p->currency,
                'method' => $p->payment_method,
                'status' => $p->status,
                'reference' => $p->payment_reference,
                'created' => $p->created_at?->toIso8601String(),
                'paid_at' => $p->paid_at?->toIso8601String(),
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(100)->default(20)];
    }
}
