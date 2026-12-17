<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spatie\Activitylog\Models\Activity;

#[IsReadOnly]
#[Description('Recent entries from the admin audit log (same as Settings > Audit Log): who did what, to which record, when. Filter by log name, e.g. roles, dues, set-messages, badges or mcp (actions taken through this server). Secrets are removed. Super admins only.')]
class AuditLog extends UnikosaTool
{
    private const REDACTED = ['password', 'password_confirmation', 'token', 'remember_token', 'secret', 'two_factor_secret', 'two_factor_recovery_codes'];

    protected function allowed(User $user): bool
    {
        return $user->hasRole('super_admin');
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['log' => 'nullable|string|max:50', 'limit' => 'nullable|integer|min:1|max:100']);

        $entries = Activity::query()
            ->with('causer')
            ->when(! empty($data['log']), fn ($q) => $q->where('log_name', $data['log']))
            ->latest()->orderByDesc('id')
            ->limit($this->limit($request, 30))->get();

        return $this->json([
            'logs' => Activity::query()->distinct()->orderBy('log_name')->pluck('log_name'),
            'entries' => $entries->map(fn (Activity $a) => [
                'when' => $a->created_at?->toIso8601String(),
                'log' => $a->log_name,
                'what' => $a->description,
                'by' => $a->causer?->name,
                'subject' => $a->subject_type ? class_basename($a->subject_type).' #'.$a->subject_id : null,
                'details' => $this->redact($a->properties?->toArray() ?? []),
            ]),
        ]);
    }

    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::REDACTED, true)) {
                $values[$key] = '[removed]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'log' => $schema->string()->description('Only this log name.'),
            'limit' => $schema->integer()->min(1)->max(100)->default(30),
        ];
    }
}
