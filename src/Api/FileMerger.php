<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use Psr\Log\LoggerInterface;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Throwable;

/**
 * Merges one file into another: everything that used the file to remove
 * (relations, shortcodes, hard-coded links) is pointed at the file to keep,
 * and then the file to remove is deleted.
 *
 * Always call plan() first and show it. Nothing changes until merge().
 */
class FileMerger
{
    use Extensible;
    use Injectable;

    /**
     * What a merge would do, without doing it.
     *
     * @return array{problems: string[], warnings: string[], changes: array<int, array<string, mixed>>, hits: array<string, array<string, mixed>>}
     */
    public function plan(File $remove, File $keep): array
    {
        $plan = ['problems' => [], 'warnings' => [], 'changes' => [], 'hits' => []];
        $this->checkFiles($remove, $keep, $plan);
        if ($plan['problems'] !== []) {
            return $plan;
        }

        $plan['hits'] = UsageFinder::singleton()->findHits([$remove])[(int) $remove->ID] ?? [];
        $plan['changes'] = UsageFinder::singleton()->describe($plan['hits']);
        foreach ($this->owners($plan['hits']) as $owner) {
            if ($owner instanceof DataObject && ! $owner->canEdit()) {
                $plan['problems'][] = 'You are not allowed to edit ' . $owner->getTitle() . ' (' . $owner->i18n_singular_name() . '), which uses this file.';
            }
        }

        return $plan;
    }

    /**
     * Do it. Returns the plan plus what happened.
     *
     * @return array{problems: string[], warnings: string[], changes: array<int, array<string, mixed>>, hits: array<string, array<string, mixed>>, log: string[], deleted: bool}
     */
    public function merge(File $remove, File $keep): array
    {
        $result = $this->plan($remove, $keep) + ['log' => [], 'deleted' => false];
        if ($result['problems'] !== []) {
            return $result;
        }

        $connection = DB::get_conn();
        $connection->transactionStart();
        try {
            $this->repoint($remove, $keep, $result);
            $remaining = UsageFinder::singleton()->findHits([$remove])[(int) $remove->ID] ?? [];
            if ($remaining === []) {
                $this->copySource($remove, $keep);
                $result['log'][] = 'Deleted ' . $remove->Name . '.';
                $this->delete($remove);
                $result['deleted'] = true;
            } else {
                $result['problems'][] = count($remaining) . ' place(s) could not be updated, so ' . $remove->Name . ' was NOT deleted.';
            }

            $connection->transactionEnd();
        } catch (Throwable $throwable) {
            $connection->transactionRollback();
            // details go to the log, not to the screen (they can contain SQL)
            Injector::inst()->get(LoggerInterface::class)->error('File merge failed: ' . $throwable->getMessage(), ['exception' => $throwable]);
            $result['problems'][] = 'Nothing was changed, because something went wrong. The details are in the error log.';
            $result['deleted'] = false;
        }

        FileDetail::invalidate((int) $keep->ID, false);
        FileDetail::forget((int) $remove->ID);

        return $result;
    }

    /**
     * @param array<string, mixed> $plan
     */
    protected function checkFiles(File $remove, File $keep, array &$plan): void
    {
        if ($remove instanceof Folder || $keep instanceof Folder) {
            $plan['problems'][] = 'Folders can not be merged.';
        }

        if ((int) $remove->ID === (int) $keep->ID) {
            $plan['problems'][] = 'Please pick two different files.';
        }

        if ($plan['problems'] !== []) {
            return;
        }

        if (! $remove->canDelete()) {
            $plan['problems'][] = 'You are not allowed to delete ' . $remove->Name . '.';
        }

        // the file to keep can get the source of the deleted one
        if (! $keep->canEdit()) {
            $plan['problems'][] = 'You are not allowed to edit ' . $keep->Name . '.';
        }

        if (! $keep->canView() || ! $keep->exists()) {
            $plan['problems'][] = 'The file to keep is missing from disk, or you may not view it.';
        }

        if ($remove->appCategory() !== $keep->appCategory()) {
            $plan['problems'][] = 'These are different types of file (' . $remove->appCategory() . ' and ' . $keep->appCategory() . ').';
        }

        // live pages must not end up pointing at a file nobody can see
        if ($remove->isPublished() && ! $keep->isPublished()) {
            $plan['problems'][] = 'Publish the file to keep (' . $keep->Name . ') first, as the file to remove is published.';
        }

        $this->addQualityWarnings($remove, $keep, $plan);
    }

    /**
     * @param array<string, mixed> $plan
     */
    protected function addQualityWarnings(File $remove, File $keep, array &$plan): void
    {
        if ($remove->appCategory() === 'image') {
            $removeRatio = $remove->getHeight() ? $remove->getWidth() / $remove->getHeight() : 0;
            $keepRatio = $keep->getHeight() ? $keep->getWidth() / $keep->getHeight() : 0;
            if ($removeRatio > 0 && $keepRatio > 0 && abs($removeRatio - $keepRatio) / $removeRatio > 0.02) {
                $plan['warnings'][] = 'The images have a different shape (width compared to height), so pages may show the kept image stretched or cropped.';
            }

            if ($keep->getWidth() < $remove->getWidth()) {
                $plan['warnings'][] = 'The file to keep is smaller (' . $keep->getWidth() . 'px wide) than the file to remove (' . $remove->getWidth() . 'px wide).';
            }
        }

        if (strtolower((string) $remove->getExtension()) !== strtolower((string) $keep->getExtension())) {
            $plan['warnings'][] = 'The file types differ (.' . $remove->getExtension() . ' and .' . $keep->getExtension() . ').';
        }
    }

    /**
     * Places where text links to the file by its path (these break when the file moves; links that
     * use the file ID do not). Call before the file is moved.
     *
     * @return array<string, array<string, mixed>>
     */
    public function pathLinkHits(File $file): array
    {
        $hits = UsageFinder::singleton()->findHits([$file])[(int) $file->ID] ?? [];

        return array_filter($hits, static fn (array $hit): bool => $hit['kind'] === 'html' && ! empty($hit['path']));
    }

    /**
     * After a file has moved: change the hard-coded links in text to its new path (draft first, and
     * republish records that were published and clean, like a merge does).
     *
     * @param array<string, array<string, mixed>> $hits from pathLinkHits(), taken BEFORE the move
     * @return string[] what was updated
     */
    public function rewritePathLinks(File $file, string $oldPath, array $hits): array
    {
        $result = ['log' => []];
        $matcher = new HtmlLinkMatcher((int) $file->ID, $oldPath);
        $perOwner = [];
        foreach ($hits as $hit) {
            $perOwner[$hit['class'] . '#' . $hit['id']][] = $hit;
        }

        foreach ($perOwner as $ownerHits) {
            $this->repointOwner($ownerHits, $matcher, $file, $result);
        }

        return $result['log'];
    }

    /**
     * @param array<string, array<string, mixed>> $hits
     * @return DataObject[]
     */
    protected function owners(array $hits): array
    {
        $owners = [];
        foreach ($hits as $hit) {
            if ($hit['kind'] === 'many_many') {
                continue;
            }

            $key = $hit['class'] . '#' . $hit['id'];
            if (! isset($owners[$key])) {
                $owners[$key] = $this->loadOwner((string) $hit['class'], (int) $hit['id']);
            }
        }

        return array_filter($owners);
    }

    /**
     * The draft record, or the live one if there is no draft any more.
     */
    protected function loadOwner(string $class, int $id): ?DataObject
    {
        $owner = DataObject::get_by_id($class, $id);
        if (! $owner && Injector::inst()->get($class)->hasExtension(Versioned::class)) {
            return Versioned::get_by_stage($class, Versioned::LIVE)->byID($id);
        }

        return $owner;
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function repoint(File $remove, File $keep, array &$result): void
    {
        $matcher = new HtmlLinkMatcher((int) $remove->ID, (string) $remove->getFilename());
        $perOwner = [];
        foreach ($result['hits'] as $hit) {
            if ($hit['kind'] === 'many_many') {
                $this->repointManyMany($hit, $remove, $keep);

                continue;
            }

            $perOwner[$hit['class'] . '#' . $hit['id']][] = $hit;
        }

        foreach ($perOwner as $hits) {
            $this->repointOwner($hits, $matcher, $keep, $result);
        }
    }

    /**
     * Swap the join row to the kept file, or drop it if the owner already has the kept file.
     *
     * @param array<string, mixed> $hit
     */
    protected function repointManyMany(array $hit, File $remove, File $keep): void
    {
        $table = (string) $hit['table'];
        $column = (string) $hit['column'];
        $ownerColumn = (string) $hit['ownerColumn'];
        $already = DB::prepared_query(
            'SELECT COUNT(*) FROM "' . $table . '" WHERE "' . $ownerColumn . '" = ? AND "' . $column . '" = ?',
            [$hit['id'], $keep->ID]
        )->value();
        if ((int) $already > 0) {
            DB::prepared_query(
                'DELETE FROM "' . $table . '" WHERE "' . $ownerColumn . '" = ? AND "' . $column . '" = ?',
                [$hit['id'], $remove->ID]
            );

            return;
        }

        DB::prepared_query(
            'UPDATE "' . $table . '" SET "' . $column . '" = ? WHERE "' . $ownerColumn . '" = ? AND "' . $column . '" = ?',
            [$keep->ID, $hit['id'], $remove->ID]
        );
    }

    /**
     * Draft first (through the ORM, so there is a new version and link tracking is updated),
     * and republish if the record was published and had no unpublished changes.
     * Live hits that the republish did not cover are updated directly.
     *
     * @param array<int, array<string, mixed>> $hits
     * @param array<string, mixed> $result
     */
    protected function repointOwner(array $hits, HtmlLinkMatcher $matcher, File $keep, array &$result): void
    {
        $class = (string) $hits[0]['class'];
        $id = (int) $hits[0]['id'];
        $draftHits = array_filter($hits, static fn (array $hit): bool => $hit['stage'] === 'draft');
        $liveHits = array_filter($hits, static fn (array $hit): bool => $hit['stage'] === 'live');
        $republished = false;

        if ($draftHits !== []) {
            // draft only: a record that only exists live is updated directly, below
            $record = DataObject::get_by_id($class, $id);
            if ($record instanceof DataObject) {
                $isVersioned = $record->hasExtension(Versioned::class);
                $wasClean = $isVersioned && $record->isPublished() && ! $record->isModifiedOnDraft();
                $this->applyHits($record, $draftHits, $matcher, $keep);
                $record->write();
                if ($wasClean) {
                    $record->publishSingle();
                    $republished = true;
                }

                $result['log'][] = 'Updated ' . $record->i18n_singular_name() . ': ' . $record->getTitle() . ($wasClean ? ' (republished)' : '');
            }
        }

        if ($liveHits !== [] && ! $republished) {
            $this->updateLiveDirectly($liveHits, $matcher, $keep);
            $result['log'][] = 'Updated the live version of ' . $class . ' #' . $id . '.';
        }
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     */
    protected function applyHits(DataObject $record, array $hits, HtmlLinkMatcher $matcher, File $keep): void
    {
        foreach ($hits as $hit) {
            $column = (string) $hit['column'];
            if ($hit['kind'] === 'has_one') {
                $record->setField($column, (int) $keep->ID);
                $classField = substr($column, 0, -2) . 'Class';
                if ($record->hasField($classField) && $record->getField($classField)) {
                    $record->setField($classField, $keep->ClassName);
                }
            } else {
                $record->setField($column, $matcher->replaceWith((string) $record->getField($column), (int) $keep->ID, (string) $keep->getFilename()));
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     */
    protected function updateLiveDirectly(array $hits, HtmlLinkMatcher $matcher, File $keep): void
    {
        foreach ($hits as $hit) {
            $table = (string) $hit['table'];
            $column = (string) $hit['column'];
            if ($hit['kind'] === 'has_one') {
                DB::prepared_query(
                    'UPDATE "' . $table . '" SET "' . $column . '" = ? WHERE "ID" = ? AND "' . $column . '" = ?',
                    [$keep->ID, $hit['id'], $matcher->getId()]
                );

                continue;
            }

            $html = (string) DB::prepared_query('SELECT "' . $column . '" FROM "' . $table . '" WHERE "ID" = ?', [$hit['id']])->value();
            DB::prepared_query(
                'UPDATE "' . $table . '" SET "' . $column . '" = ? WHERE "ID" = ?',
                [$matcher->replaceWith($html, (int) $keep->ID, (string) $keep->getFilename()), $hit['id']]
            );
        }
    }

    protected function copySource(File $remove, File $keep): void
    {
        // projects can carry their own file data over to the file that is kept
        $this->extend('updateMergedFile', $remove, $keep);

        if ($remove->SourceID && ! $keep->SourceID) {
            $keep->SourceID = $remove->SourceID;
            $wasClean = $keep->isPublished() && ! $keep->isModifiedOnDraft();
            $keep->write();
            if ($wasClean) {
                $keep->publishSingle();
            }
        }
    }

    protected function delete(File $file): void
    {
        if ($file->hasMethod('doArchive')) {
            $file->doArchive();

            return;
        }

        $file->delete();
    }
}
