<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use finfo;
use GdImage;
use Imagick;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use Throwable;

/**
 * What File Review can show of a file, and how it is sent to the browser.
 *
 * Files may not be in the database, so nothing is known about them for sure: an image is only treated
 * as one when its content says so, only image formats with a safe reader are converted, and text is
 * always sent as plain text.
 */
class Preview
{
    use Configurable;
    use Injectable;

    private const KINDS = [
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg', 'tif', 'tiff', 'heic', 'heif', 'psd'],
        'pdf' => ['pdf'],
        'video' => ['mp4', 'm4v', 'webm', 'ogv', 'mov'],
        'audio' => ['mp3', 'wav', 'ogg', 'oga', 'm4a', 'aac', 'flac'],
        'text' => ['txt', 'csv', 'log', 'md', 'json', 'xml', 'yml', 'yaml', 'html', 'htm', 'css', 'js', 'ics', 'vcf', 'vtt', 'srt'],
    ];

    private const MEDIA_TYPES = [
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'mov' => 'video/quicktime',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'm4a' => 'audio/mp4',
        'aac' => 'audio/aac', 'flac' => 'audio/flac',
    ];

    // images the browser draws itself: content type => GD function that reads it
    private const BROWSER_IMAGES = [
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png' => 'imagecreatefrompng',
        'image/gif' => 'imagecreatefromgif',
        'image/webp' => 'imagecreatefromwebp',
        'image/avif' => 'imagecreatefromavif',
        'image/bmp' => 'imagecreatefrombmp',
        'image/x-ms-bmp' => 'imagecreatefrombmp',
        'image/vnd.microsoft.icon' => null,
        'image/x-icon' => null,
    ];

    // images the browser can not draw: content type => ImageMagick reader, the only one that is used
    private const CONVERTED_IMAGES = [
        'image/tiff' => 'tiff',
        'image/heic' => 'heic',
        'image/heif' => 'heic',
        'image/vnd.adobe.photoshop' => 'psd',
    ];

    private static int $thumb_size = 128;

    private static int $converted_size = 2000;

    // larger images are not opened, so a crafted file can not use up the server's memory
    private static int $max_pixels = 40_000_000;

    private static int $max_convert_bytes = 100_000_000;

    // images the server can not shrink are only used as their own thumbnail up to this size
    private static int $max_unshrunk_thumb_bytes = 500_000;

    private static int $max_text_bytes = 200_000;

    /**
     * @return string image | pdf | video | audio | text, or empty when there is nothing to show
     */
    public static function kindFor(string $extension): string
    {
        $extension = strtolower($extension);

        return (string) array_find_key(self::KINDS, static fn (array $extensions): bool => in_array($extension, $extensions, true));
    }

    /**
     * The first and last byte asked for by a "Range" header (players use it to skip through a file),
     * or null to send everything.
     *
     * @return ?array{int, int}
     */
    public static function byteRange(string $header, int $size): ?array
    {
        if ($size < 1 || preg_match('/^bytes=(\d*)-(\d*)$/D', $header, $found) !== 1 || $found[1] . $found[2] === '') {
            return null;
        }

        // "-500" means the last 500 bytes
        $start = $found[1] === '' ? max(0, $size - (int) $found[2]) : (int) $found[1];
        $end = $found[1] === '' || $found[2] === '' ? $size - 1 : min((int) $found[2], $size - 1);

        return $start <= $end ? [$start, $end] : null;
    }

    /**
     * What to send: the file itself ("path") or something made from it ("body").
     *
     * @param string $absolute a file that the caller has checked may be shown
     * @param bool $thumb a small picture for the list; only images have one
     *
     * @return ?array{type: string, path?: string, body?: string}
     */
    public function forFile(string $absolute, bool $thumb = false): ?array
    {
        $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
        $kind = static::kindFor($extension);
        if ($kind === '' || ($thumb && $kind !== 'image') || ! is_file($absolute) || ! is_readable($absolute)) {
            return null;
        }

        return match ($kind) {
            'image' => $this->image($absolute, $extension, $thumb),
            'pdf' => ['type' => 'application/pdf', 'path' => $absolute],
            'text' => $this->text($absolute),
            default => ['type' => self::MEDIA_TYPES[$extension], 'path' => $absolute],
        };
    }

    protected function image(string $absolute, string $extension, bool $thumb): ?array
    {
        // drawn as a picture only; it is sent with scripts blocked (see the admin)
        if ($extension === 'svg') {
            return ['type' => 'image/svg+xml', 'path' => $absolute];
        }

        $type = (string) new finfo(FILEINFO_MIME_TYPE)->file($absolute);
        if (isset(self::CONVERTED_IMAGES[$type])) {
            return $this->converted($absolute, self::CONVERTED_IMAGES[$type], (int) $this->config()->get($thumb ? 'thumb_size' : 'converted_size'));
        }

        if (! array_key_exists($type, self::BROWSER_IMAGES)) {
            return null;
        }

        if (! $thumb) {
            return ['type' => $type, 'path' => $absolute];
        }

        $dimensions = @getimagesize($absolute);
        if (is_array($dimensions) && $dimensions[0] > 0 && ! $this->isSmallEnough($dimensions[0], $dimensions[1])) {
            return null;
        }

        $body = $this->shrunk($absolute, self::BROWSER_IMAGES[$type]);
        if ($body !== null) {
            return ['type' => 'image/png', 'body' => $body];
        }

        // GD can not read every kind of BMP
        $converted = str_ends_with($type, 'bmp') ? $this->converted($absolute, 'bmp', (int) $this->config()->get('thumb_size')) : null;
        if ($converted !== null) {
            return $converted;
        }

        // e.g. an icon or an animated webp
        return filesize($absolute) <= (int) $this->config()->get('max_unshrunk_thumb_bytes') ? ['type' => $type, 'path' => $absolute] : null;
    }

    /**
     * A small PNG made with GD.
     */
    protected function shrunk(string $absolute, ?string $reader): ?string
    {
        $dimensions = @getimagesize($absolute);
        if ($reader === null || ! function_exists($reader) || ! $this->isSmallEnough((int) ($dimensions[0] ?? 0), (int) ($dimensions[1] ?? 0))) {
            return null;
        }

        $source = @$reader($absolute);
        if (! $source instanceof GdImage) {
            return null;
        }

        $ratio = min(1, (int) $this->config()->get('thumb_size') / max(imagesx($source), imagesy($source)));
        $width = max(1, (int) round(imagesx($source) * $ratio));
        $height = max(1, (int) round(imagesy($source) * $ratio));
        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        // phones save photos sideways with a note on which way is up
        $orientation = $reader === 'imagecreatefromjpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($absolute)['Orientation'] ?? 0) : 0;
        $angle = [3 => 180, 6 => 270, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $target = imagerotate($target, $angle, 0);
        }

        ob_start();
        imagepng($target);

        return (string) ob_get_clean();
    }

    /**
     * A PNG of an image the browser can not draw.
     */
    protected function converted(string $absolute, string $reader, int $size): ?array
    {
        if (! class_exists(Imagick::class) || filesize($absolute) > (int) $this->config()->get('max_convert_bytes')) {
            return null;
        }

        // a copy with a plain name: ImageMagick reads meaning into some characters in file names
        $copy = (string) tempnam(sys_get_temp_dir(), 'preview');
        try {
            if (! copy($absolute, $copy)) {
                return null;
            }

            // [0]: the first page, or the combined picture of a layered file
            $source = $reader . ':' . $copy . '[0]';
            $image = new Imagick();
            $image->pingImage($source);
            if (! $this->isSmallEnough($image->getImageWidth(), $image->getImageHeight())) {
                return null;
            }

            $image->clear();
            $image->readImage($source);
            if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
                $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
            }

            if (max($image->getImageWidth(), $image->getImageHeight()) > $size) {
                $image->thumbnailImage($size, $size, true);
            }

            $image->setImageFormat('png');
            $image->stripImage();

            return ['type' => 'image/png', 'body' => $image->getImageBlob()];
        } catch (Throwable) {
            return null;
        } finally {
            if (is_file($copy)) {
                unlink($copy);
            }
        }
    }

    protected function isSmallEnough(int $width, int $height): bool
    {
        return $width > 0 && $height > 0 && $width * $height <= (int) $this->config()->get('max_pixels');
    }

    /**
     * The start of a text file. Sent as plain text, so nothing in it is run.
     */
    protected function text(string $absolute): array
    {
        $max = (int) $this->config()->get('max_text_bytes');
        $text = (string) file_get_contents($absolute, false, null, 0, $max);
        if (filesize($absolute) > $max) {
            $text .= "\n\n... only the start of the file is shown. Download it to see the rest.";
        }

        return ['type' => 'text/plain; charset=utf-8', 'body' => $text];
    }
}
