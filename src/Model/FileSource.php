<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Model;

use Override;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\ClassInfo;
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
use Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin;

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
            GridField::create('Files', 'Files with this source', $this->Files(), $config)
                ->setDescription('Upload new files in the Files section, then find them here to link them. Removing a file from this list only clears its source.')
        );

        return $fields;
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
