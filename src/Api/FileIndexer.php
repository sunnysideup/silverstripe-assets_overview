<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DB;
use Sunnysideup\AssetsOverview\Files\AllFilesInfo;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Sunnysideup\ResizeAllImages\Api\FileHasher;

/**
 * Keeps FileDetail (one row for every file) in step with reality:
 *
 *  - database files: name, title, path, status, source, on disk or not (cheap, no file reading)
 *  - disk files that are not in the database (and not just an old version or a resized copy)
 *  - counts of same-name, identical and look-alike files
 *
 * Reading images (size, hash, colour) is FileScanner's job, and usage is UsageFinder's.
 */
class FileIndexer
{
    use Injectable;
    use Configurable;

    /**
     * What the Folder column holds for a file that is not in a folder (an empty value is stored as NULL,
     * which a filter can not pick).
     */
    public const TOP_LEVEL_FOLDER = '/';

    private static int $warn_size_bytes = 500000;

    private static int $bad_size_bytes = 2000000;

    /**
     * Images with a longer side than this (pixels) get a warning.
     */
    private static int $warn_dimension = 3000;

    /**
     * Images this many bits apart (of 64) look the same. 0 is identical.
     */
    private static int $similar_distance = 5;

    /**
     * A disk file whose path is in the version history of a file is an old version, not a stray file.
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
    ];

    protected static ?array $popcount = null;

    protected int $hashesFixed = 0;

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
        $detail->OnDisk = $path !== '' && $file->exists();
        $detail->Status = $this->statusOf($file);
        $detail->SourceID = (int) $file->SourceID;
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
            || $file->exists()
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
     * Rows for files that are on disk but not in the database; and removes rows for things
     * that are gone from disk or have since been added to the database.
     *
     * @return array{found: int, added: int, removed: int, skippedOldVersions: int}
     */
    public function syncDisk(): array
    {
        $known = [];
        foreach ($this->databaseFiles()->column('FileFilename') as $path) {
            if (is_string($path) && trim($path, '/') !== '') {
                $known[trim($path, '/')] = true;
            }
        }

        $oldVersions = [];
        if ($this->config()->get('ignore_files_in_version_history')) {
            foreach (DB::query('SELECT DISTINCT "FileFilename" FROM "File_Versions" WHERE "FileFilename" IS NOT NULL AND "FileFilename" <> \'\'') as $row) {
                $oldVersions[trim((string) $row['FileFilename'], '/')] = true;
            }
        }

        $strays = [];
        $skipped = 0;
        foreach ($this->walkDisk() as $path => $diskPath) {
            if (isset($known[$path])) {
                continue;
            }

            if (isset($oldVersions[$path])) {
                ++$skipped;

                continue;
            }

            $strays[$path] = $diskPath;
        }

        $existing = [];
        foreach (FileDetail::get()->filter('InDatabase', 0) as $row) {
            $existing[(string) $row->Path] = $row;
        }

        $added = 0;
        foreach ($strays as $path => $diskPath) {
            $row = $existing[$path] ?? FileDetail::create();
            $isNew = ! $row->isInDB();
            $absolute = ASSETS_PATH . '/' . $diskPath;
            $size = (int) @filesize($absolute);
            $folder = dirname($path) !== '.' ? dirname($path) : static::TOP_LEVEL_FOLDER;
            if (! $isNew && (int) $row->SizeBytes === $size && $row->DiskPath === $diskPath && $row->Folder === $folder) {
                continue;
            }

            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $row->FileID = 0;
            $row->InDatabase = false;
            $row->OnDisk = true;
            $row->Name = basename($path);
            $row->Path = $path;
            $row->DiskPath = $diskPath;
            $row->Folder = $folder;
            $row->Extension = $extension;
            $row->Category = $this->categoryFor($extension);
            $row->SizeBytes = min($size, 2_147_483_647);
            $row->Status = '';
            $dimensions = $row->Category === 'image' && $size > 0 && $size < 100_000_000 ? @getimagesize($absolute) : false;
            $row->Width = is_array($dimensions) ? (int) $dimensions[0] : 0;
            $row->Height = is_array($dimensions) ? (int) $dimensions[1] : 0;
            $row->write();
            $isNew && ++$added;
        }

        $removed = 0;
        foreach ($existing as $path => $row) {
            if (! isset($strays[$path])) {
                $row->delete();
                ++$removed;
            }
        }

        return ['found' => count($strays), 'added' => $added, 'removed' => $removed, 'skippedOldVersions' => $skipped];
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
            'UPDATE "' . $table . '" d JOIN (SELECT "Name", COUNT(*) AS c FROM "' . $table . '" WHERE "Name" <> \'\' AND "InDatabase" = 1 GROUP BY "Name" HAVING c > 1) n ON n."Name" = d."Name" '
            . 'SET d."SameNameCount" = n.c - 1, d."HasSameName" = 1 WHERE d."InDatabase" = 1'
        );
        DB::query(
            'UPDATE "' . $table . '" d JOIN (SELECT "ContentHash", COUNT(*) AS c FROM "' . $table . '" WHERE "ContentHash" IS NOT NULL AND "ContentHash" <> \'\' AND "InDatabase" = 1 GROUP BY "ContentHash" HAVING c > 1) n ON n."ContentHash" = d."ContentHash" '
            . 'SET d."DuplicateCount" = n.c - 1, d."HasDuplicate" = 1 WHERE d."InDatabase" = 1'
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
        $skip = array_merge(
            (array) Config::inst()->get(AllFilesInfo::class, 'not_real_file_substrings'),
            (array) $this->config()->get('extra_ignored_substrings')
        );
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ASSETS_PATH, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $diskPath = ltrim(substr($item->getPathname(), strlen(ASSETS_PATH)), '/');
            $path = $diskPath;
            if (str_starts_with($diskPath, '.protected/')) {
                // protected files live in .protected/<folder>/<10 character hash>/<name>
                $path = (string) preg_replace('#/[0-9a-f]{10}/([^/]+)$#', '/$1', substr($diskPath, strlen('.protected/')));
            }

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
