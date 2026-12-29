<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Jenssegers\ImageHash\ImageHash;
use Jenssegers\ImageHash\Implementations\DifferenceHash;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Throwable;

/**
 * Works out the slow-to-calculate details of a file (size, dimensions, image hash,
 * average colour) and stores them in the throw-away FileDetail table.
 */
class FileScanner
{
    use Injectable;
    use Configurable;

    /**
     * Raster formats we can hash. SVG and friends have no pixels to compare.
     */
    private static array $hashable_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /**
     * Do not try to hash images with more pixels than this (memory!).
     */
    private static int $max_pixels_to_hash = 50_000_000;

    /**
     * Do not read files bigger than this (bytes) to hash them.
     */
    private static int $max_bytes_to_hash = 40_000_000;

    /**
     * Images are shrunk to this many pixels (longest side) before hashing, which is fast
     * and makes the hash the same however big the original is.
     */
    private static int $hash_source_size = 128;

    private ?ImageManager $manager = null;

    private ?ImageHash $hasher = null;

    /**
     * Distance between two hex hashes (number of different bits), null when either is empty
     * or they are not the same length.
     */
    public static function distance(?string $hexA, ?string $hexB): ?int
    {
        if (! $hexA || ! $hexB || strlen($hexA) !== strlen($hexB) || strlen($hexA) % 8 !== 0) {
            return null;
        }

        $distance = 0;
        foreach (str_split($hexA, 8) as $i => $chunkA) {
            $chunkB = substr($hexB, $i * 8, 8);
            $distance += substr_count(decbin(hexdec($chunkA) ^ hexdec($chunkB)), '1');
        }

        return $distance;
    }

    /**
     * What we compare to see if a file changed. Some old records have no hash at all: they get
     * a placeholder, so they are not scanned again every night.
     */
    public static function hash_of(File $file): string
    {
        return (string) $file->getHash() ?: '-';
    }

    public function isStale(File $file, ?FileDetail $detail): bool
    {
        return ! $detail instanceof FileDetail
            || ! $detail->ContentHash
            || $detail->ContentHash !== self::hash_of($file)
            // a file on disk with no size was most likely not read properly last time
            || ((int) $detail->SizeBytes === 0 && FileIndexer::singleton()->isReadable($file));
    }

    /**
     * Scan if there is nothing yet, or if the file changed since we last looked.
     */
    public function ensure(File $file): ?FileDetail
    {
        if ($file instanceof Folder) {
            return null;
        }

        $detail = FileDetail::get_for_file((int) $file->ID);
        if ($this->isStale($file, $detail)) {
            return $this->scan($file, $detail);
        }

        return $detail;
    }

    public function scan(File $file, ?FileDetail $detail = null): ?FileDetail
    {
        if ($file instanceof Folder) {
            return null;
        }

        // a missing file may only have a wrong hash: fix that first, so the hash we store is the right one
        $file = FileIndexer::singleton()->repairedFile($file);
        // identity first (name, path, status, source, on disk), then what reading the file tells us
        $detail = FileIndexer::singleton()->syncFile($file, $detail, false);
        $detail->ContentHash = self::hash_of($file);
        $detail->SizeBytes = 0;
        $detail->Width = 0;
        $detail->Height = 0;
        $detail->ImageHash = null;
        $detail->AvgColor = null;
        $detail->ColorSortKey = 0;
        $detail->LooksSameCount = 0;

        try {
            if (FileIndexer::singleton()->isReadable($file)) {
                $detail->SizeBytes = (int) min((int) $file->getAbsoluteSize(), 2_147_483_647);
                $this->addImageDetails($file, $detail);
            }
        } catch (Throwable) {
            // a broken file must not stop us scanning the rest. It is shown as "not scanned" details.
        }

        $detail->Scanned = DBDatetime::now()->Rfc2822();
        $detail->write();

        return $detail;
    }

    /**
     * Reads the file once: the dimensions come from its header, and the same bytes are
     * decoded (shrunk) for the hash and colour. Much cheaper than asking the file for its
     * width, then its height, then reading it again.
     */
    protected function addImageDetails(File $file, FileDetail $detail): void
    {
        if ($file->appCategory() !== 'image') {
            return;
        }

        $extension = strtolower((string) $file->getExtension());
        if (! in_array($extension, $this->config()->get('hashable_extensions'), true)
            || $detail->SizeBytes > (int) $this->config()->get('max_bytes_to_hash')) {
            // SVG and very large files: no hash, but the size is still worth knowing
            $detail->Width = (int) $file->getWidth();
            $detail->Height = (int) $file->getHeight();

            return;
        }

        $stream = $file->getStream();
        $bytes = is_resource($stream) ? stream_get_contents($stream) : false;
        if (! is_string($bytes) || $bytes === '') {
            return;
        }

        $dimensions = getimagesizefromstring($bytes);
        if (! is_array($dimensions)) {
            return;
        }

        [$width, $height] = $dimensions;
        $detail->Width = (int) $width;
        $detail->Height = (int) $height;
        if ($width * $height > (int) $this->config()->get('max_pixels_to_hash')) {
            return;
        }

        $size = (int) $this->config()->get('hash_source_size');
        $small = $this->manager()->read($bytes)->scaleDown($size, $size)->toPng()->toString();
        unset($bytes);
        // toHex() drops leading zeros, but we compare fixed-length (16 character) hashes
        $detail->ImageHash = str_pad($this->hasher()->hash($small)->toHex(), 16, '0', STR_PAD_LEFT);

        [$red, $green, $blue] = array_map(
            'intval',
            array_slice($this->manager()->read($small)->resize(1, 1)->pickColor(0, 0)->toArray(), 0, 3)
        );
        $detail->AvgColor = sprintf('#%02x%02x%02x', $red, $green, $blue);
        $detail->ColorSortKey = self::color_sort_key($red, $green, $blue);
    }

    /**
     * One number that sorts colours like a rainbow: hue first (0 - 359), then lightness.
     * Greys (hardly any colour) sort after the rainbow, from dark to light.
     */
    public static function color_sort_key(int $red, int $green, int $blue): int
    {
        $r = $red / 255;
        $g = $green / 255;
        $b = $blue / 255;
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $lightness = (int) round(($max + $min) / 2 * 99);
        $delta = $max - $min;
        $saturation = $delta === 0.0 ? 0.0 : $delta / (1 - abs($max + $min - 1) ?: 1);
        if ($saturation < 0.12) {
            return 100_000 + $lightness;
        }

        $hue = match ($max) {
            $r => fmod(($g - $b) / $delta, 6),
            $g => ($b - $r) / $delta + 2,
            default => ($r - $g) / $delta + 4,
        };
        $hue = (int) round($hue * 60);
        if ($hue < 0) {
            $hue += 360;
        }

        return ($hue % 360) * 100 + $lightness;
    }

    protected function manager(): ImageManager
    {
        return $this->manager ??= new ImageManager(extension_loaded('imagick') ? new ImagickDriver() : new GdDriver());
    }

    protected function hasher(): ImageHash
    {
        return $this->hasher ??= new ImageHash(new DifferenceHash(8), $this->manager());
    }
}
