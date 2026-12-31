<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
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
     * @param string[] $columns columns of the File table that changed, when nothing else did
     * @return string[] what else was updated
     */
    public function saveAndPublish(File $file, array $columns = []): array
    {
        if (! $file->isPublished()) {
            $file->write();

            return [];
        }

        if ($columns !== [] && $file->isModifiedOnDraft()) {
            $file->write();
            $this->copyToLive($file, $columns);

            return [];
        }

        $hitsPerPath = $this->pathLinksBeforeChange($file, $file->isChanged('ParentID'));
        $file->write();
        $file->publishSingle();

        $log = [];
        foreach ($hitsPerPath as $path => $hits) {
            if ($hits !== [] && $path !== (string) $file->getFilename()) {
                $log = array_merge($log, FileMerger::singleton()->rewritePathLinks($file, $path, $hits));
            }
        }

        return $log;
    }

    /**
     * Straight into the live table: publishing would take the other waiting changes with it.
     *
     * @param string[] $columns
     */
    protected function copyToLive(File $file, array $columns): void
    {
        $assignments = [];
        foreach ($columns as $column) {
            $assignments['"' . $column . '"'] = $file->getField($column);
        }

        SQLUpdate::create('"' . DataObject::getSchema()->tableName(File::class) . '_Live"')
            ->setAssignments($assignments)
            ->addWhere(['"ID" = ?' => (int) $file->ID])
            ->execute();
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
