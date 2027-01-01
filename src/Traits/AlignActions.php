<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Traits;

use SilverStripe\Assets\File;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Security\SecurityToken;
use Sunnysideup\AssetsOverview\Api\PathLinkConverter;
use Sunnysideup\AssetsOverview\Api\RecordAligner;
use Sunnysideup\AssetsOverview\Api\RecordRestorer;

/**
 * The File Review actions that line up page text, file records and files on disk: the same work as
 * the assets-overview-align task, one step at a time, each with a dry run first.
 */
trait AlignActions
{
    /**
     * The dry run, for everything or (with an ID) for the links to one file. A POST, as it takes a while.
     */
    public function alignplan(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->notFound();
        }

        $this->alignLimits();
        $file = null;
        if ((int) $request->postVar('ID') > 0) {
            $file = $this->fileFromRequest($request, true);
            if (! $file instanceof File) {
                return $this->notFound();
            }
        }

        // from "FIX" on a list: only the steps that list is about
        $only = $file ? '' : (string) $request->postVar('Only');
        if (! in_array($only, ['', 'links', 'add', 'missing'], true)) {
            return $this->notFound();
        }

        $withLinks = $only === '' || $only === 'links';
        $restore = $file || ! $withLinks ? ['restore' => [], 'skipped' => []] : RecordRestorer::singleton()->plan();
        $report = null;
        // records come first: until then the links can not be worked out
        if ($withLinks && $restore['restore'] === []) {
            $converter = PathLinkConverter::create();
            $file && $converter->setOnlyFile($file);
            $report = $converter->run(false);
        }

        $records = $file || $only === 'links' ? null : RecordAligner::singleton()->plan($only);

        return $this->html('Align', [
            'Only' => $only,
            'Heading' => match (true) {
                $file !== null => 'Use ID links for ' . $file->Name,
                $only === 'links' => 'Replace typed file addresses with links that keep working',
                $only === 'add' => 'Add files that the website does not know about',
                $only === 'missing' => 'Get missing files back',
                default => 'Align files',
            },
            'ShowTextSteps' => ! $file && $withLinks,
            'ShowRecordSteps' => $records !== null,
            'CanMoveInstead' => $only === 'add' && ! empty($records['skipped']) && static::canQuarantine(),
            'FileID' => $file ? (int) $file->ID : 0,
            'RestoreCount' => count($restore['restore']),
            'RestoreFiles' => $this->alignLines(array_column($restore['restore'], 'path')),
            'RestoreSkipped' => $this->alignGroups($restore['skipped']),
            'ShowLinks' => $report !== null,
            'Links' => $report['links'] ?? 0,
            'Images' => $report['images'] ?? 0,
            'Records' => count($report['records'] ?? []),
            'LinkSkipped' => $this->alignGroups($report['skipped'] ?? []),
            'MoveCount' => count($records['move'] ?? []),
            'CopyCount' => count($records['copy'] ?? []),
            'PublishCount' => count($records['publish'] ?? []),
            'RemoveCount' => count($records['remove'] ?? []),
            'AddCount' => count($records['add'] ?? []),
            'RecordChanges' => count($records['move'] ?? []) + count($records['copy'] ?? []) + count($records['publish'] ?? []) + count($records['remove'] ?? []) + count($records['add'] ?? []),
            'RecordSkipped' => $this->alignGroups($records['skipped'] ?? []),
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    public function alignrestore(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request) || ! $request->postVar('Confirmed') || ! File::singleton()->canCreate()) {
            return $this->alignRefused();
        }

        $this->alignLimits();
        $restorer = RecordRestorer::singleton();
        $done = $restorer->apply($restorer->plan()['restore']);

        return $this->json(['ok' => true, 'message' => 'Restored ' . $done . ' record(s).']);
    }

    public function alignlinks(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request) || ! $request->postVar('Confirmed')) {
            return $this->alignRefused();
        }

        $this->alignLimits();
        $converter = PathLinkConverter::create();
        if ((int) $request->postVar('ID') > 0) {
            $file = $this->fileFromRequest($request, true);
            if (! $file instanceof File || ! $file->canEdit()) {
                return $this->alignRefused();
            }

            $converter->setOnlyFile($file);
        }

        $report = $converter->run(true);

        return $this->json(['ok' => true, 'message' => 'Changed ' . $report['links'] . ' link(s) and ' . $report['images'] . ' image(s).']);
    }

    /**
     * Make the records agree with the files on disk, without changing any address.
     */
    public function alignrecords(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request) || ! $request->postVar('Confirmed') || ! File::singleton()->canCreate()) {
            return $this->alignRefused();
        }

        $this->alignLimits();
        $only = (string) $request->postVar('Only');
        if (! in_array($only, ['', 'add', 'missing'], true)) {
            return $this->alignRefused();
        }

        $aligner = RecordAligner::singleton();
        $plan = $aligner->plan($only);
        $aligner->apply($plan);

        return $this->json(['ok' => true, 'message' => 'Fixed ' . (count($plan['move']) + count($plan['copy']) + count($plan['publish']) + count($plan['remove']) + count($plan['add'])) . ' record(s) and file(s).']);
    }

    /**
     * Give one file that is on disk its deleted record back, with the same ID.
     */
    public function restorerecord(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request) || ! File::singleton()->canCreate()) {
            return $this->alignRefused();
        }

        $row = $this->diskRowFromRequest($request, true);
        $restore = $row ? RecordRestorer::singleton()->planFor((string) $row->Path)['restore'] : [];
        if ($restore === []) {
            return $this->json(['ok' => false, 'message' => 'There is no record that can be restored for this file.'], 400);
        }

        $rowID = (int) $row->ID;
        RecordRestorer::singleton()->apply($restore);

        return $this->json(['ok' => true, 'message' => 'Record restored and published.', 'removeDetail' => $rowID, 'fileID' => (int) array_key_first($restore)]);
    }

    protected function alignLimits(): void
    {
        Environment::increaseTimeLimitTo(3600);
        Environment::increaseMemoryLimitTo('1G');
    }

    protected function alignRefused(): HTTPResponse
    {
        return $this->json(['ok' => false, 'message' => 'Not allowed. Reload the page and try again.'], 403);
    }

    /**
     * @param string[] $lines
     * @return ArrayList<ArrayData> the first few hundred
     */
    protected function alignLines(array $lines): ArrayList
    {
        $list = ArrayList::create();
        foreach (array_slice($lines, 0, 200) as $line) {
            $list->push(ArrayData::create(['Text' => $line]));
        }

        return $list;
    }

    /**
     * @param array<string, string[]> $groups reason => lines
     * @return ArrayList<ArrayData>
     */
    protected function alignGroups(array $groups): ArrayList
    {
        $list = ArrayList::create();
        foreach ($groups as $reason => $lines) {
            $list->push(ArrayData::create(['Reason' => $reason, 'Count' => count($lines), 'Lines' => $this->alignLines($lines)]));
        }

        return $list;
    }
}
