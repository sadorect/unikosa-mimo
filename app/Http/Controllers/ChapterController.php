<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Support\Celebrations;

class ChapterController extends Controller
{
    public function index()
    {
        return \Inertia\Inertia::render('Chapters/Index', [
            'chapters' => Chapter::withCount('members')->orderBy('name')->get(),
        ]);
    }

    public function show(Chapter $chapter)
    {
        $chapter->loadCount('members');
        $chapter->load('head');

        $members = $chapter->members()
            ->where('status', 'approved')
            ->with(['graduatingSet', 'chapter', 'profilePrivacy', 'badges'])
            ->paginate(20)
            ->through(fn ($member) => $member->publicProfile());

        return \Inertia\Inertia::render('Chapters/Show', [
            'chapter' => $chapter,
            'members' => $members,
            'celebrations' => Celebrations::upcoming(30, chapterId: $chapter->id),
        ]);
    }
}
