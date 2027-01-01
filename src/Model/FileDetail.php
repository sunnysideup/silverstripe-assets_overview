<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Model;

use Override;
use League\Flysystem\FilesystemException;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Flushable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\Security\Permission;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin;
use Sunnysideup\AssetsOverview\Api\FileIndexer;
use Sunnysideup\AssetsOverview\Api\Preview;
use Sunnysideup\AssetsOverview\Api\ViewAccess;
use Sunnysideup\AssetsOverview\Filters\IssueFilter;
use Sunnysideup\YesNoAnyFilter\FixBooleanSearchAsExtension;
use Throwable;

/**
 * Throw-away table behind File Review: ONE ROW FOR EVERY FILE, whether it is in the
 * database, on disk, or both. Everything worth filtering and sorting on is stored here
 * (copied from the file where needed), so File Review is a plain GridField.
 *
 * It is a cache: not versioned, safe to empty, rebuilt by File Review and the scan task.
 * Usage is kept until the file changes (see FileExtension) or until a flush.
 *
 * @property string $Name
 * @property string $Title
 * @property string $Path path from the assets folder (as the database knows it)
 * @property string $DiskPath path on disk from the assets folder (differs for protected files)
 * @property string $Folder
 * @property string $Extension
 * @property string $Category
 * @property bool $InDatabase
 * @property bool $OnDisk
 * @property string $Status
 * @property string $CopyState empty, or why a resized copy is listed (see FileIndexer)
 * @property bool $HasSource
 * @property bool $IsLarge
 * @property bool $IsScanned
 * @property bool $HasSameName
 * @property bool $HasDuplicate
 * @property bool $HasLookalike
 * @property bool $OnlyInOrphans
 * @property bool $HasPathLink
 * @property string $UsageState
 * @property int $SizeBytes
 * @property int $Width
 * @property int $Height
 * @property string $ContentHash
 * @property string $ImageHash
 * @property string $AvgColor
 * @property int $ColorSortKey
 * @property string $Scanned
 * @property string $UsageJSON
 * @property int $UsageCount
 * @property string $UsageChecked
 * @property int $SameNameCount
 * @property int $DuplicateCount
 * @property int $LooksSameCount
 * @property int $FileID
 * @property int $SourceID
 * @method File File()
 * @method FileSource Source()
 */
class FileDetail extends DataObject implements Flushable
{
    private static string $table_name = 'AssetsOverview_FileDetail';

    private static string $singular_name = 'File';

    private static string $plural_name = 'Files';

    private static array $db = [
        'Name' => 'Varchar(255)',
        'Title' => 'Varchar(255)',
        'Path' => 'Varchar(500)',
        'DiskPath' => 'Varchar(500)',
        'Folder' => 'Varchar(500)',
        'Extension' => 'Varchar(20)',
        'Category' => 'Varchar(20)',
        'InDatabase' => 'Boolean(1)',
        'OnDisk' => 'Boolean(1)',
        'Status' => 'Varchar(20)',
        'CopyState' => 'Varchar(10)',
        'HasSource' => 'Boolean',
        'IsLarge' => 'Boolean',
        'IsScanned' => 'Boolean',
        'HasSameName' => 'Boolean',
        'HasDuplicate' => 'Boolean',
        'HasLookalike' => 'Boolean',
        'OnlyInOrphans' => 'Boolean',
        'HasPathLink' => 'Boolean',
        'UsageState' => 'Varchar(10)',
        'SizeBytes' => 'Int',
        'Width' => 'Int',
        'Height' => 'Int',
        'ContentHash' => 'Varchar(64)',
        'ImageHash' => 'Varchar(32)',
        'AvgColor' => 'Varchar(7)',
        'ColorSortKey' => 'Int',
        'Scanned' => 'Datetime',
        'UsageJSON' => 'Text',
        'UsageCount' => 'Int',
        'UsageChecked' => 'Datetime',
        'SameNameCount' => 'Int',
        'DuplicateCount' => 'Int',
        'LooksSameCount' => 'Int',
    ];

    private static array $has_one = [
        'File' => File::class,
        'Source' => FileSource::class,
    ];

    private static array $indexes = [
        'FileID' => true,
        'Path' => true,
        'Name' => true,
        'Extension' => true,
        'SizeBytes' => true,
        'ColorSortKey' => true,
        'ImageHash' => true,
        'ContentHash' => true,
    ];

    private static string $default_sort = '"Name" ASC';

    // no hidden "General Search" field in the filter form: Keyword does that job
    private static string $general_search_field_name = '';

    private static array $casting = [
        'ThumbCell' => 'HTMLFragment',
        'NameCell' => 'HTMLFragment',
        'FlagsCell' => 'HTMLFragment',
        'SizeCell' => 'HTMLFragment',
        'ColourCell' => 'HTMLFragment',
        'UsedCell' => 'HTMLFragment',
        'SourceCell' => 'HTMLFragment',
        'StatusCell' => 'HTMLFragment',
    ];

    /**
     * The filters in the GridField header, in the order they are shown (the order is set here, see
     * scaffoldSearchFields). Any of these can be combined. "Keyword" looks in the file name and the title.
     * Groups: what it is, where it is and its state, source, usage, duplicates, size and scan state; the file ID last.
     */
    private static array $searchable_fields = [
        'Keyword' => ['title' => 'Keyword (in the file name or title)', 'filter' => 'PartialMatchFilter', 'field' => TextField::class, 'match_any' => ['Name', 'Title']],
        // not a column: "match_any" lets the filter apply its own condition (see IssueFilter)
        'Issue' => ['filter' => IssueFilter::class, 'title' => 'Issue (something to check)', 'field' => DropdownField::class, 'match_any' => ['CopyState']],
        'Category' => ['filter' => 'ExactMatchFilter', 'title' => 'Kind of file (image, document, etc.)'],
        'Extension' => ['filter' => 'ExactMatchFilter', 'title' => 'File type (extension, e.g. jpg or pdf)'],
        'Folder' => ['filter' => 'ExactMatchFilter', 'title' => 'Folder (number of files directly in it)'],
        'InDatabase' => ['filter' => 'ExactMatchFilter', 'title' => 'In the database (a file record exists)'],
        'OnDisk' => ['filter' => 'ExactMatchFilter', 'title' => 'On disk (the file itself exists)'],
        'Status' => ['filter' => 'ExactMatchFilter', 'title' => 'Publish status (published, modified or draft)'],
        'HasSource' => ['filter' => 'ExactMatchFilter', 'title' => 'Has a source (where it came from)'],
        'SourceID' => ['filter' => 'ExactMatchFilter', 'title' => 'Which source', 'field' => DropdownField::class],
        'UsageState' => ['filter' => 'ExactMatchFilter', 'title' => 'Used on the website (only files whose usage has been checked)'],
        'OnlyInOrphans' => ['filter' => 'ExactMatchFilter', 'title' => 'Only on blocks without page (so not really in use)'],
        'HasPathLink' => ['filter' => 'ExactMatchFilter', 'title' => 'Hard-coded link in text (breaks if the file is moved or renamed)'],
        'HasSameName' => ['filter' => 'ExactMatchFilter', 'title' => 'Same file name as another file'],
        'HasDuplicate' => ['filter' => 'ExactMatchFilter', 'title' => 'Has an identical copy (same content)'],
        'HasLookalike' => ['filter' => 'ExactMatchFilter', 'title' => 'Has a look-alike image (looks the same, not identical)'],
        'IsLarge' => ['filter' => 'ExactMatchFilter', 'title' => 'Large file'],
        'IsScanned' => ['filter' => 'ExactMatchFilter', 'title' => 'Scanned (size, colour and look-alikes worked out)'],
        'FileID' => ['title' => 'File ID (the number shown in the details)', 'filter' => 'ExactMatchFilter', 'field' => TextField::class],
    ];

    /**
     * Usage is saved in this table and kept across flushes (a flush happens on every deploy, and
     * looking usage up for thousands of files is slow). It is dropped when the file changes, and
     * the overnight task looks it up again. Set this to true to also drop it on every flush.
     */
    private static bool $clear_usage_on_flush = false;

    /**
     * "Update file details" is not offered again for this long after it has finished (pages
     * change, so "used in" gets out of date), unless there are files still to be worked out.
     */
    private static int $update_stale_seconds = 900;

    private const UPDATED_CACHE_KEY = 'fileDetailsUpdated';

    public static function mark_updated(): void
    {
        static::update_cache()->set(self::UPDATED_CACHE_KEY, true, (int) static::config()->get('update_stale_seconds'));
    }

    public static function updated_recently(): bool
    {
        return static::update_cache()->has(self::UPDATED_CACHE_KEY);
    }

    /**
     * Empty the table. Nothing is lost: every column comes from the files and their records.
     */
    public static function clear_all(): void
    {
        DB::query('DELETE FROM "' . static::config()->get('table_name') . '"');
        static::update_cache()->delete(self::UPDATED_CACHE_KEY);
    }

    protected static function update_cache(): CacheInterface
    {
        return Injector::inst()->get(CacheInterface::class . '.assetsoverviewCache');
    }

    public static function flush(): void
    {
        try {
            if (static::config()->get('clear_usage_on_flush') && DB::is_active() && ClassInfo::hasTable(static::config()->get('table_name'))) {
                static::clear_all_usage();
            }
        } catch (Throwable) {
            // flush must never break a request (e.g. database not ready yet)
        }
    }

    public static function clear_all_usage(): void
    {
        DB::query(
            'UPDATE "' . static::config()->get('table_name') . '" SET "UsageJSON" = NULL, "UsageChecked" = NULL, "UsageCount" = 0, "UsageState" = \'\', "OnlyInOrphans" = 0, "HasPathLink" = 0'
        );
    }

    /**
     * The problems you can filter on (the buttons below the list): key => group (a row of buttons), label and SQL condition,
     * in the order they are shown.
     * The conditions are fixed text and numbers from config.
     *
     * @return array<string, array{group: string, label: string, where: string, hint?: string}>
     */
    public static function issues(): array
    {
        $config = FileIndexer::singleton()->config();
        $large = (int) $config->get('warn_size_bytes');
        $veryLarge = (int) $config->get('bad_size_bytes');
        $huge = (int) $config->get('huge_size_bytes');
        $table = '"' . static::config()->get('table_name') . '".';
        $col = static fn (string $name): string => $table . '"' . $name . '"';
        $issue = static fn (string $group, string $label, string $where): array => ['group' => $group, 'label' => $label, 'where' => $where];
        $restricted = ViewAccess::singleton()->restrictedIDs();
        $isImage = 'COALESCE(' . $col('Category') . ", '') = 'image'";
        $isOther = 'COALESCE(' . $col('Category') . ", '') <> 'image'";
        $between = static fn (int $from, int $below): string => $col('SizeBytes') . ' >= ' . $from . ' AND ' . $col('SizeBytes') . ' < ' . $below;

        return [
            'missing' => $issue('Errors', 'Missing from disk', $col('InDatabase') . ' = 1 AND ' . $col('OnDisk') . ' = 0'),
            'onlycopy' => $issue('Errors', 'Resized copy: original missing', $col('CopyState') . " = '" . FileIndexer::COPY_ONLY_VERSION . "'"),
            'notindb' => $issue('Errors', 'Not in the database', $col('InDatabase') . ' = 0 AND COALESCE(' . $col('CopyState') . ", '') = ''"),
            'leftovercopy' => $issue('Errors', 'Resized copy left behind', $col('CopyState') . " = '" . FileIndexer::COPY_LEFTOVER . "'"),
            'liveonly' => $issue('Visibility', 'Live site only', $col('Status') . " = '" . FileIndexer::STATUS_LIVE_ONLY . "'"),
            'draftonly' => $issue('Visibility', 'Draft only', $col('Status') . " = 'draft'"),
            'modified' => $issue('Visibility', 'Published with draft changes', $col('Status') . " = 'modified'"),
            'published' => $issue('Visibility', 'Published', $col('Status') . " = 'published'"),
            'restricted' => $issue('Visibility', 'Restricted access', $restricted === [] ? '1 = 0' : $col('FileID') . ' IN (' . implode(',', $restricted) . ')')
                + ['hint' => 'Only logged in people, or chosen groups or users, can view it'],
            // only a file in the database can be given a source
            'nosource' => $issue('Visibility', 'No Source', $col('FileID') . ' > 0 AND ' . $col('HasSource') . ' = 0'),
            'unused' => $issue('Usage', 'Not used', $col('UsageState') . " = 'unused' AND " . $col('OnlyInOrphans') . ' = 0'),
            'orphaned' => $issue('Usage', 'Only on blocks without page', $col('OnlyInOrphans') . ' = 1'),
            'pathlink' => $issue('Usage', 'Hard-coded link', $col('HasPathLink') . ' = 1'),
            'identical' => $issue('Doubles', 'Identical copy', $col('HasDuplicate') . ' = 1'),
            'lookalike' => $issue('Doubles', 'Looks the same', $col('HasLookalike') . ' = 1'),
            'samename' => $issue('Doubles', 'Same name', $col('HasSameName') . ' = 1'),
            // images and other files apart: a PDF or video is only worth a look from the XL size
            'largeimage' => $issue('Size', 'Large images', $isImage . ' AND ' . $between($large, $veryLarge))
                + ['hint' => File::format_size($large) . ' to ' . File::format_size($veryLarge)],
            'xlimage' => $issue('Size', 'XL images', $isImage . ' AND ' . $between($veryLarge, $huge))
                + ['hint' => File::format_size($veryLarge) . ' to ' . File::format_size($huge)],
            'xxlimage' => $issue('Size', 'XXL images', $isImage . ' AND ' . $col('SizeBytes') . ' >= ' . $huge)
                + ['hint' => File::format_size($huge) . ' or more'],
            'xlfile' => $issue('Size', 'XL files', $isOther . ' AND ' . $between($veryLarge, $huge))
                + ['hint' => 'Not images: ' . File::format_size($veryLarge) . ' to ' . File::format_size($huge)],
            'xxlfile' => $issue('Size', 'XXL files', $isOther . ' AND ' . $col('SizeBytes') . ' >= ' . $huge)
                + ['hint' => 'Not images: ' . File::format_size($huge) . ' or more'],
        ];
    }

    /**
     * The size from which a file is flagged as large. Other files than images (PDF, video, etc.) are
     * only flagged from the XL size, as smaller ones are normal.
     */
    public static function large_from(string $category): int
    {
        return (int) FileIndexer::singleton()->config()->get($category === 'image' ? 'warn_size_bytes' : 'bad_size_bytes');
    }

    public static function get_for_file(int $fileID): ?self
    {
        return $fileID > 0 ? static::get()->filter('FileID', $fileID)->first() : null;
    }

    /**
     * Forget what we know about one file.
     *
     * @param bool $hashChanged the file content changed, so hash, size etc. are old too
     */
    public static function invalidate(int $fileID, bool $hashChanged): void
    {
        if ($fileID <= 0 || ! ClassInfo::hasTable(static::config()->get('table_name'))) {
            return;
        }

        $set = '"UsageJSON" = NULL, "UsageChecked" = NULL, "UsageCount" = 0, "UsageState" = \'\', "OnlyInOrphans" = 0, "HasPathLink" = 0';
        if ($hashChanged) {
            $set .= ', "ContentHash" = NULL, "Scanned" = NULL, "IsScanned" = 0';
        }

        DB::prepared_query(
            'UPDATE "' . static::config()->get('table_name') . '" SET ' . $set . ' WHERE "FileID" = ?',
            [$fileID]
        );
    }

    public static function forget(int $fileID): void
    {
        if ($fileID > 0 && ClassInfo::hasTable(static::config()->get('table_name'))) {
            DB::prepared_query(
                'DELETE FROM "' . static::config()->get('table_name') . '" WHERE "FileID" = ?',
                [$fileID]
            );
        }
    }

    /**
     * Keep the yes / no columns that the filters use in step with the details they come from.
     */
    #[Override]
    protected function onBeforeWrite()
    {
        parent::onBeforeWrite();
        $indexer = FileIndexer::singleton();
        $this->HasSource = (int) $this->SourceID > 0;
        $this->IsScanned = (bool) $this->ContentHash || (! $this->FileID && $this->SizeBytes > 0);
        if (! $this->Category) {
            $this->Category = $indexer->categoryFor((string) $this->Extension);
        }

        $this->IsLarge = (int) $this->SizeBytes >= static::large_from((string) $this->Category);
        // used only in blocks that are on no page is not in use
        $this->UsageState = $this->UsageChecked ? ((int) $this->UsageCount > 0 && ! $this->OnlyInOrphans ? 'used' : 'unused') : '';
        $this->HasPathLink = str_contains((string) $this->UsageJSON, '(hard-coded link)');
    }

    public function getUsageItems(): ?array
    {
        if (! $this->UsageChecked || ! $this->UsageJSON) {
            return null;
        }

        $data = json_decode((string) $this->UsageJSON, true);

        return is_array($data) ? $data : null;
    }

    // ---- what the GridField shows --------------------------------------------------

    public function getThumbCell(): DBField
    {
        $file = $this->FileID ? $this->File() : null;
        $canDraw = $this->OnDisk && Preview::kindFor((string) $this->Extension) === 'image';
        // for a picture the CMS does not treat as an image (e.g. TIFF) its thumbnail is only a generic icon
        if ($file instanceof File && ($file instanceof Image || ! $canDraw) && FileIndexer::singleton()->isReadable($file)) {
            try {
                $thumbnail = (string) $file->CMSThumbnail()?->forTemplate();
            } catch (FilesystemException) {
                $thumbnail = '';
            }

            if (str_contains($thumbnail, '<img')) {
                return $this->html($thumbnail);
            }
        }

        // pictures the CMS has no thumbnail for, including those that are only on disk
        if ($canDraw) {
            return $this->html('<img class="ao-thumb" src="' . Convert::raw2att(AssetsOverviewAdmin::previewLink($this, true)) . '" alt="" loading="lazy">');
        }

        return $this->html('<span class="ao-nothumb font-icon-p-attachment" aria-hidden="true"></span>');
    }

    public function getNameCell(): DBField
    {
        $title = $this->Title ?: $this->Name;

        $lock = $this->isNotPublic()
            ? '<span class="font-icon-lock ao-lock" title="Not public" aria-hidden="true"></span><span class="ao-sr">Not public: </span>'
            : '';

        return $this->html(
            '<strong class="ao-name">' . $lock . Convert::raw2xml($title) . '</strong>'
            . '<small class="ao-path">' . Convert::raw2xml($this->Path ?: $this->DiskPath) . '</small>'
        );
    }

    /**
     * A visitor who is not logged in can not open it: a draft, or a file only some people may see.
     * When there is a published version, that is the one that counts.
     */
    public function isNotPublic(): bool
    {
        if (! $this->OnDisk) {
            return false;
        }

        if (! $this->FileID) {
            return str_starts_with((string) $this->DiskPath, '.protected/');
        }

        $id = (int) $this->FileID;
        $file = Versioned::get_by_stage(File::class, Versioned::LIVE)->byID($id) ?? File::get()->byID($id);

        try {
            return $file instanceof File && $file->getVisibility() === AssetStore::VISIBILITY_PROTECTED;
        } catch (FilesystemException) {
            // the web server can not read it, so a visitor can not open it either
            return true;
        }
    }

    public function getFlagsCell(): DBField
    {
        $config = FileIndexer::singleton()->config();
        $icons = [];
        $add = static function (string $icon, string $class, string $label, int $count = 0) use (&$icons): void {
            $icons[] = '<span class="ao-icon ' . $class . '" title="' . Convert::raw2att($label) . '"><span class="' . $icon . '" aria-hidden="true"></span>'
                . ($count > 0 ? '<span class="ao-icon__count">' . $count . '</span>' : '')
                . '<span class="ao-sr">' . Convert::raw2xml($label) . '</span></span>';
        };

        if ($this->CopyState === FileIndexer::COPY_LEFTOVER) {
            $add('font-icon-picture', 'ao-icon--warn', 'Resized copy left behind: its original is not in the database');
        } elseif ($this->CopyState === FileIndexer::COPY_ONLY_VERSION) {
            $add('font-icon-picture', 'ao-icon--bad', 'Resized copy of a file that is missing from disk: keep it, it may be the only version left');
        } elseif (! $this->InDatabase) {
            $add('font-icon-database', 'ao-icon--bad', 'On disk but not in the database');
        }

        if ($this->InDatabase && ! $this->OnDisk) {
            $add('font-icon-cancel-circled', 'ao-icon--bad', 'In the database but missing from disk');
        }

        if ($this->OnlyInOrphans) {
            $add('font-icon-link-broken', 'ao-icon--warn', 'Only used in blocks that are not on any page, so not really in use');
        } elseif ($this->UsageState === 'unused') {
            $add('font-icon-block', 'ao-icon--warn', 'Not used anywhere that we could find');
        } elseif ($this->UsageState === 'used') {
            $add('font-icon-link', 'ao-icon--ok', 'Used in ' . $this->UsageCount . ' place(s)', (int) $this->UsageCount);
        }

        if ($this->HasPathLink) {
            $add('font-icon-code', 'ao-icon--bad', 'Hard-coded link in text, not an ID link: it breaks if the file is moved or renamed');
        }

        if ($this->SameNameCount > 0) {
            $add('font-icon-page-multiple', 'ao-icon--warn', $this->SameNameCount . ' other file(s) with the same name', (int) $this->SameNameCount);
        }

        if ($this->DuplicateCount > 0) {
            $add('font-icon-clone', 'ao-icon--warn', $this->DuplicateCount . ' identical copy/copies of this file', (int) $this->DuplicateCount);
        }

        if ($this->LooksSameCount > 0) {
            $add('font-icon-image', 'ao-icon--warn', $this->LooksSameCount . ' other image(s) that look the same', (int) $this->LooksSameCount);
        }

        $kind = $this->Category === 'image' ? 'image' : 'file';
        if ($this->SizeBytes >= (int) $config->get('huge_size_bytes')) {
            $add('font-icon-attention', 'ao-icon--bad', 'XXL ' . $kind);
        } elseif ($this->SizeBytes >= (int) $config->get('bad_size_bytes')) {
            $add('font-icon-attention', 'ao-icon--bad', 'XL ' . $kind);
        } elseif ($this->SizeBytes >= static::large_from((string) $this->Category)) {
            $add('font-icon-resize', 'ao-icon--warn', 'Large ' . $kind);
        }

        if ($this->InDatabase && $this->Status !== 'published' && $this->Status !== '') {
            $colour = $this->Status === 'draft' ? 'ao-icon--warn' : 'ao-icon--bad';
            $add('font-icon-eye-with-line', $colour, $this->getStatusLabel());
        }

        if ($this->HasSource) {
            $add('font-icon-flag', 'ao-icon--ok', 'Source: ' . $this->Source()->Title);
        }

        return $this->html('<span class="ao-icons">' . implode('', $icons) . '</span>');
    }

    public function getSizeCell(): DBField
    {
        if (! $this->OnDisk) {
            return $this->html('-');
        }

        $config = FileIndexer::singleton()->config();
        $class = $this->SizeBytes >= (int) $config->get('bad_size_bytes') ? 'ao-size--bad' : ($this->SizeBytes >= static::large_from((string) $this->Category) ? 'ao-size--warn' : '');
        $size = $this->IsScanned || $this->SizeBytes > 0 ? File::format_size($this->SizeBytes) : '?';

        return $this->html(
            '<span class="ao-size ' . $class . '">' . Convert::raw2xml($size) . '</span>'
            . ($this->Width && $this->Height ? '<small class="ao-dims">' . (int) $this->Width . ' x ' . (int) $this->Height . '</small>' : '')
        );
    }

    public function getColourCell(): DBField
    {
        return $this->html(
            $this->AvgColor
                ? '<span class="ao-swatch" style="background:' . Convert::raw2att($this->AvgColor) . '" title="Average colour ' . Convert::raw2att($this->AvgColor) . '"></span>'
                : ''
        );
    }

    /**
     * The status flags the CMS shows for versioned records ("Draft", "Modified"): same keys (which are the
     * CSS classes, e.g. status-modified), texts and titles as the versioned module. The CMS has no flag
     * for a published record, so "Published" (status-published, styled in this module's CSS the same way
     * as the others, in green) and the grey "Not in the database" (status-archived, the CMS grey) are added.
     *
     * @return array<string, array{text: string, title: string}>
     */
    #[Override]
    public function getStatusFlags(bool $cached = true): array
    {
        if (! $this->InDatabase) {
            return ['archived' => [
                'text' => 'Not in the database',
                'title' => 'On disk, but there is no file record in the database',
            ]];
        }

        return match ((string) $this->Status) {
            FileIndexer::STATUS_LIVE_ONLY => ['removedfromdraft' => [
                'text' => 'Live site only',
                'title' => 'There is a live record but no draft record, so it does not show in Files',
            ]],
            'draft' => ['addedtodraft' => [
                'text' => _t(Versioned::class . '.FLAG_ADDEDTODRAFT_SHORT', 'Draft'),
                'title' => _t(Versioned::class . '.FLAG_ADDEDTODRAFT_HELP', 'Item has not been published yet'),
            ]],
            'modified' => ['modified' => [
                'text' => _t(Versioned::class . '.FLAG_MODIFIEDONDRAFT_SHORT', 'Modified'),
                'title' => _t(Versioned::class . '.FLAG_MODIFIEDONDRAFT_HELP', 'Item has unpublished changes'),
            ]],
            'published' => ['published' => [
                'text' => 'Published',
                'title' => 'Item is published and has no unpublished changes',
            ]],
            default => [],
        };
    }

    /**
     * The status of a file in the database as the CMS shows it: the badge markup core uses in a GridField
     * (styled by the CMS's own stylesheet), so "Draft" and "Modified" look exactly as they do in the Files
     * section.
     *
     * @param string $status published | modified | draft
     * @param string $extraClass e.g. "ss-gridfield-badge" (adds the margin that the GridField gives it)
     */
    public static function status_badge(string $status, string $extraClass = ''): string
    {
        return static::create(['Status' => $status, 'InDatabase' => 1])->getStatusFlagMarkup($extraClass);
    }

    public function getStatusCell(): DBField
    {
        $missing = $this->InDatabase && ! $this->OnDisk
            ? '<span class="badge status-missing ss-gridfield-badge">Missing from disk</span>'
            : '';

        return $this->html($this->getStatusFlagMarkup('ss-gridfield-badge') . $missing);
    }

    /**
     * "Used in" for the CSV export.
     */
    public function getUsedExport(): string
    {
        return match (true) {
            ! $this->FileID => '',
            ! $this->UsageState => 'not checked',
            (bool) $this->OnlyInOrphans => 'not in use (' . (int) $this->UsageCount . ' blocks on no page)',
            default => (string) (int) $this->UsageCount,
        };
    }

    public function getStatusLabel(): string
    {
        return match ($this->Status) {
            'published' => 'Published',
            'modified' => 'Published, unpublished changes',
            'draft' => 'Draft only',
            FileIndexer::STATUS_LIVE_ONLY => 'Live site only (not in draft)',
            default => $this->InDatabase ? '' : 'Not in the database',
        };
    }

    /**
     * The source, as a list that saves when you pick one (see the admin JavaScript, which posts to the
     * same "setsource" action as the list in the expanded row). Files that are not in the database have none.
     */
    public function getSourceCell(): DBField
    {
        if (! $this->InDatabase || (int) $this->FileID <= 0) {
            return $this->html('');
        }

        static $options = null;
        $options ??= FileSource::get()->map('ID', 'Title')->toArray();
        $html = '<option value="0">(not set)</option>';
        foreach ($options as $id => $title) {
            $html .= '<option value="' . (int) $id . '"' . ((int) $id === (int) $this->SourceID ? ' selected' : '') . '>' . Convert::raw2xml((string) $title) . '</option>';
        }

        return $this->html(
            '<select class="ao-source-inline" data-ao-source-inline data-ao-file="' . (int) $this->FileID . '" aria-label="Source of ' . Convert::raw2att((string) $this->Name) . '">' . $html . '</select>'
            . '<span class="ao-saved ao-inline-message" data-ao-inline-message aria-live="polite"></span>'
        );
    }

    public function getSourceName(): string
    {
        return $this->SourceID ? (string) $this->Source()->Title : '';
    }

    public function getUsedCell(): DBField
    {
        // usage is only looked up for files with a draft record
        if (! $this->FileID) {
            return $this->html('<span class="ao-muted">-</span>');
        }

        // an empty value is stored as NULL or '', depending on how it was written
        if (! $this->UsageState) {
            return $this->html('<span class="ao-muted" title="Not looked up yet. Open this row, or use Update file details.">not checked</span>');
        }

        if ($this->OnlyInOrphans) {
            return $this->html('Not in use<small class="ao-path">' . (int) $this->UsageCount . ' block(s) on no page</small>');
        }

        return $this->html((string) (int) $this->UsageCount);
    }

    /**
     * The filter header builds its inputs from here: swap the plain text inputs for lists of real
     * choices. Every list starts with "(Any)", which is the default (the filter is not used).
     * Yes / no lists come from the yes-no-any-filter module.
     */
    #[Override]
    public function scaffoldSearchFields($_params = null)
    {
        $fields = parent::scaffoldSearchFields($_params);
        $yesNo = FixBooleanSearchAsExtension::dropdown_source_for_boolean_fields();
        $any = ['' => $yesNo[''] ?? '(Any)'];
        $replace = function (string $name, array $options) use ($fields, $any): void {
            $old = $fields->dataFieldByName($name);
            if ($old) {
                $fields->replaceField($name, DropdownField::create($name, $old->Title(), $any + $options)->setValue(''));
            }
        };

        $replace('Issue', array_map(static fn (array $issue): string => $issue['label'], static::issues()));
        $replace('Extension', $this->distinctValues('Extension'));
        $replace('Category', $this->distinctValues('Category'));
        $replace('Folder', $this->foldersWithCounts());
        $replace('Status', ['published' => 'Published', 'modified' => 'Modified (published, with unpublished changes)', 'draft' => 'Draft (not published yet)', FileIndexer::STATUS_LIVE_ONLY => 'Live site only (not in draft)']);
        $replace('SourceID', FileSource::get()->map('ID', 'Title')->toArray());
        $replace('UsageState', ['used' => 'Used', 'unused' => 'Not used']);
        foreach (['InDatabase', 'OnDisk', 'HasSource', 'HasSameName', 'HasDuplicate', 'HasLookalike', 'OnlyInOrphans', 'HasPathLink', 'IsLarge', 'IsScanned'] as $name) {
            $replace($name, array_diff_key($yesNo, ['' => true]));
        }

        // the limit is config, so the label says what it really is
        $large = $fields->dataFieldByName('IsLarge');
        if ($large) {
            $large->setTitle('Large (images from ' . File::format_size(static::large_from('image')) . ', other files from ' . File::format_size(static::large_from('document')) . ')');
        }

        // projects can turn their own filters into lists here
        $this->extend('updateFileSearchFields', $fields);

        return $fields;
    }

    /**
     * Folder (path) => "Folder (number of files in it)", A to Z. Only the files directly in a folder
     * are counted: a folder's sub folders are listed (and counted) on their own.
     *
     * @return array<string, string>
     */
    protected function foldersWithCounts(): array
    {
        $folders = [];
        foreach (DB::query('SELECT "Folder", COUNT(*) AS "Total" FROM "' . static::config()->get('table_name') . '" WHERE "Folder" IS NOT NULL AND "Folder" <> \'\' GROUP BY "Folder"') as $row) {
            $folders[(string) $row['Folder']] = (int) $row['Total'];
        }

        uksort($folders, static fn (string $a, string $b): int => strcasecmp($a, $b));
        $top = FileIndexer::TOP_LEVEL_FOLDER;
        $options = [];
        foreach ($folders as $folder => $total) {
            $options[$folder] = ($folder === $top ? '(top level, no folder)' : $folder) . ' (' . $total . ')';
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    protected function distinctValues(string $column): array
    {
        $values = [];
        foreach (DB::query('SELECT DISTINCT "' . $column . '" FROM "' . static::config()->get('table_name') . '" WHERE "' . $column . '" <> \'\' ORDER BY "' . $column . '"') as $row) {
            $values[(string) $row[$column]] = (string) $row[$column];
        }

        return $values;
    }

    protected function html(string $html): DBField
    {
        return DBField::create_field('HTMLFragment', $html);
    }

    #[Override]
    public function canView($member = null)
    {
        return (bool) Permission::check('ADMIN', 'any', $member);
    }

    #[Override]
    public function canEdit($member = null)
    {
        return false;
    }

    #[Override]
    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    #[Override]
    public function canDelete($member = null)
    {
        return false;
    }
}
