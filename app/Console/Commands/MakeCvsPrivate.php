<?php

namespace App\Console\Commands;

use App\Models\JobApplication;
use App\Support\CvStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Moves CVs uploaded before they went private off the public disk. Safe to run
 * again. --reverse puts them back, for rolling the code change back.
 */
class MakeCvsPrivate extends Command
{
    protected $signature = 'cvs:make-private {--dry-run : Report only} {--reverse : Move back to the public disk}';

    protected $description = 'Move job application CVs from public to private storage';

    public function handle(): int
    {
        return $this->option('reverse') ? $this->reverse() : $this->forward();
    }

    private function forward(): int
    {
        $public = Storage::disk(config('filesystems.media_disk'));
        $dry = (bool) $this->option('dry-run');

        // Checked first: finding out at the delete would leave the database
        // moved on and the public copy still being served.
        if ($locked = $this->foldersWeCannotEmpty($public)) {
            $this->error('Cannot delete from: '.implode(', ', $locked).'. Nothing was changed.');
            $this->line('Fix the ownership of the public cvs folder, then run this again.');

            return self::FAILURE;
        }

        $moved = 0;
        $missing = 0;

        // Every file under cvs/, including any no application points at.
        foreach ($public->allFiles('cvs') as $path) {
            if (! $dry) {
                $this->copy($public, CvStore::disk(), $path);
                CvStore::shareWithAppUsers($path);
            }
            $moved++;
        }

        // Point rows at the private path before any public copy is removed.
        foreach (JobApplication::whereNotNull('cv_path')->get() as $application) {
            $at = strpos($application->cv_path, 'cvs/');
            $path = $at === false ? null : substr($application->cv_path, $at);

            if ($path === null || (! CvStore::disk()->exists($path) && ! ($dry && $public->exists($path)))) {
                $this->warn("Application {$application->id}: CV file not found; left as it is.");
                $missing++;

                continue;
            }

            if (! $dry && $application->cv_path !== $path) {
                $application->forceFill(['cv_path' => $path])->saveQuietly();
            }
        }

        if (! $dry) {
            foreach ($public->allFiles('cvs') as $path) {
                if (! $public->delete($path)) {
                    throw new RuntimeException("Could not remove the public copy of {$path}.");
                }
            }
            $public->deleteDirectory('cvs');
        }

        $this->info(($dry ? 'Would move' : 'Moved')." {$moved} file(s) to private storage. Missing: {$missing}.");

        return $missing ? self::FAILURE : self::SUCCESS;
    }

    /** Public folders holding CVs that this user could not delete from. */
    private function foldersWeCannotEmpty($public): array
    {
        if (! method_exists($public, 'path')) {
            return [];
        }

        return collect($public->allFiles('cvs'))
            ->map(fn (string $path) => dirname($path))
            ->unique()
            ->reject(fn (string $folder) => is_writable($public->path($folder)))
            ->values()
            ->all();
    }

    private function reverse(): int
    {
        $public = Storage::disk(config('filesystems.media_disk'));
        $moved = 0;

        foreach (CvStore::disk()->allFiles('cvs') as $path) {
            if (! $this->option('dry-run')) {
                $this->copy(CvStore::disk(), $public, $path);
                $public->setVisibility($path, 'public');
                // The old code uploads here as the web user, a different
                // account from whoever runs this.
                if (method_exists($public, 'path')) {
                    @chmod($public->path(dirname($path)), 0775);
                    @chmod($public->path('cvs'), 0775);
                }
                JobApplication::where('cv_path', $path)->get()
                    ->each(fn (JobApplication $a) => $a->forceFill(['cv_path' => $public->url($path)])->saveQuietly());
                CvStore::disk()->delete($path);
            }
            $moved++;
        }

        $this->info("Moved {$moved} file(s) back to public storage.");

        return self::SUCCESS;
    }

    /** Copy, then prove the copy matches before anyone deletes the source. */
    private function copy($from, $to, string $path): void
    {
        $contents = $from->get($path);

        if ($contents === null || ! $to->put($path, $contents) || $to->get($path) !== $contents) {
            throw new RuntimeException("Copy of {$path} could not be verified. Nothing was deleted.");
        }
    }
}
