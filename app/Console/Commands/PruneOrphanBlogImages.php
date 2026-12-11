<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Pictures are uploaded before a post is saved, so one that is added and then
 * dropped (or replaced) leaves a file behind. This removes uploads that no post
 * uses any more, once they are old enough that nobody could still be writing.
 */
class PruneOrphanBlogImages extends Command
{
    protected $signature = 'blog:prune-orphan-images {--hours=48 : Leave files newer than this alone} {--dry-run : List what would go, delete nothing}';

    protected $description = 'Delete uploaded blog pictures that no post (including drafts and deleted posts) uses';

    private const FOLDERS = ['blog', 'blog/inline'];
    private const IMAGE = '/\.(?:jpe?g|png|gif|webp)$/i';

    public function handle(): int
    {
        $disk = Storage::disk(config('filesystems.media_disk'));
        $cutoff = now()->subHours(max(1, (int) $this->option('hours')))->getTimestamp();
        $used = $this->usedNames();

        $removed = 0;
        $kept = 0;

        foreach (self::FOLDERS as $folder) {
            // files() lists one folder only, so blog/ never reaches into blog/inline/.
            foreach ($disk->files($folder) as $path) {
                if (! preg_match(self::IMAGE, $path)) {
                    continue;
                }

                if (isset($used[basename($path)]) || $disk->lastModified($path) > $cutoff) {
                    $kept++;
                    continue;
                }

                $this->line(($this->option('dry-run') ? 'would delete ' : 'deleting ').$path);

                if (! $this->option('dry-run')) {
                    $disk->delete($path);
                }

                $removed++;
            }
        }

        $this->info(($this->option('dry-run') ? 'Would remove ' : 'Removed ')."{$removed} unused picture(s); kept {$kept}.");

        return self::SUCCESS;
    }

    /** @return array<string, true> file names that a post still points at */
    private function usedNames(): array
    {
        $used = [];

        BlogPost::withTrashed()->select(['id', 'featured_image', 'body'])->chunkById(200, function ($posts) use (&$used) {
            foreach ($posts as $post) {
                preg_match_all('/[A-Za-z0-9_\-]+\.(?:jpe?g|png|gif|webp)/i', $post->featured_image.' '.$post->body, $matches);

                foreach ($matches[0] as $name) {
                    $used[$name] = true;
                }
            }
        });

        return $used;
    }
}
