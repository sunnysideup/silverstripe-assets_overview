<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use Psr\Log\LoggerInterface;
use SilverStripe\Assets\File;
use SilverStripe\Assets\FileNameFilter;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Throwable;

/**
 * The "FIX" for the lists of File Review that need work done file by file: publish what is not
 * published, and make XL and XXL images smaller. The other fixes are part of "Align files" and
 * "Move files not in the database".
 */
class ListFixer
{
    use Injectable;

    public const PUBLISH = ['draftonly', 'modified'];

    public const SHRINK = ['xlimage', 'xxlimage'];

    // not GIF: saving it again would lose the animation
    private const SHRINKABLE = ['jpg', 'jpeg', 'png', 'webp'];

    public static function handles(string $issue): bool
    {
        return in_array($issue, [...self::PUBLISH, ...self::SHRINK], true);
    }

    /**
     * Is there at least one file in the list that can be fixed? A quick look: usage is not looked up.
     */
    public function canFixAny(string $issue): bool
    {
        foreach ($this->rows($issue) as $row) {
            if ($this->problem($issue, $this->fileOf($row), $row) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{files: array<int, array{file: File, row: FileDetail}>, skipped: array<string, string[]>}
     */
    public function plan(string $issue): array
    {
        $plan = ['files' => [], 'skipped' => []];
        if (in_array($issue, self::SHRINK, true)) {
            $this->lookUpUsage($issue);
        }

        foreach ($this->rows($issue) as $row) {
            $file = $this->fileOf($row);
            $problem = $this->problem($issue, $file, $row);
            if ($problem === '') {
                $plan['files'][(int) $file->ID] = ['file' => $file, 'row' => $row];
            } else {
                $plan['skipped'][$problem][] = (string) $row->Path;
            }
        }

        return $plan;
    }

    /**
     * Fix the next few files of the list. Each one is checked again, and a file that is not in the
     * list (any more) is not touched.
     *
     * @param int[] $ids file IDs that were confirmed
     * @return array{done: int, failed: string[]}
     */
    public function apply(string $issue, array $ids): array
    {
        $result = ['done' => 0, 'failed' => []];
        if ($ids === []) {
            return $result;
        }

        foreach ($this->rows($issue)->filter('FileID', $ids) as $row) {
            $file = $this->fileOf($row);
            $problem = $this->problem($issue, $file, $row);
            if ($problem === '') {
                try {
                    $problem = in_array($issue, self::SHRINK, true) ? $this->shrink($file) : $this->publish($file);
                } catch (Throwable $throwable) {
                    Injector::inst()->get(LoggerInterface::class)->warning('Fixing file #' . $file->ID . ' failed: ' . $throwable->getMessage(), ['exception' => $throwable]);
                    $problem = 'Something went wrong (see the error log)';
                }
            }

            if ($problem === '') {
                ++$result['done'];
            } else {
                $result['failed'][] = $row->Path . ': ' . $problem;
            }
        }

        return $result;
    }

    protected function rows(string $issue): mixed
    {
        return FileDetail::get()->where(FileDetail::issues()[$issue]['where'])->sort('Path');
    }

    protected function fileOf(FileDetail $row): ?File
    {
        $file = $row->FileID ? File::get()->byID((int) $row->FileID) : null;

        return $file instanceof File && ! $file instanceof Folder ? $file : null;
    }

    /**
     * Why this file is left alone, or an empty string when it can be fixed.
     */
    protected function problem(string $issue, ?File $file, FileDetail $row): string
    {
        if (! $file instanceof File) {
            return 'Not in the database';
        }

        if (! FileIndexer::singleton()->isReadable($file)) {
            return 'The file is missing or can not be read';
        }

        // saving or publishing would move it, and links to its address would stop working
        if (! $this->keepsItsAddress($file)) {
            return 'Saving it would change its address: run Align files first';
        }

        if (in_array($issue, self::PUBLISH, true)) {
            return $file->canPublish() ? '' : 'You are not allowed to publish it';
        }

        return match (true) {
            ! $file instanceof Image || ! in_array(strtolower((string) $file->getExtension()), self::SHRINKABLE, true) => 'This type of image can not be made smaller safely',
            ! $file->canEdit() => 'You are not allowed to change it',
            $file->isPublished() && $file->isModifiedOnDraft() => 'It has unpublished changes: publish those first',
            (bool) $row->HasPathLink => 'Text links to it by its address: use ID links first',
            $this->isShared($file) => 'Another record uses the same file',
            default => '',
        };
    }

    protected function keepsItsAddress(File $file): bool
    {
        $folder = $file->ParentID ? (string) $file->Parent()->getFilename() : '';
        $name = (string) $file->Name;
        $filter = FileNameFilter::create();

        return $folder . $name === (string) $file->getFilename()
            && ($filter instanceof KeepExistingNamesFilter || $filter->filter($name) === $name);
    }

    protected function isShared(File $file): bool
    {
        foreach (['File', 'File_Live'] as $table) {
            if (DB::prepared_query('SELECT COUNT(*) FROM "' . $table . '" WHERE "FileFilename" = ? AND "ID" <> ?', [(string) $file->getFilename(), (int) $file->ID])->value() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the images of the list are used, for those not checked yet: it says if text links to
     * them by address.
     */
    protected function lookUpUsage(string $issue): void
    {
        $ids = array_filter($this->rows($issue)->where('"' . FileDetail::config()->get('table_name') . '"."UsageChecked" IS NULL')->column('FileID'));
        $ids === [] || UsageFinder::singleton()->forFiles(File::get()->filter('ID', $ids)->toArray());
    }

    /**
     * @return string what went wrong, if anything
     */
    protected function publish(File $file): string
    {
        FilePublisher::singleton()->publish($file);
        FileIndexer::singleton()->syncFile($file);

        return '';
    }

    /**
     * Make an image smaller than the XL size. A draft stays a draft. The original is put back when
     * the result is not a smaller file at the same address.
     *
     * @return string what went wrong, if anything
     */
    protected function shrink(File $file): string
    {
        $id = (int) $file->ID;
        $name = (string) $file->getFilename();
        $absolute = (string) FileIndexer::singleton()->absolutePathOf($name, (string) $file->getHash());
        $before = (int) filesize($absolute);
        $published = $file->isPublished();
        $backup = TEMP_PATH . '/ao-shrink-' . bin2hex(random_bytes(8)) . '.' . $file->getExtension();
        if (! copy($absolute, $backup)) {
            return 'Could not keep a copy of the original while working, so nothing was changed';
        }

        $ok = false;
        try {
            // under the XL size (the resizer counts in MB of 1024 x 1024)
            KeepNameResizer::create()
                ->setMaxFileSizeInMb(((int) FileIndexer::singleton()->config()->get('bad_size_bytes') - 1) / 1048576)
                ->runFromDbFile($file);
            $file = Versioned::get_by_stage(File::class, Versioned::DRAFT)->setUseCache(false)->byID($id);
            $ok = (string) $file->getFilename() === $name && FileIndexer::singleton()->isReadable($file);
        } finally {
            if (! $ok) {
                $this->putBack($id, $backup, $name, $published);
            }

            unlink($backup);
        }

        if (! $ok) {
            return 'It could not be saved at the same address, so the original was put back';
        }

        FileScanner::singleton()->scan($file);
        FileIndexer::singleton()->syncFile($file);

        return (int) $file->getAbsoluteSize() < $before ? '' : 'Could not be made smaller';
    }

    protected function putBack(int $id, string $backup, string $name, bool $published): void
    {
        $file = Versioned::get_by_stage(File::class, Versioned::DRAFT)->setUseCache(false)->byID($id);
        $file->setFromLocalFile($backup, $name, null, null, ['conflict' => 'overwrite']);
        $file->write();
        $published && $file->publishSingle();
    }
}
