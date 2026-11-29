<?php

namespace App\Http\Controllers;

use App\Models\AlumniJob;
use App\Models\JobApplication;
use App\Support\CvStore;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class JobApplicationCvController extends Controller
{
    public function __invoke(Request $request, AlumniJob $job, JobApplication $application)
    {
        $user = $request->user();

        // 404 throughout: a refusal would confirm that a CV is there.
        abort_unless($application->job_id === $job->id, 404);
        abort_unless(
            $job->user_id === $user->id
                || $application->user_id === $user->id
                || $user->can('manage jobs'),
            404
        );

        $path = $application->cv_path;

        // Only ever a file under cvs/, whatever the column holds.
        abort_unless(
            $path && str_starts_with($path, 'cvs/') && ! str_contains($path, '..') && CvStore::disk()->exists($path),
            404
        );

        $name = Str::slug($application->applicant?->name ?? '') ?: 'applicant';

        // Always a download, and never stored by Cloudflare or a shared cache.
        return CvStore::disk()->download($path, "cv-{$name}.".pathinfo($path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
