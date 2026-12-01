<?php

namespace Yazilim360\MediaManager\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;

/**
 * Writes the package's own files (variants, posters) the way Spatie writes the originals, so object storage
 * (S3, R2 …) serves them with the right Content-Type and the same Cache-Control.
 */
class StoredFile
{
    public static function put(Filesystem $disk, string $path, string $localFile, string $mime): void
    {
        $stream = fopen($localFile, 'r');

        if ($stream === false) {
            throw new RuntimeException("Could not read [{$localFile}].");
        }

        try {
            $options = array_merge(['ContentType' => $mime], (array) config('media-library.remote.extra_headers', []));

            if ($disk->put($path, $stream, $options) === false) {
                throw new RuntimeException("Could not write [{$path}].");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public static function isLocal(Filesystem $disk): bool
    {
        return $disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter;
    }
}
