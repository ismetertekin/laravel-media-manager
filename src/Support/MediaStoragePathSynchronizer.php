<?php

namespace Yazilim360\MediaManager\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;
use Yazilim360\MediaManager\Models\Folder;
use Yazilim360\MediaManager\Models\MediaManager;

/**
 * PathGenerator ile disk üstü klasörün eşleşmesini sağlar.
 * UI’den klasör taşıma sadece custom_properties güncelliyorsa dosyalar eski yolda kalır; bu sınıf taşır.
 */
class MediaStoragePathSynchronizer
{
    public function __construct(
        protected PathGenerator $pathGenerator = new PathGenerator,
    ) {}

    /**
     * Medya kaydı MediaManager’a ait değilse veya zaten doğru yerdeyse false.
     */
    public function syncDiskPathForMedia(Media $media): bool
    {
        if (! $this->isMediaManagerMedia($media)) {
            return false;
        }

        $disk = $this->disk($media);
        $base = trim(config('media-manager.disk_path', 'media-manager'), '/');
        $expectedDir = rtrim($this->pathGenerator->getPath($media), '/');
        $expectedFile = $expectedDir.'/'.$media->file_name;

        if ($disk->exists($expectedFile)) {
            return false;
        }

        $legacyDir = $this->resolveLegacyDir($disk, $base, $media, $expectedDir);

        if ($legacyDir === null || $legacyDir === $expectedDir) {
            return false;
        }

        $this->moveTree($disk, $legacyDir, $expectedDir);

        return true;
    }

    /**
     * Medya klasörü değiştikten SONRA çağrılır; $oldDir değişiklikten ÖNCE
     * {@see expectedDirectory()} ile alınan eski dizindir. Tüm ağaç (dönüşümler,
     * varyantlar) yeni yola taşınır.
     */
    public function relocate(Media $media, string $oldDir): bool
    {
        if (! $this->isMediaManagerMedia($media)) {
            return false;
        }

        $disk = $this->disk($media);
        $newDir = rtrim($this->pathGenerator->getPath($media), '/');
        $oldDir = rtrim($oldDir, '/');

        if ($oldDir === $newDir || ! $disk->exists($oldDir)) {
            return false;
        }

        $this->moveTree($disk, $oldDir, $newDir);

        return true;
    }

    /**
     * Dry-run / rapor için: dosya beklenen yerde değilse eski kök dizin (taşıma kaynağı).
     */
    public function findLegacyDirectory(Media $media): ?string
    {
        if (! $this->isMediaManagerMedia($media)) {
            return null;
        }

        $disk = $this->disk($media);
        $base = trim(config('media-manager.disk_path', 'media-manager'), '/');
        $expectedDir = rtrim($this->pathGenerator->getPath($media), '/');
        $expectedFile = $expectedDir.'/'.$media->file_name;

        if ($disk->exists($expectedFile)) {
            return null;
        }

        return $this->resolveLegacyDir($disk, $base, $media, $expectedDir);
    }

    public function expectedDirectory(Media $media): string
    {
        return rtrim($this->pathGenerator->getPath($media), '/');
    }

    protected function isMediaManagerMedia(Media $media): bool
    {
        return $media->model_type === MediaManager::class;
    }

    protected function disk(Media $media): Filesystem
    {
        return Storage::disk($media->disk ?: config('media-manager.disk', 'public'));
    }

    /**
     * Moves a directory with everything below it. Object storage (S3, R2 …) has no directories, so files
     * are moved one by one: all of them are copied and verified first, the source is removed only afterwards.
     *
     * @throws RuntimeException when a file cannot be copied; the source is left untouched.
     */
    public function moveTree(Filesystem $disk, string $from, string $to): void
    {
        $from = trim($from, '/');
        $to = trim($to, '/');

        // A tree moved into itself would copy its own copies (object storage) or fail half way (local).
        if ($from === '' || $to === '' || str_starts_with($to.'/', $from.'/') || str_starts_with($from.'/', $to.'/')) {
            throw new RuntimeException("Cannot move [{$from}] to [{$to}].");
        }

        $local = StoredFile::isLocal($disk);

        // A local disk can rename the whole directory at once.
        if ($local && ! $disk->exists($to)) {
            $disk->makeDirectory(dirname($to));

            if ($disk->move($from, $to)) {
                return;
            }
        }

        // Object storage needs no directories; creating them there only adds empty marker objects.
        if ($local) {
            $disk->makeDirectory($to);
        }

        $files = $disk->allFiles($from);
        $existing = array_flip($disk->allFiles($to));
        $created = [];

        try {
            foreach ($files as $path) {
                $target = $to.'/'.Str::after($path, $from.'/');

                if ($local) {
                    $disk->makeDirectory(dirname($target));
                }

                $copied = $disk->copy($path, $target);

                if (! isset($existing[$target])) {
                    $created[] = $target;
                }

                // copy() reports false only when the disk does not throw; the size catches a truncated copy.
                if (! $copied || $disk->size($target) !== $disk->size($path)) {
                    throw new RuntimeException("Could not copy [{$path}] to [{$target}].");
                }
            }
        } catch (Throwable $e) {
            rescue(fn () => $disk->delete($created));

            throw $e;
        }

        // Every file is at its new place: a failed cleanup leaves leftovers, it must not undo the move.
        rescue(fn () => $disk->deleteDirectory($from));
    }

    protected function resolveLegacyDir(Filesystem $disk, string $base, Media $media, string $expectedDir): ?string
    {
        $candidates = [];

        $candidates[] = $base.'/'.$media->id;
        $candidates[] = $base.'/products/'.$media->id;

        $folderId = $media->getCustomProperty('folder_id');
        if ($folderId && ($folder = Folder::find($folderId))) {
            $slugPath = trim($folder->nestedSlugPath(), '/');
            if ($slugPath !== '') {
                $candidates[] = $base.'/'.$slugPath.'/'.$media->id;
            }
        }

        $candidates = array_unique(array_filter($candidates));

        foreach ($candidates as $dir) {
            if ($dir === $expectedDir) {
                continue;
            }
            if ($disk->exists($dir.'/'.$media->file_name)) {
                return $dir;
            }
        }

        return null;
    }
}
