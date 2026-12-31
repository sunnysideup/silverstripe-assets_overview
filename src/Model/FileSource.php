<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Model;

use Override;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\Forms\GridField\GridFieldButtonRow;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\Forms\GridField\GridFieldSortableHeader;
use SilverStripe\Forms\GridField\GridFieldToolbarHeader;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\Queries\SQLUpdate;
use Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin;
use Sunnysideup\AssetsOverview\Api\SourceFilesList;

/**
 * Where a file came from (e.g. a stock photo site). Linked from File.SourceID.
 *
 * @property string $Title
 * @property string $URL
 * @property string $Note
 */
class FileSource extends DataObject
{
    private static string $table_name = 'AssetsOverview_FileSource';

    private static string $singular_name = 'File source';

    private static string $plural_name = 'File sources';

    private static array $db = [
        'Title' => 'Varchar(100)',
        'URL' => 'Varchar(255)',
        'Note' => 'Text',
    ];

    private static array $has_many = [
        'Files' => File::class . '.Source',
    ];

    private static array $indexes = [
        'Title' => true,
    ];

    private static array $summary_fields = [
        'Title' => 'Title',
        'URL' => 'Website',
        'FileCount' => 'Linked files',
        'Note.Summary' => 'Note',
    ];

    private static string $default_sort = '"Title" ASC';

    /**
     * Sources added on dev/build when the table is empty.
     * Edit the list in the CMS afterwards - this is only to get you started.
     */
    private static array $default_sources = [
        'Unsplash' => 'https://unsplash.com',
        'Pexels' => 'https://www.pexels.com',
        'Pixabay' => 'https://pixabay.com',
        'Own photography' => '',
        'Paid stock library' => '',
    ];

    /**
     * Number of files linked to this source (shown in the list of sources).
     */
    public function getFileCount(): int
    {
        return $this->isInDB() ? $this->Files()->count() : 0;
    }

    /**
     * Moves every file of this source to $keep and deletes this source. Use it to merge two
     * sources that turn out to be the same (e.g. a short name and a long name).
     *
     * Only the source column is changed (on the draft, live and version tables, and in the file
     * browser's cache), so no file gets a new version or becomes "modified". $keep keeps its own
     * website and note; if it has none, it takes them from this source. Nothing is changed when
     * $dryRun is true.
     *
     * @return int number of files that had this source (draft stage)
     */
    public function mergeInto(FileSource $keep, bool $dryRun = false): int
    {
        if (! $this->isInDB() || ! $keep->isInDB() || (int) $this->ID === (int) $keep->ID) {
            return 0;
        }

        $count = $this->getFileCount();
        if ($dryRun) {
            return $count;
        }

        // projects can carry their own settings of this source over to $keep
        $this->extend('onBeforeMergeInto', $keep);

        foreach (['File', 'File_Live', 'File_Versions', 'AssetsOverview_FileDetail'] as $table) {
            SQLUpdate::create('"' . $table . '"')
                ->setAssignments(['"SourceID"' => (int) $keep->ID])
                ->addWhere(['"SourceID" = ?' => (int) $this->ID])
                ->execute();
        }

        if (! $keep->URL && $this->URL) {
            $keep->URL = $this->URL;
        }

        if ($this->Note && ! str_contains((string) $keep->Note, (string) $this->Note)) {
            $keep->Note = trim($keep->Note . PHP_EOL . $this->Note);
        }

        $keep->write();
        $this->delete();
        $this->extend('onAfterMergeInto', $keep);

        return $count;
    }

    /**
     * The files that have this source: a list to look at (with a thumbnail), to link existing
     * files to this source (search by name or title), and to unlink them again. Unlinking does
     * not delete the file. New files are uploaded in the Files section, then linked here.
     */
    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->removeByName(['Files']);
        if (! $this->isInDB()) {
            return $fields;
        }

        $this->addMergeFields($fields);

        $config = GridFieldConfig::create()
            ->addComponent(GridFieldToolbarHeader::create())
            ->addComponent(GridFieldButtonRow::create('before'))
            ->addComponent(
                GridFieldAddExistingAutocompleter::create('buttons-before-left')
                    ->setSearchFields(['Name', 'Title'])
                    ->setSearchList(File::get()->exclude('ClassName', array_values(ClassInfo::subclassesFor(Folder::class))))
                    ->setPlaceholderText('Find a file by name or title to link it to this source')
            )
            ->addComponent(GridFieldSortableHeader::create())
            ->addComponent(
                GridFieldDataColumns::create()->setDisplayFields([
                    'CMSThumbnail' => 'Thumbnail',
                    'Name' => 'File name',
                    'FileFilename' => 'Path',
                ])
            )
            ->addComponent(GridFieldDeleteAction::create(true))
            ->addComponent(GridFieldPaginator::create(25));

        $fields->addFieldToTab(
            'Root.Main',
            GridField::create('Files', 'Files with this source', SourceFilesList::create(File::class, 'SourceID')->forForeignID($this->ID), $config)
                ->setDescription('Upload new files in the Files section, then find them here to link them. Removing a file from this list only clears its source.')
        );

        return $fields;
    }

    /**
     * The "merge into another source" part of the form. The button itself is added by
     * FileSourceItemRequestExtension.
     */
    protected function addMergeFields(FieldList $fields): void
    {
        $others = FileSource::get()->exclude('ID', $this->ID)->map('ID', 'Title')->toArray();
        if ($others === [] || ! $this->canDelete()) {
            return;
        }

        $fields->addFieldsToTab('Root.Merge', [
            LiteralField::create(
                'MergeWarning',
                '<div class="alert alert-danger"><strong>Warning: this can not be undone.</strong> '
                . 'Merging moves all ' . (int) $this->getFileCount() . ' file(s) of "' . Convert::raw2xml((string) $this->Title) . '" to the source you choose below, '
                . 'then deletes "' . Convert::raw2xml((string) $this->Title) . '". The files can not be moved back to this source afterwards.</div>'
            ),
            DropdownField::create('MergeIntoID', 'Merge into', $others)
                ->setEmptyString('(choose a source)'),
            CheckboxField::create('ConfirmMerge', 'I understand that this can not be undone'),
            LiteralField::create('MergeHelp', '<p>Then use the "Merge into the selected source" button. Unsaved changes on this page are not saved.</p>'),
        ]);
    }

    #[Override]
    public function requireDefaultRecords()
    {
        parent::requireDefaultRecords();
        if (static::get()->exists()) {
            return;
        }

        foreach ($this->config()->get('default_sources') as $title => $url) {
            static::create(['Title' => $title, 'URL' => $url])->write();
        }
    }

    #[Override]
    public function canView($member = null)
    {
        return AssetsOverviewAdmin::isAllowed($member);
    }

    #[Override]
    public function canEdit($member = null)
    {
        return $this->canView($member);
    }

    #[Override]
    public function canCreate($member = null, $context = [])
    {
        return $this->canView($member);
    }

    #[Override]
    public function canDelete($member = null)
    {
        return $this->canView($member);
    }
}
