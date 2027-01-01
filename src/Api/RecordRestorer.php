<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLDelete;
use SilverStripe\ORM\Queries\SQLInsert;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Security\InheritedPermissions;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Brings back deleted file records for files that page text still uses and that are still on disk.
 *
 * The record gets its old ID back, from the version history, so [image id=..] and [file_link]
 * codes work again. Only rows are written: no file on disk is moved, renamed or changed. Only
 * files that the public can open already are restored, published.
 */
class RecordRestorer
{
    use Injectable;

    /**
     * @return array{restore: array<int, array{path: string, version: int}>, skipped: array<string, string[]>}
     */
    public function plan(): array
    {
        [$paths, $ids] = $this->referencedInText();
        $recorded = $this->recordedPaths();
        $plan = ['restore' => [], 'skipped' => []];

        // IDs used in codes first: with that same ID back, the text works again as it is
        foreach (array_keys($ids) as $id) {
            $this->consider($id, $recorded, $plan);
        }

        foreach (array_keys($paths) as $path) {
            $path = (string) $path;
            $original = (string) FileIndexer::originalOfCopy($path);
            $names = $original === '' ? [$path] : [$path, ...FileIndexer::possibleOriginals($original)];
            if (array_filter($names, static fn (string $name): bool => isset($recorded[$name]))) {
                continue;
            }

            foreach ($names as $name) {
                $id = $this->lastIDFor($name);
                if ($id > 0) {
                    $this->consider($id, $recorded, $plan);

                    break;
                }
            }
        }

        return $plan;
    }

    /**
     * The same for one file on disk, whether or not text uses it.
     *
     * @return array{restore: array<int, array{path: string, version: int}>, skipped: array<string, string[]>}
     */
    public function planFor(string $path): array
    {
        $plan = ['restore' => [], 'skipped' => []];
        $id = $this->lastIDFor($path);
        if ($id > 0) {
            $recorded = $this->recordedPaths();
            $this->consider($id, $recorded, $plan);
        }

        // the record may have had another name since
        $plan['restore'] = array_filter($plan['restore'], static fn (array $item): bool => $item['path'] === $path);

        return $plan;
    }

    /**
     * @param array<int, array{path: string, version: int}> $restore from plan()
     * @return int number of records restored
     */
    public function apply(array $restore): int
    {
        $done = 0;
        foreach ($restore as $id => $item) {
            $folderID = $this->folderID(dirname($item['path']) === '.' ? '' : dirname($item['path']));
            DB::get_conn()->withTransaction(function () use ($id, $item, $folderID): void {
                $this->restore($id, $item['path'], $item['version'], $folderID);
            });
            ++$done;

            SQLDelete::create('"' . FileDetail::config()->get('table_name') . '"')->addWhere(['"FileID" = ?' => 0, '"Path" = ?' => $item['path']])->execute();
            $file = File::get()->setDataQueryParam('Subsite.filter', false)->byID($id);
            if ($file instanceof File) {
                FileIndexer::singleton()->syncFile($file);
            }
        }

        return $done;
    }

    /**
     * The folder for a path, made with exactly the names on disk: Folder::find_or_make() cleans them
     * up ("My Images" becomes "My-Images"), and saving a file in such a folder would then move it.
     */
    public function folderID(string $path): int
    {
        $folderClasses = ClassInfo::subclassesFor(Folder::class);
        $parentID = 0;
        foreach ($path === '' ? [] : explode('/', $path) as $name) {
            $id = 0;
            foreach (DB::prepared_query('SELECT "ID", "Name", "ClassName" FROM "File" WHERE "ParentID" = ? AND "Name" = ?', [$parentID, $name]) as $row) {
                // compared again here: the database sees "māori" and "maori" as the same name
                if ($row['Name'] === $name && in_array($row['ClassName'], $folderClasses, true)) {
                    $id = (int) $row['ID'];
                }
            }

            if ($id === 0) {
                $folder = Folder::create();
                $folder->ParentID = $parentID;
                $folder->Name = $name;
                $id = (int) $folder->write();
                foreach (['File', 'File_Live'] as $table) {
                    SQLUpdate::create('"' . $table . '"')->setAssignments(['"Name"' => $name])->addWhere(['"ID" = ?' => $id])->execute();
                }
            }

            $parentID = $id;
        }

        return $parentID;
    }

    protected function lastIDFor(string $path): int
    {
        return (int) DB::prepared_query('SELECT MAX("RecordID") FROM "File_Versions" WHERE "FileFilename" = ?', [$path])->value();
    }

    /**
     * @param array<string, bool> $recorded
     * @param array{restore: array<int, array{path: string, version: int}>, skipped: array<string, string[]>} $plan
     */
    protected function consider(int $id, array &$recorded, array &$plan): void
    {
        if (isset($plan['restore'][$id]) || (int) DB::prepared_query('SELECT COUNT(*) FROM "File" WHERE "ID" = ?', [$id])->value() > 0 || (int) DB::prepared_query('SELECT COUNT(*) FROM "File_Live" WHERE "ID" = ?', [$id])->value() > 0) {
            return;
        }

        $row = DB::prepared_query('SELECT * FROM "File_Versions" WHERE "RecordID" = ? AND "WasDeleted" = 0 AND "FileFilename" <> \'\' ORDER BY "Version" DESC LIMIT 1', [$id])->record();
        if (! $row) {
            $plan['skipped']['No earlier version of the record'][] = '#' . $id;

            return;
        }

        $path = (string) $row['FileFilename'];
        if (isset($recorded[$path])) {
            return;
        }

        $problem = match (true) {
            ! $this->isPublicFile($path) => 'File is no longer on disk (or not public)',
            // its content is needed for the record
            ! is_readable(ASSETS_PATH . '/' . $path) => 'Not restored: the file can not be read (check its permissions)',
            ! in_array($row['CanViewType'], [InheritedPermissions::ANYONE, InheritedPermissions::INHERIT], true) || $this->folderIsRestricted(dirname($path)) => 'Was limited to certain people',
            default => '',
        };
        if ($problem !== '') {
            $plan['skipped'][$problem][] = '#' . $id . ': ' . $path;

            return;
        }

        $recorded[$path] = true;
        $plan['restore'][$id] = ['path' => $path, 'version' => (int) $row['Version']];
    }

    protected function restore(int $id, string $path, int $version, int $folderID): void
    {
        $newVersion = 1 + (int) DB::prepared_query('SELECT MAX("Version") FROM "File_Versions" WHERE "RecordID" = ?', [$id])->value();
        $className = (string) DB::prepared_query('SELECT "ClassName" FROM "File_Versions" WHERE "RecordID" = ? AND "Version" = ?', [$id, $version])->value();
        $className = is_a($className, File::class, true) ? $className : File::class;
        $now = DBDatetime::now()->Rfc2822();
        foreach (ClassInfo::dataClassesFor($className) as $class) {
            $table = DataObject::getSchema()->tableName($class);
            $row = DB::prepared_query('SELECT * FROM "' . $table . '_Versions" WHERE "RecordID" = ? AND "Version" = ?', [$id, $version])->record();
            if (! $row) {
                continue;
            }

            $changes = $table === 'File'
                // the content on disk counts: with another hash the file would be seen as missing
                ? ['ParentID' => $folderID, 'Name' => basename($path), 'FileHash' => sha1_file(ASSETS_PATH . '/' . $path), 'FileVariant' => '', 'LastEdited' => $now]
                : [];
            foreach ([$table, $table . '_Live'] as $target) {
                $this->insert($target, array_merge($row, $changes, ['ID' => $id], $table === 'File' ? ['Version' => $newVersion] : []));
            }

            $history = array_merge($row, $changes, ['Version' => $newVersion, 'WasPublished' => 1, 'WasDraft' => 1, 'WasDeleted' => 0, 'AuthorID' => 0, 'PublisherID' => 0]);
            unset($history['ID']);
            $this->insert($table . '_Versions', $history);
        }
    }

    /**
     * @param array<string, mixed> $values only the columns the table has are used
     */
    protected function insert(string $table, array $values): void
    {
        $assignments = [];
        foreach (array_intersect_key($values, DB::field_list($table)) as $column => $value) {
            $assignments['"' . $column . '"'] = $value;
        }

        SQLInsert::create('"' . $table . '"')->addRow($assignments)->execute();
    }

    protected function isPublicFile(string $path): bool
    {
        $root = (string) realpath(ASSETS_PATH);
        $absolute = realpath($root . '/' . $path);

        return $absolute !== false && is_file($absolute) && str_starts_with($absolute, $root . '/') && ! str_starts_with($absolute, $root . '/.');
    }

    protected function folderIsRestricted(string $folderPath): bool
    {
        if ($folderPath === '.') {
            return false;
        }

        $parentID = 0;
        $restricted = array_flip(ViewAccess::singleton()->restrictedIDs());
        foreach (explode('/', $folderPath) as $name) {
            $parentID = (int) DB::prepared_query('SELECT "ID" FROM "File" WHERE "ParentID" = ? AND "Name" = ?', [$parentID, $name])->value();
            if ($parentID === 0) {
                return false;
            }

            if (isset($restricted[$parentID])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, bool> the path of every current file record
     */
    protected function recordedPaths(): array
    {
        $paths = [];
        foreach (['File', 'File_Live'] as $table) {
            foreach (DB::query('SELECT "FileFilename" FROM "' . $table . '" WHERE "FileFilename" <> \'\'') as $row) {
                $paths[(string) $row['FileFilename']] = true;
            }
        }

        return $paths;
    }

    /**
     * @return array{0: array<string, true>, 1: array<int, true>} asset paths and file IDs that page text uses
     */
    public function referencedInText(): array
    {
        $paths = $ids = [];
        foreach (UsageFinder::singleton()->htmlFieldTargets() as $target) {
            foreach (array_keys($target['tables']) as $table) {
                $column = $target['column'];
                foreach (DB::prepared_query('SELECT "' . $column . '" AS "Html" FROM "' . $table . '" WHERE "' . $column . '" LIKE ? OR "' . $column . '" LIKE ? OR "' . $column . '" LIKE ?', ['%assets/%', '%[image %', '%[file_link%']) as $row) {
                    $html = (string) $row['Html'];
                    preg_match_all('#\[(?:image\b[^\]]*?\bid\s*=\s*["\']?|file_link,\s*id=)(\d+)#i', $html, $codes);
                    foreach ($codes[1] as $id) {
                        $ids[(int) $id] = true;
                    }

                    preg_match_all('#\s(?:src|href)\s*=\s*(["\'])(.*?)\1#is', $html, $addresses);
                    foreach ($addresses[2] as $address) {
                        $link = PathLinkConverter::singleton()->ownAssetLink($address);
                        if ($link) {
                            $paths[(string) preg_replace('#(^|/)[0-9a-f]{10}/#', '$1', $link['path'])] = true;
                        }
                    }
                }
            }
        }

        return [$paths, $ids];
    }
}
