<?php

namespace App\Http\Controllers;

use App\Models\AlumniJob;
use App\Models\BusinessListing;
use App\Services\SearchLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class BusinessController extends Controller
{
    public function index(Request $request)
    {
        $query = BusinessListing::with('owner')
            ->where('status', 'approved')
            ->latest();

        if ($category = $request->input('category')) {
            $query->where('category', $category);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                  ->orWhereLike('description', "%{$search}%")
                  ->orWhereLike('category', "%{$search}%");
            });
        }

        $categories = BusinessListing::where('status', 'approved')
            ->selectRaw('category, count(*) as count')
            ->groupBy('category')
            ->orderBy('count', 'desc')
            ->get();

        $businesses = $query->paginate(15);

        SearchLogger::record($request, 'business', $request->input('search'), $request->only('category'), $businesses->total());

        return Inertia::render('Business/Index', [
            'businesses' => $businesses,
            'categories' => $categories,
            'filters' => $request->only(['category', 'search']),
        ]);
    }

    public function show(BusinessListing $business)
    {
        abort_unless(
            $business->status === 'approved'
                || $business->user_id === auth()->id()
                || auth()->user()->can('manage business listings'),
            404
        );

        $business->load('owner');

        $seen = session()->get('viewed_businesses', []);
        if (! in_array($business->id, $seen, true)) {
            $business->increment('views_count');
            session()->put('viewed_businesses', [...$seen, $business->id]);
        }

        return Inertia::render('Business/Show', [
            'business' => $business,
        ]);
    }

    public function create()
    {
        return Inertia::render('Business/Create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'category' => 'required|string',
            'website' => 'nullable|url',
            'contact_email' => 'nullable|email',
            'contact_phone' => 'nullable|string',
        ]);

        $validated['slug'] = Str::slug($validated['name']);
        $validated['user_id'] = $request->user()->id;
        $validated['status'] = 'pending';

        BusinessListing::create($validated);

        return redirect()->route('business.index')->with('success', 'Business listing submitted for review.');
    }
}
