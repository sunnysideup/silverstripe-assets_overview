<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Versioned\Versioned;

/**
 * Saves a change made to a file in File Review without leaving it "Modified".
 */
class FilePublisher
{
    use Injectable;

    /**
     * A published file with nothing else waiting is saved and published. A file that already has
     * unpublished changes gets only the given columns written to its live record, so the other
     * changes stay waiting. Without columns (a move, which also moves the file itself) everything
     * waiting is published. A file that was never published stays a draft: publishing it would
     * make it public.
     *
     * When the path of the live file changes (moved or renamed), hard-coded links in text that use
     * an old path are changed to the new one.
     *
     * @param File $file with the change set on it, not written yet
     * @return string[] what else was updated
     */
    public function saveAndPublish(File $file): array
    {
        if (! $file->isPublished()) {
            $file->write();

            return [];
        }

        $hitsPerPath = $this->pathLinksBeforeChange($file, $file->isChanged('ParentID'));
        $file->write();
        $file->publishSingle();

        return $this->rewriteOldLinks($file, $hitsPerPath);
    }

    /**
     * Publish what is saved as a draft. Hard-coded links follow when the live path changes.
     *
     * @return string[] what else was updated
     */
    public function publish(File $file): array
    {
        $hitsPerPath = $file->isPublished() ? $this->pathLinksBeforeChange($file, false) : [];
        $file->publishSingle();

        return $this->rewriteOldLinks($file, $hitsPerPath);
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $hitsPerPath from pathLinksBeforeChange()
     * @return string[] what was updated
     */
    protected function rewriteOldLinks(File $file, array $hitsPerPath): array
    {
        $log = [];
        foreach ($hitsPerPath as $path => $hits) {
            if ($hits !== [] && $path !== (string) $file->getFilename()) {
                $log = array_merge($log, FileMerger::singleton()->rewritePathLinks($file, $path, $hits));
            }
        }

        return $log;
    }

    /**
     * Set columns of a file in draft and published at once, straight in the tables.
     *
     * Not a save on purpose: saving also moves a file whose stored path does not match its folder,
     * and links to its old address from other sites then stop working. Nothing else that is waiting
     * gets published, and no new version is made.
     *
     * @param array<string, int|string> $values column of the File table => value
     */
    public function writeColumns(File $file, array $values): void
    {
        $assignments = [];
        foreach ($values + ['LastEdited' => DBDatetime::now()->Rfc2822()] as $column => $value) {
            $assignments['"' . $column . '"'] = $value;
        }

        $table = DataObject::getSchema()->tableName(File::class);
        foreach ([$table, $table . '_Live'] as $target) {
            SQLUpdate::create('"' . $target . '"')
                ->setAssignments($assignments)
                ->addWhere(['"ID" = ?' => (int) $file->ID])
                ->execute();
        }

        foreach ($values as $column => $value) {
            $file->setField($column, $value);
        }

        FileIndexer::singleton()->syncFile($file);
    }

    /**
     * Hard-coded links to the draft and live paths of a file. Only looked up (it reads every HTML
     * field) when publishing can change the live path.
     *
     * @return array<string, array<string, array<string, mixed>>> path => hits
     */
    public function pathLinksBeforeChange(File $file, bool $moving): array
    {
        $draft = Versioned::get_by_stage(File::class, Versioned::DRAFT)->byID((int) $file->ID);
        $live = Versioned::get_by_stage(File::class, Versioned::LIVE)->byID((int) $file->ID);
        if (! $draft instanceof File || ! $live instanceof File) {
            return [];
        }

        if (! $moving && (string) $draft->getFilename() === (string) $live->getFilename()) {
            return [];
        }

        $hits = [];
        foreach ([$draft, $live] as $record) {
            $hits[(string) $record->getFilename()] ??= FileMerger::singleton()->pathLinkHits($record);
        }

        return $hits;
    }
}
