<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DB;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Throwable;
use ZipArchive;

/**
 * Moves files that are not in the database out of public view, so they can be reviewed, downloaded,
 * put back or deleted.
 *
 * Each run is a "batch" folder: assets/.protected/_not-in-database/<date-time>/ with the files in
 * files/public/... and files/protected/..., and a manifest (one JSON line per file) that says where
 * each one came from. The line is written before the file is moved, so nothing moves without a record.
 */
class Quarantine
{
    use Configurable;
    use Injectable;

    public const FOLDER = '.protected/_not-in-database';

    private const MANIFEST = 'manifest.jsonl';

    private const QUEUE = 'queue.json';

    private static int $move_batch_size = 100;

    public static function isBatchName(string $name): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}-\d{6}$/D', $name) === 1;
    }

    /**
     * A path below the assets folder that can not climb out of it, and is not in the quarantine.
     */
    public static function isSafePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || self::isQuarantinePath($path)) {
            return false;
        }

        return array_intersect(explode('/', $path), ['', '.', '..']) === [];
    }

    public static function isQuarantinePath(string $diskPath): bool
    {
        return str_starts_with($diskPath . '/', self::FOLDER . '/');
    }

    /**
     * Where a file is kept inside its batch folder. No hidden folders, so a zip shows everything.
     */
    public static function storedPath(string $diskPath): string
    {
        return str_starts_with($diskPath, '.protected/')
            ? 'files/protected/' . substr($diskPath, strlen('.protected/'))
            : 'files/public/' . $diskPath;
    }

    /**
     * What would be moved, and what stays and why. The list of files is rebuilt first.
     *
     * @return array{move: array<string, int>, skipped: array<string, string>, missing: string[], oldVersions: int}
     *         move: path on disk => size; skipped: path => reason
     */
    public function plan(): array
    {
        $indexer = FileIndexer::singleton();
        $stats = $indexer->syncDisk();

        $wanted = [];
        $skipped = [];
        foreach (FileDetail::get()->filter('FileID', 0) as $row) {
            $path = (string) $row->Path;
            if ($row->InDatabase) {
                $skipped[$path] = 'Live site only: the website may still use it.';
            } elseif ($row->CopyState === FileIndexer::COPY_ONLY_VERSION) {
                $skipped[$path] = 'Resized copy of a file that is missing: it may be the only version left.';
            } elseif ($row->OnDisk) {
                $wanted[$path] = true;
            }
        }

        // every place on disk, public and protected, of the files we want
        $files = [];
        foreach ($indexer->walkDisk() as $path => $diskPath) {
            if (isset($wanted[(string) $path])) {
                $files[$diskPath] = (string) $path;
            }
        }

        $recorded = $indexer->recordedPaths();
        $missing = $indexer->missingRecordHashes();
        $links = $this->linkText();
        // not an old version of an existing file (those are not listed), so its record was deleted
        $deleted = $indexer->pathsInHistory();

        // a file and its resized copies stay or go together
        $groups = [];
        $keep = [];
        foreach ($files as $diskPath => $path) {
            $original = FileIndexer::originalOfCopy($path);
            $names = $original === null ? [] : FileIndexer::possibleOriginals($original);
            $group = current(array_filter($names, static fn (string $name): bool => isset($wanted[$name]))) ?: ($names[0] ?? $path);
            $groups[$diskPath] = $group;
            $absolute = ASSETS_PATH . '/' . $diskPath;

            if (array_any([$path, ...$names], fn (string $name): bool => $this->isLinked($links, $name))) {
                $keep[$group] = 'Linked from page content.';
            } elseif (isset($deleted[$path])) {
                $keep[$group] = 'Had a record that was deleted: check it, or restore the record.';
            } elseif (str_ends_with(strtolower($path), '.webp') && isset($recorded[substr($path, 0, -5)])) {
                $keep[$group] = 'Web (webp) version of a file in the database.';
            } elseif ($missing !== [] && is_readable($absolute) && isset($missing[(string) sha1_file($absolute)])) {
                $keep[$group] = 'Same content as a file in the database that is missing: it may be the only copy.';
            }
        }

        $move = [];
        foreach ($files as $diskPath => $path) {
            $absolute = ASSETS_PATH . '/' . $diskPath;
            $reason = $keep[$groups[$diskPath]] ?? null;
            if ($reason === null && (is_link($absolute) || ! is_readable($absolute) || ! is_writable(dirname($absolute)))) {
                $reason = 'Can not be read or moved.';
            }

            if ($reason === null) {
                $move[$diskPath] = (int) filesize($absolute);
            } else {
                $skipped[$diskPath] = $reason;
            }
        }

        ksort($move);
        ksort($skipped);

        return ['move' => $move, 'skipped' => $skipped, 'missing' => array_keys($missing), 'oldVersions' => $stats['skippedOldVersions']];
    }

    /**
     * Make a new batch with a fresh list of what to move. Nothing is moved yet.
     *
     * @return ?array{batch: string, total: int} null when the batch folder can not be made
     */
    public function start(): ?array
    {
        $plan = $this->plan();
        $batch = date('Y-m-d-His');
        $directory = $this->root() . '/' . $batch;
        if (! $this->protectRoot() || file_exists($directory) || ! mkdir($directory, 0775)) {
            return null;
        }

        $this->writeQueue($directory, array_keys($plan['move']), $plan['missing']);

        return ['batch' => $batch, 'total' => count($plan['move'])];
    }

    /**
     * Move the next few files of a batch. Every file is checked again first.
     *
     * @return ?array{moved: int, failed: array<string, string>, remaining: int} null for an unknown batch
     */
    public function moveRound(string $batch, int $memberID): ?array
    {
        $directory = $this->batchDirectory($batch);
        if ($directory === null || ! is_file($directory . '/' . self::QUEUE)) {
            return null;
        }

        $queue = json_decode((string) file_get_contents($directory . '/' . self::QUEUE), true, 512, JSON_THROW_ON_ERROR);
        $files = $queue['files'];
        $round = array_splice($files, 0, max(1, (int) $this->config()->get('move_batch_size')));

        $indexer = FileIndexer::singleton();
        $recorded = $indexer->recordedPaths();
        $missing = array_flip($queue['missing']);
        $moved = 0;
        $failed = [];
        foreach ($round as $diskPath) {
            $reason = $this->moveFile($directory, (string) $diskPath, $recorded, $missing, $memberID);
            if ($reason === null) {
                ++$moved;
            } else {
                $failed[(string) $diskPath] = $reason;
            }
        }

        if ($files === []) {
            unlink($directory . '/' . self::QUEUE);
            $indexer->syncDisk();
        } else {
            $this->writeQueue($directory, $files, $queue['missing']);
        }

        return ['moved' => $moved, 'failed' => $failed, 'remaining' => count($files)];
    }

    /**
     * @return array<string, array{files: int, size: int}> batch name => what is still in it, newest first
     */
    public function batches(): array
    {
        $batches = [];
        foreach (is_dir($this->root()) ? scandir($this->root(), SCANDIR_SORT_DESCENDING) : [] as $name) {
            if ($this->batchDirectory($name) === null) {
                continue;
            }

            $held = array_filter($this->entries($name), static fn (array $entry): bool => $entry['held']);
            $batches[$name] = ['files' => count($held), 'size' => (int) array_sum(array_column($held, 'size'))];
        }

        return $batches;
    }

    /**
     * The manifest of a batch. "held" says if the file is still in the batch.
     *
     * @return array<int, array{from: string, to: string, size: int, sha1: string, by: int, at: string, held: bool}>
     */
    public function entries(string $batch): array
    {
        $directory = $this->batchDirectory($batch);
        if ($directory === null || ! is_file($directory . '/' . self::MANIFEST)) {
            return [];
        }

        $entries = [];
        foreach (file($directory . '/' . self::MANIFEST, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            $from = (string) ($entry['from'] ?? '');
            // never trust a path that does not fit the pattern, even from our own file
            if (self::isSafePath($from) && ($entry['to'] ?? '') === self::storedPath($from)) {
                $entries[$from] = $entry + ['held' => is_file($directory . '/' . $entry['to'])];
            }
        }

        return array_values($entries);
    }

    /**
     * Put the files of a batch back where they were. Nothing is overwritten.
     *
     * @return ?array{restored: int, failed: array<string, string>} null for an unknown batch
     */
    public function restore(string $batch): ?array
    {
        $directory = $this->batchDirectory($batch);
        if ($directory === null) {
            return null;
        }

        $restored = 0;
        $failed = [];
        foreach ($this->entries($batch) as $entry) {
            if (! $entry['held']) {
                continue;
            }

            $target = ASSETS_PATH . '/' . $entry['from'];
            if (file_exists($target) || is_link($target)) {
                $failed[$entry['from']] = 'There is a file there already.';
            } elseif (! $this->makeDirectory(dirname($target)) || ! $this->isInside(dirname($target), ASSETS_PATH) || ! @rename($directory . '/' . $entry['to'], $target)) {
                $failed[$entry['from']] = 'Could not be moved.';
            } else {
                ++$restored;
            }
        }

        FileIndexer::singleton()->syncDisk();

        return ['restored' => $restored, 'failed' => $failed];
    }

    /**
     * Delete a batch and everything in it, for good.
     */
    public function delete(string $batch): bool
    {
        $directory = $this->batchDirectory($batch);
        if ($directory === null) {
            return false;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        return rmdir($directory);
    }

    /**
     * A zip of the files and manifest of a batch, in the server's temporary folder (not public).
     * The caller deletes it. Files are read from disk by ZipArchive, not held in memory.
     */
    public function zip(string $batch): ?string
    {
        $directory = $this->batchDirectory($batch);
        if ($directory === null || ! class_exists(ZipArchive::class)) {
            return null;
        }

        $temporary = (string) tempnam(sys_get_temp_dir(), 'quarantine');
        $done = false;
        try {
            $zip = new ZipArchive();
            if ($zip->open($temporary, ZipArchive::OVERWRITE) !== true) {
                return null;
            }

            $zip->addFile($directory . '/' . self::MANIFEST, self::MANIFEST);
            foreach ($this->entries($batch) as $entry) {
                if ($entry['held']) {
                    $zip->addFile($directory . '/' . $entry['to'], $entry['to']);
                }
            }

            $done = $zip->close();
        } catch (Throwable) {
            $done = false;
        } finally {
            if (! $done && is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $done ? $temporary : null;
    }

    /**
     * @param array<string, mixed> $recorded paths with a draft or live record
     * @param array<string, mixed> $missing content hashes of records whose file is missing
     * @return ?string why it was not moved, or null when it was
     */
    protected function moveFile(string $directory, string $diskPath, array $recorded, array $missing, int $memberID): ?string
    {
        $source = ASSETS_PATH . '/' . $diskPath;
        if (! self::isSafePath($diskPath) || ! is_file($source) || is_link($source) || ! $this->isInside(dirname($source), ASSETS_PATH)) {
            return 'No longer there.';
        }

        if (isset($recorded[FileIndexer::pathFromDiskPath($diskPath)])) {
            return 'It is in the database now.';
        }

        $hash = @sha1_file($source);
        if ($hash === false) {
            return 'Can not be read.';
        }

        if (isset($missing[$hash])) {
            return 'Same content as a file in the database that is missing: it may be the only copy.';
        }

        $to = self::storedPath($diskPath);
        $target = $directory . '/' . $to;
        if (file_exists($target) || ! $this->makeDirectory(dirname($target))) {
            return 'Could not be moved.';
        }

        $line = json_encode([
            'from' => $diskPath,
            'to' => $to,
            'size' => (int) filesize($source),
            'sha1' => $hash,
            'by' => $memberID,
            'at' => date('c'),
        ]);
        // a file name that is not valid UTF-8 can not be recorded, so it stays
        if ($line === false || file_put_contents($directory . '/' . self::MANIFEST, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            return 'Could not be recorded, so it was not moved.';
        }

        return @rename($source, $target) ? null : 'Could not be moved.';
    }

    /**
     * Every "assets/..." link in every text column, draft and live (old versions do not count).
     */
    protected function linkText(): string
    {
        $skip = [(string) FileDetail::config()->get('table_name'), 'File', 'File_Live'];
        $found = [];
        $recordIDs = array_fill_keys(array_map('intval', array_merge(
            DB::query('SELECT "ID" FROM "File"')->column(),
            DB::query('SELECT "ID" FROM "File_Live"')->column()
        )), true);
        foreach (DB::table_list() as $table) {
            if (str_ends_with($table, '_Versions') || str_starts_with($table, '_obsolete') || in_array($table, $skip, true)) {
                continue;
            }

            foreach (DB::field_list($table) as $column => $specification) {
                if (preg_match('/^(var)?char|^(tiny|medium|long)?text|^json/i', (string) $specification) !== 1) {
                    continue;
                }

                // table and column names come from the database itself
                $rows = DB::prepared_query('SELECT "' . $column . '" AS "Text" FROM "' . $table . '" WHERE "' . $column . '" LIKE ?', ['%assets%']);
                foreach ($rows as $row) {
                    $found[] = HtmlLinkMatcher::path_links_in($this->withoutDeadIDs((string) $row['Text'], $recordIDs));
                }
            }
        }

        return implode("\n", array_unique($found));
    }

    /**
     * An [image] or [file_link] whose record was deleted can still show its src, so take the dead
     * ID out: the address then counts as a link.
     *
     * @param array<int, bool> $recordIDs
     */
    protected function withoutDeadIDs(string $text, array $recordIDs): string
    {
        return (string) preg_replace_callback(
            '/(\[(?:image|file_link)\b[^\]]*?)\bid\s*=\s*["\']?(\d+)["\']?/i',
            static fn (array $found): string => isset($recordIDs[(int) $found[2]]) ? $found[0] : $found[1],
            $text
        );
    }

    protected function isLinked(string $links, string $path): bool
    {
        if (stripos($links, pathinfo($path, PATHINFO_FILENAME)) === false) {
            return false;
        }

        return pathinfo($path, PATHINFO_EXTENSION) === ''
            ? stripos($links, $path) !== false
            : new HtmlLinkMatcher(0, $path)->matchesPath($links);
    }

    protected function root(): string
    {
        return ASSETS_PATH . '/' . self::FOLDER;
    }

    /**
     * Make the quarantine folder and block it from the web (Apache and IIS), before anything goes in.
     */
    protected function protectRoot(): bool
    {
        if (! $this->makeDirectory($this->root())) {
            return false;
        }

        $files = [
            '.htaccess' => "Require all denied\n",
            'web.config' => '<?xml version="1.0" encoding="utf-8"?>' . "\n"
                . '<configuration><system.webServer><security><authorization>'
                . '<remove users="*" roles="" verbs="" /><add accessType="Deny" users="*" />'
                . '</authorization></security></system.webServer></configuration>' . "\n",
        ];
        foreach ($files as $name => $content) {
            if (file_put_contents($this->root() . '/' . $name, $content) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The folder of an existing batch. The name is checked, so it can not point anywhere else.
     */
    protected function batchDirectory(string $batch): ?string
    {
        $directory = $this->root() . '/' . $batch;

        return self::isBatchName($batch) && is_dir($directory) && $this->isInside($directory, $this->root()) ? $directory : null;
    }

    /**
     * Is this folder (after following links) the parent folder or below it?
     */
    protected function isInside(string $directory, string $parent): bool
    {
        $directory = realpath($directory);
        $parent = realpath($parent);

        return $directory !== false && $parent !== false && str_starts_with($directory . '/', $parent . '/');
    }

    protected function makeDirectory(string $directory): bool
    {
        return is_dir($directory) || @mkdir($directory, 0775, true) || is_dir($directory);
    }

    /**
     * @param string[] $files
     * @param string[] $missing
     */
    protected function writeQueue(string $directory, array $files, array $missing): void
    {
        file_put_contents(
            $directory . '/' . self::QUEUE,
            json_encode(['files' => array_values($files), 'missing' => $missing], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            LOCK_EX
        );
    }
}
