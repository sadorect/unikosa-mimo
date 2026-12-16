<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use App\Services\SearchLogger;
use App\Support\MemberSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class DirectoryController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['search', 'set_id', 'chapter_id', 'place', 'service', 'for_hire']);
        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';

        $query = MemberSearch::apply(
            User::where('status', 'approved')->with('graduatingSet', 'chapter', 'profilePrivacy', 'serviceListing', 'badges'),
            $filters,
        );

        if ($search !== '') {
            MemberSearch::orderByRelevance($query, $search);
        }

        $members = $query->latest()->orderByDesc('id')->paginate(20);

        SearchLogger::record($request, 'api_directory', $search, Arr::except($filters, 'search'), $members->total());

        return response()->json($members->through(fn (User $member) => $member->publicProfile()));
    }

    public function show(User $user): JsonResponse
    {
        if ($user->status !== 'approved') {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json($user->publicProfile(detailed: true));
    }
}
