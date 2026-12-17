<?php

namespace App\Mcp\Tools;

use App\Models\Election;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Elections with their status and nomination/voting dates, the positions, candidate counts per position and turnout (members who have voted). Never shows who anyone voted for.')]
class ListElections extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->hasAnyPermission(['manage elections', 'moderate elections']);
    }

    protected function run(Request $request, User $user): Response
    {
        $elections = Election::with(['positions' => fn ($q) => $q->withCount('candidates')->orderBy('display_order')])
            ->latest()->limit(20)->get();

        return $this->json([
            'elections' => $elections->map(fn (Election $e) => [
                'id' => $e->id,
                'title' => $e->title,
                'status' => $e->status,
                'nominations' => [$e->nominations_start_at?->toIso8601String(), $e->nominations_end_at?->toIso8601String()],
                'voting' => [$e->voting_start_at?->toIso8601String(), $e->voting_end_at?->toIso8601String()],
                'results_published' => $e->results_published_at?->toIso8601String(),
                'positions' => $e->positions->map(fn ($p) => ['title' => $p->title, 'candidates' => $p->candidates_count]),
                'members_voted' => \App\Models\ElectionVoterReceipt::where('election_id', $e->id)->whereNotNull('voted_at')->count(),
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
