<?php

namespace Yazilim360\MediaManager\Support;

use FFMpeg\FFProbe;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Reads technical metadata (pixel size, video duration) into custom_properties.
 */
class MediaAnalyzer
{
    /** @var array<int|string, string> media key → local file standing in for its original */
    protected static array $localSources = [];

    public function __construct(protected ImageEditor $editor = new ImageEditor) {}

    public function analyze(Media $media): void
    {
        $mime = (string) $media->mime_type;

        try {
            if (ImageEditor::supports($mime) || $mime === 'image/svg+xml') {
                $this->analyzeImage($media, $mime);
            } elseif (str_starts_with($mime, 'video/')) {
                $this->analyzeVideo($media);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function analyzeImage(Media $media, string $mime): void
    {
        $this->withLocalCopy($media, function (string $path) use ($media, $mime) {
            $dims = $mime === 'image/svg+xml' ? null : $this->editor->dimensions($path, $mime);

            if ($dims) {
                $media->setCustomProperty('width', $dims[0]);
                $media->setCustomProperty('height', $dims[1]);
                $media->save();
            }
        });
    }

    protected function analyzeVideo(Media $media): void
    {
        // Already probed while uploading.
        if ($media->getCustomProperty('width') && $media->getCustomProperty('duration') !== null) {
            return;
        }

        $this->withLocalCopy($media, function (string $path) use ($media) {
            foreach ($this->videoInfo($path) as $key => $value) {
                $media->setCustomProperty($key, $value);
            }

            $media->save();
        });
    }

    /**
     * width / height / duration of a local video file (empty when ffprobe is unavailable).
     * Safe to call before the file is attached to a media model.
     *
     * @return array{width?:int,height?:int,duration?:float}
     */
    public function videoInfo(string $path): array
    {
        $ffprobe = Binaries::ffprobe();
        if (! $ffprobe) {
            return [];
        }

        try {
            $probe = FFProbe::create(['ffprobe.binaries' => $ffprobe]);
            $info = [];

            if ($stream = $probe->streams($path)->videos()->first()) {
                $info['width'] = (int) $stream->get('width');
                $info['height'] = (int) $stream->get('height');
            }

            if ($duration = $probe->format($path)->get('duration')) {
                $info['duration'] = round((float) $duration, 2);
            }

            return $info;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Runs $callback while $path stands in for the stored original of $media (the upload's own temp file),
     * so the analysis, poster and variants right after an upload do not download it back from remote storage.
     */
    public static function usingLocalSource(Media $media, string $path, callable $callback): mixed
    {
        $key = $media->getKey();
        static::$localSources[$key] = $path;

        try {
            return $callback();
        } finally {
            unset(static::$localSources[$key]);
        }
    }

    /**
     * Run $callback with a readable local path to the original file (downloads
     * from remote disks into a temp file).
     */
    public function withLocalCopy(Media $media, callable $callback): mixed
    {
        $known = static::$localSources[$media->getKey()] ?? null;

        if ($known !== null && is_file($known)) {
            return $callback($known);
        }

        $disk = Storage::disk($media->disk);
        $relative = $media->getPathRelativeToRoot();

        if ($media->getDiskDriverName() === 'local') {
            return $callback($disk->path($relative));
        }

        // The extension helps ffmpeg with containers it cannot sniff; the copy is streamed, videos never sit in memory.
        $tmp = tempnam(sys_get_temp_dir(), 'mm_');
        $path = $tmp.'.'.(pathinfo($media->file_name, PATHINFO_EXTENSION) ?: 'bin');

        try {
            $this->download($disk, $relative, $path);

            return $callback($path);
        } finally {
            @unlink($tmp);
            @unlink($path);
        }
    }

    protected function download(Filesystem $disk, string $relative, string $path): void
    {
        $source = $disk->readStream($relative);

        if (! is_resource($source)) {
            throw new RuntimeException("Could not read [{$relative}].");
        }

        $target = fopen($path, 'wb');

        try {
            if ($target === false || stream_copy_to_stream($source, $target) === false) {
                throw new RuntimeException("Could not download [{$relative}].");
            }
        } finally {
            is_resource($target) && fclose($target);
            is_resource($source) && fclose($source);
        }
    }
}
