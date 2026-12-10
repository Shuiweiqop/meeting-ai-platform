<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Where meeting recordings live: the private local disk (development) or S3
 * (production), chosen by RECORDINGS_DISK. Uploads and FFmpeg always work on
 * local files first; this class moves finished files to the recordings disk
 * and brings them back when the pipeline needs a local copy.
 */
final class Recordings
{
    public static function diskName(): string
    {
        return config('filesystems.recordings', 'local');
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    public static function isLocal(): bool
    {
        return self::diskName() === 'local';
    }

    /**
     * Moves a file that is already on the local disk to the recordings disk.
     * Does nothing when recordings are stored locally.
     */
    public static function storeFromLocal(string $relativePath): void
    {
        if (self::isLocal()) {
            return;
        }

        $stream = Storage::disk('local')->readStream($relativePath);

        try {
            // The s3 disk does not throw by default; a false return means nothing was written.
            if (! self::disk()->writeStream($relativePath, $stream)) {
                throw new RuntimeException("Could not write {$relativePath} to the ".self::diskName().' disk.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        Storage::disk('local')->delete($relativePath);
    }

    /**
     * Copies a recording from the recordings disk to a local path, for FFmpeg.
     * Returns the local relative path it wrote.
     */
    public static function downloadToLocal(string $relativePath, string $localRelativePath): string
    {
        $stream = self::disk()->readStream($relativePath);

        if (! $stream) {
            throw new RuntimeException("Recording {$relativePath} not found on the ".self::diskName().' disk.');
        }

        try {
            Storage::disk('local')->writeStream($localRelativePath, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $localRelativePath;
    }
}
