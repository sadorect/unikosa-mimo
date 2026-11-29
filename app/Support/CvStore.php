<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Job applicants' CVs. They sit on a private disk and are only ever streamed
 * through JobApplicationCvController, never linked from /storage.
 */
class CvStore
{
    public const DISK = 'local';

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * Flysystem makes private files and folders readable by their owner alone.
     * Here the web user and the deploy user are different accounts that share
     * access through ACLs, which an owner-only mode switches off. Group bits
     * turn them back on; "others" still get nothing.
     */
    public static function shareWithAppUsers(string $path): void
    {
        $disk = self::disk();

        if (! method_exists($disk, 'path')) {
            return;
        }

        $root = rtrim($disk->path(''), '/');
        $current = $disk->path($path);

        while (strlen($current) > strlen($root)) {
            $mode = is_dir($current) ? 0770 : 0660;

            // Only the owner may change a mode, and only a wrong one needs it.
            if ((fileperms($current) & 0777) !== $mode && ! @chmod($current, $mode)) {
                clearstatcache(true, $current);

                if ((fileperms($current) & 0070) === 0) {
                    throw new RuntimeException("Could not set permissions on {$current}.");
                }
            }

            $current = dirname($current);
        }
    }
}
