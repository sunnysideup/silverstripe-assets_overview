<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Traits;

use SilverStripe\Assets\File;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPStreamResponse;
use SilverStripe\Core\Environment;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\Security\DefaultAdminService;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use Sunnysideup\AssetsOverview\Api\Quarantine;

/**
 * The File Review actions that move files which are not in the database, and review them.
 * For the default admin only, checked on every action.
 */
trait QuarantineActions
{
    public static function canQuarantine(): bool
    {
        $member = Security::getCurrentUser();

        return $member instanceof Member && static::isAllowed($member) && DefaultAdminService::isDefaultAdmin($member->Email);
    }

    /**
     * The dry run. It is a POST because it rebuilds the list first.
     */
    public function quarantineplan(HTTPRequest $request): HTTPResponse
    {
        if (! $this->quarantinePostIsAllowed($request)) {
            return $this->notFound();
        }

        Environment::increaseTimeLimitTo(300);
        $only = $this->quarantineOnly($request);
        $plan = Quarantine::singleton()->plan($only);

        return $this->html('QuarantinePlan', [
            'Only' => $only,
            'Heading' => match ($only) {
                Quarantine::ONLY_LEFTOVER => 'Move left-behind resized copies',
                default => 'Move files that are not in the database',
            },
            'Count' => count($plan['move']),
            'Size' => File::format_size((int) array_sum($plan['move'])),
            'Files' => $this->quarantineRows(array_map(static fn (int $size): string => File::format_size($size), $plan['move'])),
            'MoreFiles' => max(0, count($plan['move']) - 500),
            'SkippedCount' => count($plan['skipped']),
            'Skipped' => $this->quarantineRows($plan['skipped']),
            'MoreSkipped' => max(0, count($plan['skipped']) - 500),
            'OldVersions' => $plan['oldVersions'],
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    public function quarantinestart(HTTPRequest $request): HTTPResponse
    {
        if (! $this->quarantinePostIsAllowed($request) || ! $request->postVar('Confirmed')) {
            return $this->quarantineRefused();
        }

        Environment::increaseTimeLimitTo(300);
        $started = Quarantine::singleton()->start($this->quarantineOnly($request));
        if ($started === null) {
            return $this->json(['ok' => false, 'message' => 'Could not make the folder to move the files to.'], 500);
        }

        return $this->json(['ok' => true, 'batch' => $started['batch'], 'remaining' => $started['total']]);
    }

    public function quarantinemove(HTTPRequest $request): HTTPResponse
    {
        if (! $this->quarantinePostIsAllowed($request)) {
            return $this->quarantineRefused();
        }

        Environment::increaseTimeLimitTo(300);
        $result = Quarantine::singleton()->moveRound((string) $request->postVar('Batch'), (int) Security::getCurrentUser()->ID);
        if ($result === null) {
            return $this->json(['ok' => false, 'message' => 'There is nothing left to move for this run.'], 404);
        }

        $failed = [];
        foreach ($result['failed'] as $path => $reason) {
            $failed[] = $path . ': ' . $reason;
        }

        return $this->json(['ok' => true, 'moved' => $result['moved'], 'failed' => $failed, 'remaining' => $result['remaining']]);
    }

    /**
     * The batches of moved files.
     */
    public function quarantinelist(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax() || ! static::canQuarantine()) {
            return $this->notFound();
        }

        $batches = ArrayList::create();
        foreach (Quarantine::singleton()->batches() as $name => $batch) {
            $batches->push(ArrayData::create([
                'Name' => $name,
                'Count' => $batch['files'],
                'Size' => File::format_size($batch['size']),
            ]));
        }

        return $this->html('QuarantineList', ['Batches' => $batches]);
    }

    public function quarantinebatch(HTTPRequest $request): HTTPResponse
    {
        $batch = (string) $request->getVar('Batch');
        if (! $request->isAjax() || ! static::canQuarantine() || ! isset(Quarantine::singleton()->batches()[$batch])) {
            return $this->notFound();
        }

        $files = ArrayList::create();
        $held = 0;
        $members = [];
        foreach (Quarantine::singleton()->entries($batch) as $entry) {
            $held += $entry['held'] ? 1 : 0;
            $by = (int) $entry['by'];
            $members[$by] ??= (string) Member::get()->byID($by)?->getName();
            $files->push(ArrayData::create([
                'Path' => $entry['from'],
                'Size' => File::format_size((int) $entry['size']),
                'IsHeld' => $entry['held'],
                'By' => $members[$by],
                'At' => DBField::create_field(DBDatetime::class, date('Y-m-d H:i:s', (int) strtotime((string) $entry['at'])))->Nice(),
            ]));
        }

        return $this->html('QuarantineBatch', [
            'Batch' => $batch,
            'Files' => $files,
            'HeldCount' => $held,
            'ZipLink' => $this->endpointLink('quarantinezip'),
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    public function quarantinezip(HTTPRequest $request): HTTPResponse
    {
        if (! $this->quarantinePostIsAllowed($request)) {
            return $this->notFound();
        }

        Environment::increaseTimeLimitTo(600);
        $batch = (string) $request->postVar('Batch');
        $zip = Quarantine::singleton()->zip($batch);
        if ($zip === null) {
            return $this->notFound();
        }

        // once open it can be deleted straight away: it is gone even when sending it fails
        $size = (int) filesize($zip);
        $stream = fopen($zip, 'rb');
        unlink($zip);
        if ($stream === false) {
            return $this->notFound();
        }

        return HTTPStreamResponse::create($stream, $size)
            ->addHeader('Content-Type', 'application/zip')
            // the batch name has been checked: digits and dashes only
            ->addHeader('Content-Disposition', 'attachment; filename="not-in-database-' . $batch . '.zip"')
            ->addHeader('Cache-Control', 'no-store');
    }

    public function quarantinerestore(HTTPRequest $request): HTTPResponse
    {
        if (! $this->quarantinePostIsAllowed($request)) {
            return $this->quarantineRefused();
        }

        Environment::increaseTimeLimitTo(300);
        $result = Quarantine::singleton()->restore((string) $request->postVar('Batch'));
        if ($result === null) {
            return $this->json(['ok' => false, 'message' => 'Not found.'], 404);
        }

        $message = $result['restored'] . ' files put back.';
        foreach ($result['failed'] as $path => $reason) {
            $message .= ' Not put back: ' . $path . ' (' . $reason . ')';
        }

        return $this->json(['ok' => true, 'message' => $message]);
    }

    public function quarantinedelete(HTTPRequest $request): HTTPResponse
    {
        if (! $this->quarantinePostIsAllowed($request) || ! $request->postVar('Confirmed')) {
            return $this->quarantineRefused();
        }

        $deleted = Quarantine::singleton()->delete((string) $request->postVar('Batch'));

        return $this->json(['ok' => $deleted, 'message' => $deleted ? 'Deleted for good.' : 'Could not delete.'], $deleted ? 200 : 404);
    }

    protected function quarantineOnly(HTTPRequest $request): string
    {
        $only = (string) $request->postVar('Only');

        return in_array($only, [Quarantine::ONLY_LEFTOVER, Quarantine::ONLY_NOT_IN_DATABASE], true) ? $only : '';
    }

    protected function quarantinePostIsAllowed(HTTPRequest $request): bool
    {
        return static::canQuarantine() && $this->postIsAllowed($request);
    }

    protected function quarantineRefused(): HTTPResponse
    {
        return $this->json(['ok' => false, 'message' => 'Not allowed. Please reload the page and try again.'], 403);
    }

    /**
     * @param array<string, string> $items path => note; the first 500 are shown
     */
    protected function quarantineRows(array $items): ArrayList
    {
        $list = ArrayList::create();
        foreach (array_slice($items, 0, 500, true) as $path => $note) {
            $list->push(ArrayData::create(['Path' => (string) $path, 'Note' => $note]));
        }

        return $list;
    }
}
