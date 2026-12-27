<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

/**
 * Finds (and replaces) references to a file inside HTML:
 *
 *  - shortcodes: [image src="..." id="12"] and [file_link,id=12]
 *  - hard-coded paths: /assets/Uploads/photo.jpg, resized variants (photo__ScaleWidth100.jpg),
 *    and protected / hashed paths (/assets/Uploads/a1b2c3d4e5/photo.jpg)
 *
 * No database or framework needed, so it is easy to test.
 */
class HtmlLinkMatcher
{
    /**
     * @param int    $id   file ID
     * @param string $path file path relative to the assets folder, e.g. Uploads/photo.jpg
     */
    public function __construct(
        private readonly int $id,
        private readonly string $path
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Cheap SQL LIKE patterns that every row mentioning ANY file matches. One scan with
     * these is far faster than one pattern per file. Confirm each row with matches().
     *
     * @return string[]
     */
    public static function like_patterns(): array
    {
        return ['%[image %', '%[file_link%', '%assets/%'];
    }

    public function matches(string $html): bool
    {
        // quick checks first: most text mentions neither this ID nor this file name
        if (! str_contains($html, (string) $this->id) && stripos($html, pathinfo($this->path, PATHINFO_FILENAME)) === false) {
            return false;
        }

        return preg_match($this->shortcodeRegex($this->id), $html) === 1
            || preg_match($this->pathRegex(), $html) === 1;
    }

    /**
     * True when the text links to the file by its path (not only by a shortcode with its ID).
     * Paths break when a file is moved or renamed, shortcodes do not.
     */
    public function matchesPath(string $html): bool
    {
        // the editor's own [image src="..." id="12"] is an ID link: its src is not what gets used
        return preg_match($this->pathRegex(), self::without_id_shortcodes($html)) === 1;
    }

    /**
     * Only the "assets/..." links in a text, one per line, with JSON escapes, URL encoding and HTML
     * entities undone. Links in [image] and [file_link] shortcodes with an ID are left out.
     */
    public static function path_links_in(string $text): string
    {
        $text = preg_replace_callback(
            '/\\\\+u([0-9a-f]{4})/i',
            static fn (array $found): string => (string) mb_chr((int) hexdec($found[1]), 'UTF-8'),
            $text
        ) ?? $text;
        $text = preg_replace('#\\\\+/#', '/', $text) ?? $text;
        $text = self::without_id_shortcodes(html_entity_decode(rawurldecode($text), ENT_QUOTES | ENT_HTML5));
        preg_match_all('#assets/[^"<>\r\n]*#i', $text, $found);

        return implode("\n", $found[0]);
    }

    public static function without_id_shortcodes(string $html): string
    {
        return preg_replace('/\[(?:image|file_link)\b[^\]]*?\bid\s*=\s*["\']?\d+[^\]]*\]/i', '', $html) ?? $html;
    }

    /**
     * Point everything that used to use this file at another file.
     */
    public function replaceWith(string $html, int $newId, string $newPath): string
    {
        $html = preg_replace($this->shortcodeRegex($this->id, true), '${1}' . $newId, $html) ?? $html;

        $newDirectory = self::directory_of($newPath);
        $newName = pathinfo($newPath, PATHINFO_FILENAME);
        $newExtension = pathinfo($newPath, PATHINFO_EXTENSION);

        // a root file is matched including its "assets/" prefix, so put that back
        $keep = $this->directory() === '' ? 'assets/' : '';

        return preg_replace_callback(
            $this->pathRegex(),
            static fn (array $found): string => $keep . ($newDirectory !== '' ? $newDirectory . '/' : '')
                . $newName . ($found['variant'] ?? '') . '.' . $newExtension,
            $html
        ) ?? $html;
    }

    public static function directory_of(string $path): string
    {
        $directory = dirname($path);

        return $directory === '.' ? '' : $directory;
    }

    protected function directory(): string
    {
        return self::directory_of($this->path);
    }

    protected function name(): string
    {
        return addcslashes(pathinfo($this->path, PATHINFO_FILENAME), '%_\\');
    }

    protected function shortcodeRegex(int $id, bool $captureStart = false): string
    {
        // [image ... id="12"] or [file_link,id=12] - but not id="120"
        $start = '(\[(?:image|file_link)\b[^\]]*?\bid\s*=\s*["\']?)';
        $start = $captureStart ? $start : '(?:' . substr($start, 1, -1) . ')';

        return '/' . $start . $id . '(?!\d)/i';
    }

    protected function pathRegex(): string
    {
        $directory = $this->directory();
        $prefix = $directory !== '' ? preg_quote($directory, '#') . '/' : 'assets/';
        $name = preg_quote(pathinfo($this->path, PATHINFO_FILENAME), '#');
        $extension = preg_quote(pathinfo($this->path, PATHINFO_EXTENSION), '#');

        // not part of a longer word or path (OtherUploads/...), optional hash folder, optional __Variant
        return '#(?<![\w.\-])' . $prefix . '(?:[0-9a-f]{10}/)?' . $name . '(?P<variant>__[A-Za-z0-9_\-]+)?\.' . $extension . '(?![\w\-])#i';
    }
}
