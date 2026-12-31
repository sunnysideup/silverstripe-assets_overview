<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use RecursiveDirectoryIterator;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use RecursiveIteratorIterator;
use SilverStripe\Assets\File;
use SilverStripe\Assets\FilenameParsing\NaturalFileIDHelper;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DB;
use Sunnysideup\AssetsOverview\Files\AllFilesInfo;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Sunnysideup\ResizeAllImages\Api\FileHasher;

/**
 * Keeps FileDetail (one row for every file) in step with reality:
 *
 *  - database files: name, title, path, status, source, on disk or not (cheap, no file reading)
 *  - files that only have a live record (removed from draft, but still on the live site)
 *  - disk files that are not in the database (and not just an old version or a resized copy)
 *  - counts of same-name, identical and look-alike files
 *
 * Reading images (size, hash, colour) is FileScanner's job, and usage is UsageFinder's.
 */
class FileIndexer
{
    use Extensible;
    use Injectable;
    use Configurable;

    /**
     * What the Folder column holds for a file that is not in a folder (an empty value is stored as NULL,
     * which a filter can not pick).
     */
    public const TOP_LEVEL_FOLDER = '/';

    /**
     * Status of a file that has a live record but no draft record.
     */
    public const STATUS_LIVE_ONLY = 'liveonly';

    /**
     * A resized copy whose original has no record.
     */
    public const COPY_LEFTOVER = 'leftover';

    /**
     * A resized copy whose original has a record but is not on disk: maybe the only version left.
     */
    public const COPY_ONLY_VERSION = 'onlycopy';

    private static int $warn_size_bytes = 500000;

    private static int $bad_size_bytes = 2000000;

    private static int $huge_size_bytes = 10000000;

    /**
     * Images with a longer side than this (pixels) get a warning.
     */
    private static int $warn_dimension = 3000;

    /**
     * Images this many bits apart (of 64) look the same. 0 is identical.
     */
    private static int $similar_distance = 5;

    /**
     * A disk file whose path is in the version history of a file that still exists is an old version,
     * not a stray file.
     */
    private static bool $ignore_files_in_version_history = true;

    /**
     * A file that is in the database but not found on disk may have a wrong hash (the file is
     * there, but its hash in the database is out of date). The central fixer of
     * sunnysideup/resize-all-images looks for such files and corrects the hash. Only missing
     * files are looked at.
     */
    private static bool $fix_hashes_of_missing_files = true;

    /**
     * Disk files that are not "real" files are left out, using the same rules as the older
     * overview of this module (AllFilesInfo.not_real_file_substrings, and error pages).
     */
    private static array $extra_ignored_substrings = [
        '/_tinymce/',
        '/web.config',
        // CSS and JavaScript the framework builds: made again when missing
        '/_combinedfiles/',
    ];

    protected static ?array $popcount = null;

    protected int $hashesFixed = 0;

    /**
     * A path as it is compared: no leading or trailing slash, and no double slashes.
     */
    public static function normalisePath(string $path): string
    {
        return trim((string) preg_replace('#/{2,}#', '/', $path), '/');
    }

    /**
     * The path the database would know a file by, from its path on disk (both from the assets folder).
     */
    public static function pathFromDiskPath(string $diskPath): string
    {
        if (! str_starts_with($diskPath, '.protected/')) {
            return $diskPath;
        }

        // protected files live in .protected/<folder>/<10 character hash>/<name>; the folder is optional
        return (string) preg_replace('#(^|/)[0-9a-f]{10}/([^/]+)$#', '$1$2', substr($diskPath, strlen('.protected/')));
    }

    /**
     * The file a resized copy was made from (both paths from the assets folder), or null when the path
     * is not that of a resized copy.
     */
    public static function originalOfCopy(string $path): ?string
    {
        $parsed = (new NaturalFileIDHelper())->parseFileID($path);

        return $parsed && $parsed->getVariant() !== '' ? $parsed->getFilename() : null;
    }

    /**
     * A resized copy is often also saved as webp: "photo__Fit.png.webp" then belongs to "photo.png"
     * when there is no "photo.png.webp".
     *
     * @return string[] the files a copy can belong to, the most likely first
     */
    public static function possibleOriginals(string $original): array
    {
        return array_values(array_unique([$original, (string) preg_replace('#(?<=\.[a-z0-9]{3}|\.jpeg)\.webp$#i', '', $original)]));
    }

    protected function table(): string
    {
        return (string) FileDetail::config()->get('table_name');
    }

    public function categoryFor(string $extension): string
    {
        $category = File::get_app_category($extension);

        return $category ? (string) explode('/', $category)[0] : 'other';
    }

    /**
     * The row for a database file, brought up to date with the database. Does not read the file.
     */
    public function syncFile(File $file, ?FileDetail $detail = null, bool $write = true): FileDetail
    {
        $file = $this->repairedFile($file);
        $detail ??= FileDetail::get_for_file((int) $file->ID) ?? FileDetail::create();
        $path = trim((string) $file->getFilename(), '/');
        $extension = strtolower((string) $file->getExtension());
        $detail->FileID = (int) $file->ID;
        $detail->InDatabase = true;
        $detail->Name = (string) $file->Name;
        $detail->Title = (string) $file->Title;
        $detail->Path = $path;
        $detail->Folder = $path !== '' && dirname($path) !== '.' ? dirname($path) : static::TOP_LEVEL_FOLDER;
        $detail->Extension = $extension;
        $detail->Category = $this->categoryFor($extension);
        $detail->OnDisk = $path !== '' && $this->isOnDisk($file);
        $detail->Status = $this->statusOf($file);
        $detail->SourceID = (int) $file->SourceID;
        // projects can copy their own file data into the row here
        $this->extend('updateFileDetail', $detail, $file);
        if ($write) {
            $detail->write();
        }

        return $detail;
    }

    /**
     * How many file hashes were fixed by this object (since it was made).
     */
    public function getHashesFixed(): int
    {
        return $this->hashesFixed;
    }

    /**
     * If the file is in the database but not found on disk, fix its hash when the file is there under
     * another hash. Returns the file loaded again (with the new hash) when it was fixed, otherwise
     * the file you gave. Files that are found are not touched, so this costs nothing for healthy files.
     */
    public function repairedFile(File $file): File
    {
        if (
            ! $this->config()->get('fix_hashes_of_missing_files')
            || (int) $file->ID <= 0
            || trim((string) $file->getFilename(), '/') === ''
            || $this->isOnDisk($file)
        ) {
            return $file;
        }

        $result = FileHasher::singleton()->fix($file);
        if ($result['status'] !== FileHasher::STATUS_FIXED) {
            return $file;
        }

        ++$this->hashesFixed;

        return File::get()->byID((int) $file->ID) ?? $file;
    }

    /**
     * Like $file->exists(), but a file that can not be read (e.g. permissions) counts as there,
     * so it is not listed as missing.
     */
    public function isOnDisk(File $file): bool
    {
        return $this->fileState($file) !== false;
    }

    /**
     * There, and nothing stopped us reading it.
     */
    public function isReadable(File $file): bool
    {
        return $this->fileState($file) === true;
    }

    /**
     * exists() reads the file to check its hash, and throws when it can not. One such file must
     * not stop the whole update or the list.
     *
     * @return bool|null null when the file is there but can not be read
     */
    protected function fileState(File $file): ?bool
    {
        try {
            return (bool) $file->exists();
        } catch (FilesystemException $exception) {
            Injector::inst()->get(LoggerInterface::class)->warning('File #' . (int) $file->ID . ' can not be read: ' . $exception->getMessage());

            return null;
        }
    }

    public function statusOf(File $file): string
    {
        if (! $file->isPublished()) {
            return 'draft';
        }

        return $file->isModifiedOnDraft() ? 'modified' : 'published';
    }

    /**
     * Files in the database that have no row yet.
     *
     * @return DataList<File>
     */
    public function filesWithoutRow(): DataList
    {
        return $this->databaseFiles()->where('"' . $this->table() . '"."ID" IS NULL')
            ->leftJoin($this->table(), '"' . $this->table() . '"."FileID" = "File"."ID"');
    }

    /**
     * @return DataList<File>
     */
    public function databaseFiles(): DataList
    {
        return File::get()->exclude('ClassName', array_values(ClassInfo::subclassesFor(Folder::class)));
    }

    /**
     * Add or refresh the rows of the next files after the given file ID, in file ID order.
     * Call again with the returned ID until it returns 0.
     *
     * @return int ID of the last file done (0 when there were none left)
     */
    public function syncDatabaseChunk(int $afterFileID, int $size): int
    {
        $ids = $this->databaseFiles()->filter('ID:GreaterThan', $afterFileID)->sort('ID')->limit($size)->column('ID');

        return $ids === [] ? 0 : $this->syncFiles($ids);
    }

    /**
     * Give rows to files that have none (a browser can do this a few hundred at a time).
     *
     * @return int how many files still have no row after this round
     */
    public function syncMissingChunk(int $size): int
    {
        $ids = $this->filesWithoutRow()->limit($size)->column('ID');
        $ids === [] || $this->syncFiles($ids);

        return $this->filesWithoutRow()->count();
    }

    /**
     * @param int[] $ids
     * @return int the highest ID
     */
    protected function syncFiles(array $ids): int
    {
        $rows = [];
        foreach (FileDetail::get()->filter('FileID', $ids) as $row) {
            $rows[(int) $row->FileID] = $row;
        }

        foreach (File::get()->filter('ID', $ids) as $file) {
            $this->syncFile($file, $rows[(int) $file->ID] ?? null);
        }

        return (int) max($ids);
    }

    /**
     * Paths in the version history (empty when ignore_files_in_version_history is off).
     *
     * @param bool $ofExistingFiles only the history of files that still have a record
     * @return array<string, true>
     */
    public function pathsInHistory(bool $ofExistingFiles = false): array
    {
        if (! $this->config()->get('ignore_files_in_version_history')) {
            return [];
        }

        $sql = 'SELECT DISTINCT "v"."FileFilename" FROM "File_Versions" AS "v" WHERE "v"."FileFilename" <> \'\'';
        if ($ofExistingFiles) {
            $sql .= ' AND (EXISTS (SELECT 1 FROM "File" WHERE "File"."ID" = "v"."RecordID")'
                . ' OR EXISTS (SELECT 1 FROM "File_Live" WHERE "File_Live"."ID" = "v"."RecordID"))';
        }

        $paths = [];
        foreach (DB::query($sql) as $row) {
            $paths[static::normalisePath((string) $row['FileFilename'])] = true;
        }

        return $paths;
    }

    /**
     * Rows for files that have no draft record: files that are on disk but not in the database,
     * files that only have a live record, and resized copies that are left behind. Also removes rows
     * for things that are gone or have since been added to the database.
     *
     * @return array{found: int, liveOnly: int, copies: int, added: int, removed: int, skippedOldVersions: int}
     */
    public function syncDisk(): array
    {
        $draft = [];
        $draftIDs = [];
        foreach ($this->records('File') as $record) {
            $draftIDs[(int) $record['ID']] = true;
            foreach ($this->pathsOfRecord($record) as $path) {
                $draft[$path] = true;
            }
        }

        $live = [];
        $liveOnly = [];
        foreach ($this->records('File_Live') as $record) {
            $paths = $this->pathsOfRecord($record);
            foreach ($paths as $path) {
                $live[$path] = $paths[0];
            }

            // a file that is in draft under another path is listed by its draft record
            if (! isset($draftIDs[(int) $record['ID']]) && ! isset($draft[$paths[0]])) {
                $liveOnly[$paths[0]] = ['record' => $record, 'diskPath' => null];
            }
        }

        // the file of a deleted record is listed, so it can be seen and restored
        $oldVersions = $this->pathsInHistory(true);

        $files = iterator_to_array($this->walkDisk());
        $strays = [];
        $copies = [];
        $skipped = 0;
        foreach ($files as $path => $diskPath) {
            $path = (string) $path;
            if (isset($draft[$path])) {
                continue;
            }

            if (isset($live[$path])) {
                if (isset($liveOnly[$live[$path]])) {
                    $liveOnly[$live[$path]]['diskPath'] = $diskPath;
                }
            } elseif (($original = static::originalOfCopy($path)) !== null) {
                $state = $this->copyState($original, $draft + $live, $files);
                if ($state !== null) {
                    $copies[$path] = ['record' => null, 'diskPath' => $diskPath, 'copyState' => $state];
                }
            } elseif (isset($oldVersions[$path])) {
                ++$skipped;
            } else {
                $strays[$path] = ['record' => null, 'diskPath' => $diskPath];
            }
        }

        $existing = [];
        foreach (FileDetail::get()->filter('FileID', 0) as $row) {
            $existing[(string) $row->Path] = $row;
        }

        $wanted = $liveOnly + $strays + $copies;
        $added = 0;
        foreach ($wanted as $path => $item) {
            $row = $existing[$path] ?? FileDetail::create();
            $isNew = ! $row->isInDB();
            $this->writeRowWithoutDraftRecord($row, (string) $path, $item['diskPath'], $item['record'], $item['copyState'] ?? '');
            $isNew && ++$added;
        }

        $removed = 0;
        foreach ($existing as $path => $row) {
            if (! isset($wanted[$path])) {
                $row->delete();
                ++$removed;
            }
        }

        return ['found' => count($strays), 'liveOnly' => count($liveOnly), 'copies' => count($copies), 'added' => $added, 'removed' => $removed, 'skippedOldVersions' => $skipped];
    }

    /**
     * Resized copies on disk (public and protected) of a file that is not a resized copy itself.
     *
     * @return string[] paths on disk from the assets folder
     */
    public function copiesOf(string $path): array
    {
        $folder = dirname($path) === '.' ? '' : dirname($path) . '/';
        $escape = static fn (string $text): string => addcslashes($text, '*?[]\\');
        $name = $escape(explode('.', basename($path))[0]) . '__*';
        $found = [];
        foreach (['', '.protected/', '.protected/*/'] as $index => $prefix) {
            // the last pattern is for the hash folder, which sits below the folder of the file
            $pattern = $index === 2 ? '.protected/' . $escape($folder) . '*/' . $name : $prefix . $escape($folder) . $name;
            foreach (glob(ASSETS_PATH . '/' . $pattern) ?: [] as $absolute) {
                $diskPath = substr($absolute, strlen(ASSETS_PATH) + 1);
                $original = static::originalOfCopy(static::pathFromDiskPath($diskPath));
                if (
                    is_file($absolute)
                    && $original !== null
                    && ($original === $path || (in_array($path, static::possibleOriginals($original), true) && ! $this->isRecorded($original)))
                ) {
                    $found[$diskPath] = $diskPath;
                }
            }
        }

        return array_values($found);
    }

    /**
     * The live record of a file that only has a live record.
     */
    public function liveRecordFor(string $path): ?array
    {
        foreach ($this->records('File_Live') as $record) {
            if (in_array($path, $this->pathsOfRecord($record), true)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Where the file of a record is on disk (absolute path), or null when it is not there.
     */
    public function absolutePathOf(string $filename, string $hash): ?string
    {
        $paths = $this->pathsOfRecord(['FileFilename' => $filename, 'FileHash' => $hash]);
        foreach (['', '.protected/'] as $prefix) {
            foreach ($paths as $path) {
                if (is_file(ASSETS_PATH . '/' . $prefix . $path)) {
                    return ASSETS_PATH . '/' . $prefix . $path;
                }
            }
        }

        return null;
    }

    /**
     * Is there a draft or live record for this path?
     */
    public function isRecorded(string $path): bool
    {
        $path = static::normalisePath($path);
        foreach (['File', 'File_Live'] as $table) {
            foreach ($this->records($table) as $record) {
                if (in_array($path, $this->pathsOfRecord($record), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every path (with and without the hash folder) that a draft or live record points at.
     *
     * @return array<string, true>
     */
    public function recordedPaths(): array
    {
        $paths = [];
        foreach (['File', 'File_Live'] as $table) {
            foreach ($this->records($table) as $record) {
                $paths += array_fill_keys($this->pathsOfRecord($record), true);
            }
        }

        return $paths;
    }

    /**
     * Content hashes of records whose own file is not on disk.
     *
     * @return array<string, true>
     */
    public function missingRecordHashes(): array
    {
        $hashes = [];
        foreach (['File', 'File_Live'] as $table) {
            foreach ($this->records($table) as $record) {
                $hash = (string) $record['FileHash'];
                if ($hash !== '' && $this->absolutePathOf((string) $record['FileFilename'], $hash) === null) {
                    $hashes[$hash] = true;
                }
            }
        }

        return $hashes;
    }

    /**
     * What to say about a resized copy without a record, or null when its original is fine.
     *
     * @param array<string, mixed> $recorded paths with a draft or live record
     * @param array<string, string> $files files on disk, path => path on disk
     */
    protected function copyState(string $original, array $recorded, array $files): ?string
    {
        $state = static::COPY_LEFTOVER;
        foreach (static::possibleOriginals($original) as $path) {
            if (! isset($recorded[$path])) {
                continue;
            }

            if (isset($files[$path])) {
                return null;
            }

            $state = static::COPY_ONLY_VERSION;
        }

        return $state;
    }

    /**
     * The row for a file without a draft record.
     *
     * @param ?string $diskPath null when the file is not on disk
     * @param ?array $record the live record, when there is one
     */
    protected function writeRowWithoutDraftRecord(FileDetail $row, string $path, ?string $diskPath, ?array $record, string $copyState = ''): void
    {
        $absolute = $diskPath === null ? null : ASSETS_PATH . '/' . $diskPath;
        $size = $absolute === null ? 0 : min((int) @filesize($absolute), 2_147_483_647);
        $folder = dirname($path) !== '.' ? dirname($path) : static::TOP_LEVEL_FOLDER;
        // identical copies are found by content hash; very large files are not read
        $hashable = $copyState === '' && $absolute !== null && $size <= (int) Config::inst()->get(FileScanner::class, 'max_bytes_to_hash');
        if (
            $row->isInDB()
            && (int) $row->SizeBytes === $size
            && (string) $row->DiskPath === (string) $diskPath
            && $row->Folder === $folder
            && (bool) $row->InDatabase === ($record !== null)
            && (string) $row->CopyState === $copyState
            && (! $hashable || $row->ContentHash)
        ) {
            return;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $row->FileID = 0;
        $row->CopyState = $copyState;
        $row->InDatabase = $record !== null;
        $row->OnDisk = $absolute !== null;
        $row->Name = basename($path);
        $row->Title = (string) ($record['Title'] ?? '');
        $row->Path = $path;
        $row->DiskPath = $diskPath;
        $row->Folder = $folder;
        $row->Extension = $extension;
        $row->Category = $this->categoryFor($extension);
        $row->SizeBytes = $size;
        $row->ContentHash = $hashable ? (string) @sha1_file($absolute) : null;
        $row->Status = $record !== null ? static::STATUS_LIVE_ONLY : '';
        $dimensions = $row->Category === 'image' && $size > 0 && $size < 100_000_000 ? @getimagesize($absolute) : false;
        $row->Width = is_array($dimensions) ? (int) $dimensions[0] : 0;
        $row->Height = is_array($dimensions) ? (int) $dimensions[1] : 0;
        $row->write();
    }

    /**
     * @param string $table File or File_Live
     * @return iterable<array> records of files (folders have no filename)
     */
    protected function records(string $table): iterable
    {
        return DB::query('SELECT "ID", "Title", "FileFilename", "FileHash", "Created", "LastEdited" FROM "' . $table . '" WHERE "FileFilename" IS NOT NULL AND "FileFilename" <> \'\'');
    }

    /**
     * @return string[] the natural path first, then the path with the hash folder
     */
    protected function pathsOfRecord(array $record): array
    {
        $path = static::normalisePath((string) $record['FileFilename']);
        $paths = [$path];
        $hash = substr((string) $record['FileHash'], 0, 10);
        if ($hash !== '') {
            $folder = dirname($path) === '.' ? '' : dirname($path) . '/';
            $paths[] = $folder . $hash . '/' . basename($path);
        }

        return $paths;
    }

    /**
     * Rows for database files that have been deleted since.
     */
    public function removeRowsForDeletedFiles(): int
    {
        $table = $this->table();
        DB::query('DELETE d FROM "' . $table . '" d LEFT JOIN "File" f ON f."ID" = d."FileID" WHERE d."FileID" > 0 AND f."ID" IS NULL');

        return (int) DB::affected_rows();
    }

    /**
     * Same-name and identical-file counts: plain SQL, cheap, safe to do often.
     */
    public function updateNameAndDuplicateCounts(): void
    {
        $table = $this->table();
        DB::query('UPDATE "' . $table . '" SET "SameNameCount" = 0, "HasSameName" = 0, "DuplicateCount" = 0, "HasDuplicate" = 0');
        DB::query(
            'UPDATE "' . $table . '" d JOIN (SELECT "Name", COUNT(*) AS c FROM "' . $table . '" WHERE "Name" <> \'\' AND "FileID" > 0 GROUP BY "Name" HAVING c > 1) n ON n."Name" = d."Name" '
            . 'SET d."SameNameCount" = n.c - 1, d."HasSameName" = 1 WHERE d."FileID" > 0'
        );
        DB::query(
            'UPDATE "' . $table . '" d JOIN (SELECT "ContentHash", COUNT(*) AS c FROM "' . $table . '" WHERE "ContentHash" IS NOT NULL AND "ContentHash" <> \'\' AND "FileID" > 0 GROUP BY "ContentHash" HAVING c > 1) n ON n."ContentHash" = d."ContentHash" '
            . 'SET d."DuplicateCount" = n.c - 1, d."HasDuplicate" = 1 WHERE d."FileID" > 0'
        );
        // files without a draft record: how many files in the database have the same content
        DB::query(
            'UPDATE "' . $table . '" d JOIN (SELECT "FileHash", COUNT(*) AS c FROM "File" WHERE "FileHash" IS NOT NULL AND "FileHash" <> \'\' AND "FileFilename" IS NOT NULL GROUP BY "FileHash") n ON n."FileHash" = d."ContentHash" '
            . 'SET d."DuplicateCount" = n.c, d."HasDuplicate" = 1 WHERE d."FileID" = 0'
        );
    }

    /**
     * Look-alike counts: compares every image hash with every other (10,000 images take under
     * a minute). Meant for the nightly task.
     */
    public function updateLookalikeCounts(): int
    {
        $table = $this->table();
        $limit = (int) $this->config()->get('similar_distance');
        $ids = [];
        $hi = [];
        $lo = [];
        foreach (DB::query('SELECT "ID", "ImageHash" FROM "' . $table . '" WHERE "ImageHash" IS NOT NULL AND CHAR_LENGTH("ImageHash") = 16') as $row) {
            $ids[] = (int) $row['ID'];
            $hi[] = (int) hexdec(substr((string) $row['ImageHash'], 0, 8));
            $lo[] = (int) hexdec(substr((string) $row['ImageHash'], 8, 8));
        }

        DB::query('UPDATE "' . $table . '" SET "LooksSameCount" = 0, "HasLookalike" = 0');
        $pc = $this->popcountTable();
        $total = count($ids);
        $counts = array_fill(0, $total, 0);
        for ($i = 0; $i < $total; ++$i) {
            $a = $hi[$i];
            $b = $lo[$i];
            for ($j = $i + 1; $j < $total; ++$j) {
                $x = $a ^ $hi[$j];
                $distance = $pc[$x & 0xFFFF] + $pc[($x >> 16) & 0xFFFF];
                if ($distance > $limit) {
                    continue;
                }

                $y = $b ^ $lo[$j];
                if ($distance + $pc[$y & 0xFFFF] + $pc[($y >> 16) & 0xFFFF] <= $limit) {
                    ++$counts[$i];
                    ++$counts[$j];
                }
            }
        }

        $byCount = [];
        foreach ($counts as $index => $count) {
            if ($count > 0) {
                $byCount[$count][] = $ids[$index];
            }
        }

        foreach ($byCount as $count => $matching) {
            foreach (array_chunk($matching, 500) as $chunk) {
                DB::prepared_query(
                    'UPDATE "' . $table . '" SET "LooksSameCount" = ?, "HasLookalike" = 1 WHERE "ID" IN (' . DB::placeholders($chunk) . ')',
                    array_merge([$count], $chunk)
                );
            }
        }

        return count($byCount) ? array_sum(array_map('count', $byCount)) : 0;
    }

    /**
     * Everything under the assets folder that counts as a real file: path from the assets
     * folder as the database would know it => path on disk from the assets folder.
     *
     * @return iterable<string, string>
     */
    public function walkDisk(): iterable
    {
        // resized copies ("__Fit" etc.) are kept here: syncDisk() lists the ones that are left behind
        $skip = array_merge(
            array_filter(
                (array) Config::inst()->get(AllFilesInfo::class, 'not_real_file_substrings'),
                static fn ($substring): bool => ! str_starts_with((string) $substring, '__')
            ),
            (array) $this->config()->get('extra_ignored_substrings')
        );
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ASSETS_PATH, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $diskPath = ltrim(substr($item->getPathname(), strlen(ASSETS_PATH)), '/');
            // files that have been moved out of the way are not listed again
            if (Quarantine::isQuarantinePath($diskPath)) {
                continue;
            }

            $path = static::pathFromDiskPath($diskPath);

            if ($this->isRealFile($path, $skip)) {
                yield $path => $diskPath;
            }
        }
    }

    /**
     * @param string[] $skip
     */
    public function isRealFile(string $path, array $skip): bool
    {
        foreach ($skip as $substring) {
            if (str_contains('/' . $path, (string) $substring)) {
                return false;
            }
        }

        $name = basename($path);

        return ! (str_starts_with($name, 'error') && str_ends_with($name, '.html'));
    }

    /**
     * Number of bits set, for every 16 bit number.
     *
     * @return int[]
     */
    protected function popcountTable(): array
    {
        if (self::$popcount === null) {
            self::$popcount = [0];
            for ($i = 1; $i < 65536; ++$i) {
                self::$popcount[$i] = self::$popcount[$i >> 1] + ($i & 1);
            }
        }

        return self::$popcount;
    }
}
