<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Extensions;

use Override;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;
use Sunnysideup\AssetsOverview\Api\FileIndexer;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Sunnysideup\AssetsOverview\Model\FileSource;

/**
 * Adds the "source" of a file (e.g. a stock photo site) and keeps the
 * throw-away FileDetail cache honest when a file changes.
 *
 * @property File|FileExtension $owner
 * @property int $SourceID
 * @method FileSource Source()
 */
class FileExtension extends Extension
{
    private static array $has_one = [
        'Source' => FileSource::class,
    ];

    public function updateCMSFields(FieldList $fields): void
    {
        if ($this->owner->ID && Permission::check('ADMIN')) {
            $field = DropdownField::create('SourceID', 'Source', FileSource::get()->map('ID', 'Title'))
                ->setEmptyString('(not set)');

            // File::getCMSFields() is a flat list, but subclasses and other extensions may use tabs
            if ($fields->hasTabSet()) {
                $fields->addFieldToTab('Root.Main', $field);
            } else {
                $fields->push($field);
            }
        }
    }

    protected function onAfterWrite(): void
    {
        $owner = $this->owner;
        if (! $owner->ID || $owner instanceof Folder) {
            return;
        }

        FileIndexer::singleton()->syncFile($owner);

        // CHANGE_VALUE: only when the value really is different, not just set again
        $hashChanged = $owner->isChanged('FileHash', DataObject::CHANGE_VALUE);
        if ($hashChanged || $owner->isChanged('FileFilename', DataObject::CHANGE_VALUE) || $owner->isChanged('ParentID', DataObject::CHANGE_VALUE)) {
            FileDetail::invalidate((int) $owner->ID, $hashChanged);
        }
    }

    /**
     * Publishing and unpublishing change the status shown in the browser.
     */
    protected function onAfterPublish(): void
    {
        $this->refreshRow();
    }

    protected function onAfterUnpublish(): void
    {
        $this->refreshRow();
    }

    protected function onAfterDelete(): void
    {
        FileDetail::forget((int) $this->owner->ID);
    }

    protected function refreshRow(): void
    {
        $owner = $this->owner;
        if ($owner->ID && ! $owner instanceof Folder && FileDetail::get_for_file((int) $owner->ID)) {
            FileIndexer::singleton()->syncFile($owner);
        }
    }
}
