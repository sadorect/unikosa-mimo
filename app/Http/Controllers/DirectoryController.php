<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Set;
use App\Models\User;
use App\Services\SearchLogger;
use App\Support\MemberSearch;
use App\Support\ServiceCategories;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;

class DirectoryController extends Controller
{
    private const FILTERS = ['search', 'set_id', 'chapter_id', 'place', 'service', 'for_hire', 'profession', 'country'];

    public function index(Request $request)
    {
        $filters = $request->only(self::FILTERS);
        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';

        $query = MemberSearch::apply(
            User::where('status', 'approved')->with(['graduatingSet', 'chapter', 'profilePrivacy', 'serviceListing', 'badges']),
            $filters,
        );

        if ($search !== '') {
            MemberSearch::orderByRelevance($query, $search);
        }

        $members = $query->latest()->orderByDesc('id')->paginate(20)->withQueryString();

        SearchLogger::record($request, 'directory', $search, Arr::except($filters, 'search'), $members->total());

        $members->through(fn (User $member) => $member->publicProfile());

        return Inertia::render('Directory/Index', [
            'members' => $members,
            'sets' => Set::orderBy('year', 'desc')->get(),
            'chapters' => Chapter::orderBy('name')->get(),
            'serviceCategories' => ServiceCategories::options(),
            'filters' => $filters,
        ]);
    }
}
