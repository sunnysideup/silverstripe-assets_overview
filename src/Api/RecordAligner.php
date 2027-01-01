<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use League\Flysystem\FilesystemException;
use SilverStripe\Assets\File;
use SilverStripe\Assets\FileNameFilter;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLDelete;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Makes file records agree with the files on disk, without changing any address:
 *
 *  - a record listed in another folder (or with another name) than where its file is: the record is
 *    changed, not the file. Otherwise the next save moves the file and its old address stops working.
 *  - a file that is missing, while an identical copy is on disk, gets that copy
 *  - a published file that anyone may view, but that is still kept protected, is made public
 *  - empty records (no file at all) that nothing uses are archived
 *  - a file on disk without a record gets one, so it can be seen and managed: published when anyone
 *    can open it already, otherwise a draft. Older versions of a file that has a record are left alone.
 */
class RecordAligner
{
    use Injectable;

    // a file the current user may not read (e.g. the release runs as another user than the web server)
    private const UNREADABLE = 'Left as it is: the file can not be read (check its permissions)';

    /**
     * @return array{
     *     move: array<int, array{table: string, id: int, path: string}>,
     *     copy: array<int, array{id: int, from: string, path: string, hash: string}>,
     *     publish: array<int, array{path: string, hash: string}>,
     *     remove: int[],
     *     add: array<int, array{path: string, disk: string, restore: ?array{id: int, path: string, version: int}}>,
     *     skipped: array<string, string[]>
     * }
     */
    public function plan(string $only = ''): array
    {
        $plan = ['move' => [], 'copy' => [], 'publish' => [], 'remove' => [], 'add' => [], 'skipped' => []];
        $rows = $this->rows();
        if ($only === 'add') {
            $this->planAdditions($rows, $plan);

            return $plan;
        }

        if ($only === 'missing') {
            $this->planListedMissing($rows, $plan);

            return $plan;
        }

        $missing = $this->planCopies($rows, $plan);
        $this->planMoves($rows, $missing, $plan);
        $this->planPublishing($rows, $plan);
        $this->planRemovals($rows, $plan);
        $this->planAdditions($rows, $plan);

        return $plan;
    }

    /**
     * Only for the files listed as "Missing from disk": copy back, put in the right folder, or
     * archive an empty record.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @param array<string, mixed> $plan
     */
    protected function planListedMissing(array $rows, array &$plan): void
    {
        $ids = FileDetail::get()->where(FileDetail::issues()['missing']['where'])->column('FileID');
        $listed = array_flip(array_filter(array_map('intval', $ids)));
        $own = ['File' => array_intersect_key($rows['File'], $listed), 'File_Live' => array_intersect_key($rows['File_Live'], $listed)];
        $missing = $this->planCopies($own, $plan);

        // all records are needed to see which names are taken
        $moves = ['move' => [], 'skipped' => []];
        $this->planMoves($rows, $missing, $moves);
        $plan['move'] = array_filter($moves['move'], static fn (array $move): bool => isset($listed[$move['id']]));
        foreach ($moves['skipped'] as $reason => $lines) {
            $lines = array_intersect_key($lines, $listed);
            if ($lines !== []) {
                $plan['skipped'][$reason] = $lines;
            }
        }

        $this->planRemovals($own, $plan);
    }

    /**
     * A quick look, to know if "Align files" is worth offering: records listed in the wrong place,
     * published files that visitors can not open, and empty records. plan() takes much longer.
     * Missing files and files without a record are not looked for: File Review lists those itself.
     */
    public function hasRecordsToAlign(): bool
    {
        $rows = $this->rows();
        $plan = ['move' => [], 'skipped' => []];
        $this->planMoves($rows, [], $plan);
        if ($plan['move'] !== [] || $this->emptyRecords($rows) !== []) {
            return true;
        }

        // no file is read here, so one that can not be read can not break the page
        $restricted = array_flip(ViewAccess::singleton()->restrictedIDs());
        foreach ($rows['File_Live'] as $id => $row) {
            $path = (string) $row['FileFilename'];
            if (! isset($restricted[$id]) && ! str_contains(basename($path), '__') && $this->isOnlyProtected($path, (string) $row['FileHash'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $plan from plan()
     */
    public function apply(array $plan): void
    {
        $store = $this->store();
        foreach ($plan['copy'] as $copy) {
            $store->setFromLocalFile(ASSETS_PATH . '/' . $copy['from'], $copy['path'], $copy['hash'], null, ['conflict' => AssetStore::CONFLICT_USE_EXISTING]);
        }

        $this->applyMoves($plan['move']);

        foreach ($plan['publish'] as $file) {
            $store->publish($file['path'], $file['hash']);
        }

        foreach ($plan['remove'] as $id) {
            $this->draftFile($id)?->doArchive();
        }

        foreach ($plan['add'] as $item) {
            $this->addRecord($item);
        }

        foreach (array_unique([...array_column($plan['copy'], 'id'), ...array_keys($plan['publish']), ...array_column($plan['move'], 'id')]) as $id) {
            $file = $this->draftFile((int) $id);
            if ($file) {
                FileIndexer::singleton()->syncFile($file);
            }
        }
    }

    /**
     * Files that are on record but not on disk, and where an identical file can be found.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @param array<string, mixed> $plan
     * @return array<string, true> "path|hash" of files that stay missing
     */
    protected function planCopies(array $rows, array &$plan): array
    {
        $missing = [];
        foreach ($rows as $list) {
            foreach ($list as $id => $row) {
                $path = (string) $row['FileFilename'];
                if ($path === '') {
                    continue;
                }

                $onDisk = $this->isOnDisk($path, (string) $row['FileHash']);
                if ($onDisk === null) {
                    $plan['skipped'][self::UNREADABLE][$id] = '#' . $id . ': ' . $path;
                } elseif (! $onDisk) {
                    $missing[$path . '|' . $row['FileHash']] = ['id' => $id, 'path' => $path, 'hash' => (string) $row['FileHash']];
                }
            }
        }

        if ($missing === []) {
            return [];
        }

        $onDisk = [];
        foreach (FileIndexer::singleton()->walkDisk() as $path => $diskPath) {
            $onDisk[basename((string) $path)][] = $diskPath;
        }

        foreach ($missing as $key => $file) {
            // the store can not write a name with "__"
            foreach (str_contains(basename($file['path']), '__') ? [] : $onDisk[basename($file['path'])] ?? [] as $diskPath) {
                if (is_readable(ASSETS_PATH . '/' . $diskPath) && sha1_file(ASSETS_PATH . '/' . $diskPath) === $file['hash']) {
                    $plan['copy'][] = $file + ['from' => $diskPath];
                    unset($missing[$key]);

                    continue 2;
                }
            }

            $plan['skipped']['File is not on disk and there is no copy of it'][] = '#' . $file['id'] . ': ' . $file['path'];
        }

        return array_fill_keys(array_keys($missing), true);
    }

    /**
     * Records that are listed somewhere else than where their file is.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @param array<string, true> $missing
     * @param array<string, mixed> $plan
     */
    protected function planMoves(array $rows, array $missing, array &$plan): void
    {
        [$folders, $folderIDs] = $this->folderPaths($rows['File']);
        $taken = [];
        foreach ($rows as $list) {
            foreach ($list as $id => $row) {
                $taken[(int) $row['ParentID']][mb_strtolower((string) $row['Name'])][$id] = true;
            }
        }

        $restricted = array_flip(ViewAccess::singleton()->restrictedIDs());
        $filter = FileNameFilter::create();
        $keepsNames = $filter instanceof KeepExistingNamesFilter;
        $claimed = [];
        // published first: a draft of the same file follows it below
        foreach (['File_Live', 'File'] as $table) {
            foreach ($rows[$table] as $id => $row) {
                $path = (string) $row['FileFilename'];
                if ($path === '' || $this->isFolder($row) || ($folders[(int) $row['ParentID']] ?? '') . $row['Name'] === $path) {
                    continue;
                }

                $folder = dirname($path) === '.' ? '' : dirname($path) . '/';
                $target = $folder === '' ? 0 : ($folderIDs[$folder] ?? null);
                $others = $target === null ? [] : array_diff_key($taken[$target][mb_strtolower(basename($path))] ?? [], [$id => true]);
                $problem = match (true) {
                    isset($missing[$path . '|' . $row['FileHash']]) => 'Record left as it is: its file is not on disk',
                    isset($restricted[$id]) || ($target && isset($restricted[$target])) => 'Record left as it is: limited to certain people',
                    $others !== [] || ($claimed[$table][$path] ?? $id) !== $id => 'Record left as it is: another record has that name in that folder',
                    default => '',
                };
                if ($problem !== '') {
                    $plan['skipped'][$problem][$id] = '#' . $id . ': ' . $path;

                    continue;
                }

                // the folder is put right, but Silverstripe cleans the name up on the next save
                if (! $keepsNames && $filter->filter(basename($path)) !== basename($path)) {
                    $plan['skipped']['Renamed, and so at another address, if ever saved (unusual characters in the name)'][$id] = '#' . $id . ': ' . $path;
                }

                $claimed[$table][$path] = $id;
                $plan['move'][$table . $id] = ['table' => $table, 'id' => $id, 'path' => $path];

                // a move that was never published: publishing it later would still break the address
                $draft = $rows['File'][$id] ?? null;
                if ($table === 'File_Live' && $draft && $draft['FileFilename'] !== $path && $draft['FileHash'] === $row['FileHash']) {
                    $plan['move']['File' . $id] = ['table' => 'File', 'id' => $id, 'path' => $path];
                    $claimed['File'][$path] = $id;
                    unset($rows['File'][$id]);
                }
            }
        }
    }

    /**
     * @param array<int, array{table: string, id: int, path: string}> $moves
     */
    protected function applyMoves(array $moves): void
    {
        $folderIDs = [];
        foreach ($moves as $move) {
            $folder = dirname($move['path']) === '.' ? '' : dirname($move['path']);
            $folderIDs[$folder] ??= RecordRestorer::singleton()->folderID($folder);
            SQLUpdate::create('"' . $move['table'] . '"')
                ->setAssignments([
                    '"ParentID"' => $folderIDs[$folder],
                    '"Name"' => basename($move['path']),
                    '"FileFilename"' => $move['path'],
                    '"LastEdited"' => DBDatetime::now()->Rfc2822(),
                ])
                ->addWhere(['"ID" = ?' => $move['id']])
                ->execute();
        }
    }

    /**
     * Published files anyone may view, but that visitors can not open.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @param array<string, mixed> $plan
     */
    protected function planPublishing(array $rows, array &$plan): void
    {
        $restricted = array_flip(ViewAccess::singleton()->restrictedIDs());
        // a file that is copied back arrives protected
        $copied = array_flip(array_map(static fn (array $copy): string => $copy['path'] . '|' . $copy['hash'], $plan['copy']));
        foreach ($rows['File_Live'] as $id => $row) {
            $path = (string) $row['FileFilename'];
            if ($path === '' || isset($restricted[$id]) || str_contains(basename($path), '__')) {
                continue;
            }

            try {
                if (! isset($copied[$path . '|' . $row['FileHash']]) && $this->store()->getVisibility($path, (string) $row['FileHash']) !== AssetStore::VISIBILITY_PROTECTED) {
                    continue;
                }
            } catch (FilesystemException) {
                $plan['skipped'][self::UNREADABLE][$id] = '#' . $id . ': ' . $path;

                continue;
            }

            if (is_file(ASSETS_PATH . '/' . $path)) {
                $plan['skipped']['Not made public: another file is at that address'][] = '#' . $id . ': ' . $path;

                continue;
            }

            $plan['publish'][$id] = ['path' => $path, 'hash' => (string) $row['FileHash']];
        }
    }

    /**
     * Records without any file, that no page or block uses.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @param array<string, mixed> $plan
     */
    protected function planRemovals(array $rows, array &$plan): void
    {
        $empty = $this->emptyRecords($rows);
        if ($empty === []) {
            return;
        }

        [, $inText] = RecordRestorer::singleton()->referencedInText();
        $used = array_flip(array_merge(UsageFinder::singleton()->attachedIDs($empty), array_keys($inText)));
        foreach ($empty as $id) {
            if (isset($used[$id])) {
                $plan['skipped']['Empty record kept: it is still used'][] = '#' . $id;
            } else {
                $plan['remove'][] = $id;
            }
        }
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @return int[] records without any file, draft or published
     */
    protected function emptyRecords(array $rows): array
    {
        $empty = [];
        foreach ($rows['File'] as $id => $row) {
            if (! $this->isFolder($row) && (string) $row['FileFilename'] === '' && (string) ($rows['File_Live'][$id]['FileFilename'] ?? '') === '') {
                $empty[] = $id;
            }
        }

        return $empty;
    }

    /**
     * Files on disk that no record points to.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     * @param array<string, mixed> $plan
     */
    protected function planAdditions(array $rows, array &$plan): void
    {
        FileIndexer::singleton()->syncDisk();
        [, $folderIDs] = $this->folderPaths($rows['File']);
        $restricted = array_flip(ViewAccess::singleton()->restrictedIDs());
        $allowed = array_flip(array_map('strtolower', File::getAllowedExtensions()));
        $taken = [];
        foreach ($rows as $list) {
            foreach ($list as $row) {
                $taken[(int) $row['ParentID']][mb_strtolower((string) $row['Name'])] = true;
            }
        }

        $restorer = RecordRestorer::singleton();
        foreach (FileDetail::get()->filter(['FileID' => 0, 'InDatabase' => false])->sort('Path') as $detail) {
            // left-behind resized copies are not files of their own
            if ((string) $detail->CopyState !== '') {
                continue;
            }

            $path = (string) $detail->Path;
            $disk = (string) $detail->DiskPath;
            if (! is_file(ASSETS_PATH . '/' . $disk)) {
                continue;
            }

            // its content is needed to add a record
            if (! is_readable(ASSETS_PATH . '/' . $disk)) {
                $plan['skipped'][self::UNREADABLE][] = $path;

                continue;
            }

            $folder = dirname($path) === '.' ? '' : dirname($path) . '/';
            $folderID = $folder === '' ? 0 : ($folderIDs[$folder] ?? null);
            $protected = str_starts_with($disk, '.protected/');
            $problem = match (true) {
                ! isset($allowed[strtolower(pathinfo($path, PATHINFO_EXTENSION))]) => 'No record added: this type of file may not be uploaded',
                $folderID && isset($restricted[$folderID]) => 'No record added: its folder is limited to certain people',
                $folderID !== null && isset($taken[$folderID][mb_strtolower(basename($path))]) => 'No record added: another record has that name in that folder',
                // the store would not find a protected file in another place than this
                $protected && $disk !== '.protected/' . $folder . substr((string) sha1_file(ASSETS_PATH . '/' . $disk), 0, 10) . '/' . basename($path) => 'No record added: kept in a protected folder that does not match its content',
                default => '',
            };
            if ($problem !== '') {
                $plan['skipped'][$problem][] = $path;

                continue;
            }

            $restore = $protected ? [] : $restorer->planFor($path)['restore'];
            $plan['add'][] = [
                'path' => $path,
                'disk' => $disk,
                'restore' => $restore === [] ? null : ['id' => (int) array_key_first($restore)] + reset($restore),
            ];
        }

        // a page that still points at the old ID would suddenly show the file again: such a file gets a new ID
        $oldIDs = array_values(array_filter(array_map(static fn (array $item): int => $item['restore']['id'] ?? 0, $plan['add'])));
        $attached = array_flip(UsageFinder::singleton()->attachedIDs($oldIDs));
        foreach ($plan['add'] as $key => $item) {
            if (isset($attached[$item['restore']['id'] ?? 0])) {
                $plan['add'][$key]['restore'] = null;
            }
        }
    }

    /**
     * Only rows are written: the file stays where it is.
     *
     * @param array{path: string, disk: string, restore: ?array{id: int, path: string, version: int}} $item
     */
    protected function addRecord(array $item): void
    {
        $path = $item['path'];
        if ($item['restore']) {
            RecordRestorer::singleton()->apply([$item['restore']['id'] => $item['restore']]);

            return;
        }

        $folder = dirname($path) === '.' ? '' : dirname($path);
        $folderID = RecordRestorer::singleton()->folderID($folder);
        $values = [
            'ParentID' => $folderID,
            'Name' => basename($path),
            'FileFilename' => $path,
            'FileHash' => (string) sha1_file(ASSETS_PATH . '/' . $item['disk']),
        ];
        $class = File::get_class_for_file_extension(pathinfo($path, PATHINFO_EXTENSION));
        $file = Config::withConfig(function ($config) use ($class, $values, $item): File {
            $config->set(File::class, 'update_filesystem', false);
            $file = $class::create();
            foreach ($values as $column => $value) {
                $file->setField($column, $value);
            }

            $file->write();
            if (! str_starts_with($item['disk'], '.protected/')) {
                $file->publishSingle();
            }

            return $file;
        });

        // saving may have cleaned the name up, but it has to stay as the file has it
        foreach (['File', 'File_Live'] as $table) {
            SQLUpdate::create('"' . $table . '"')
                ->setAssignments(['"Name"' => $values['Name'], '"FileFilename"' => $path])
                ->addWhere(['"ID" = ?' => (int) $file->ID])
                ->execute();
        }

        SQLDelete::create('"' . FileDetail::config()->get('table_name') . '"')->addWhere(['"FileID" = ?' => 0, '"Path" = ?' => $path])->execute();
        $saved = $this->draftFile((int) $file->ID);
        if ($saved) {
            FileIndexer::singleton()->syncFile($saved);
        }
    }

    /**
     * @return array{File: array<int, array<string, mixed>>, File_Live: array<int, array<string, mixed>>}
     */
    protected function rows(): array
    {
        $rows = ['File' => [], 'File_Live' => []];
        foreach (array_keys($rows) as $table) {
            foreach (DB::query('SELECT "ID", "ParentID", "Name", "FileFilename", "FileHash", "ClassName" FROM "' . $table . '"') as $row) {
                $rows[$table][(int) $row['ID']] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: array<int, string>, 1: array<string, int>} folder ID => "a/b/", and the other way round
     */
    protected function folderPaths(array $rows): array
    {
        $paths = [];
        foreach ($rows as $id => $row) {
            if (! $this->isFolder($row)) {
                continue;
            }

            $path = '';
            $seen = [];
            for ($parent = $id; $parent && isset($rows[$parent]) && ! isset($seen[$parent]); $parent = (int) $rows[$parent]['ParentID']) {
                $seen[$parent] = true;
                $path = $rows[$parent]['Name'] . '/' . $path;
            }

            $paths[$id] = $path;
        }

        return [$paths, array_flip($paths)];
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function isFolder(array $row): bool
    {
        return in_array($row['ClassName'], ClassInfo::subclassesFor(Folder::class), true);
    }

    /**
     * @return bool|null null when the file is there but can not be read
     */
    protected function isOnDisk(string $path, string $hash): ?bool
    {
        // "__" marks a resized copy, so for such a name the store would look for another file
        if (! str_contains(basename($path), '__')) {
            try {
                // the store reads the file to check its content
                return $this->store()->exists($path, $hash);
            } catch (FilesystemException) {
                return null;
            }
        }

        $folder = dirname($path) === '.' ? '' : dirname($path) . '/';

        return is_file(ASSETS_PATH . '/' . $path) || is_file(ASSETS_PATH . '/.protected/' . $folder . substr($hash, 0, 10) . '/' . basename($path));
    }

    protected function isOnlyProtected(string $path, string $hash): bool
    {
        if ($path === '' || is_file(ASSETS_PATH . '/' . $path)) {
            return false;
        }

        $folder = dirname($path) === '.' ? '' : dirname($path) . '/';

        return is_file(ASSETS_PATH . '/.protected/' . $folder . substr($hash, 0, 10) . '/' . basename($path));
    }

    protected function draftFile(int $id): ?File
    {
        return Versioned::get_by_stage(File::class, Versioned::DRAFT)->setDataQueryParam('Subsite.filter', false)->byID($id);
    }

    protected function store(): AssetStore
    {
        return Injector::inst()->get(AssetStore::class);
    }
}
