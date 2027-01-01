<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Admin;

use League\Flysystem\FilesystemException;
use Override;
use Psr\Log\LoggerInterface;
use SilverStripe\Admin\AdminRootController;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\AssetAdmin\Controller\AssetAdmin;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPStreamResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldButtonRow;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use SilverStripe\Forms\GridField\GridFieldPageCount;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\Forms\GridField\GridFieldSortableHeader;
use SilverStripe\Forms\GridField\GridFieldToolbarHeader;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Security\DefaultAdminService;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Requirements;
use Sunnysideup\AssetsOverview\Api\AddAndRemoveFromDb;
use Sunnysideup\AssetsOverview\Api\FileIndexer;
use Sunnysideup\AssetsOverview\Api\FileMerger;
use Sunnysideup\AssetsOverview\Api\FilePublisher;
use Sunnysideup\AssetsOverview\Api\FileScanner;
use Sunnysideup\AssetsOverview\Api\Preview;
use Sunnysideup\AssetsOverview\Api\RecordRestorer;
use Sunnysideup\AssetsOverview\Api\SimilarFinder;
use Sunnysideup\AssetsOverview\Api\UsageFinder;
use Sunnysideup\AssetsOverview\Api\ViewAccess;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Sunnysideup\AssetsOverview\Model\FileSource;
use Sunnysideup\AssetsOverview\Traits\AlignActions;
use Sunnysideup\AssetsOverview\Traits\FixActions;
use Sunnysideup\AssetsOverview\Traits\QuarantineActions;
use Throwable;

/**
 * Browse every file, in the database and on disk, as a standard GridField: sort on any column,
 * filter on anything (the Filter button), export. Click a row to expand it for usage, same-name
 * and look-alike files, and the actions (preview, edit, download, merge, delete).
 *
 * The rows are in FileDetail (one row for every file). The expanded part and the dialogs are
 * loaded from the small endpoints below when needed. Administrators only.
 *
 * The second tab is a plain list of the file sources (stock sites, own photography, etc.).
 */
class AssetsOverviewAdmin extends ModelAdmin
{
    use AlignActions;
    use FixActions;
    use QuarantineActions;

    /**
     * Rows per page.
     */
    private static int $page_size = 25;

    /**
     * "Update file details" works in rounds: files whose row is brought up to date, and files
     * read (size, hash, colour), per request.
     */
    private static int $build_chunk_size = 300;

    private static int $scan_batch_size = 25;

    /**
     * Files whose usage is looked up per click round. Every round reads each HTML field once,
     * whatever the number of files, so bigger rounds are cheaper per file; keep it small enough
     * for the web server's time limit.
     */
    private static int $usage_batch_size = 100;

    private static string $url_segment = 'files-review';

    private static string $menu_title = 'File Review';

    private static string $menu_icon_class = 'font-icon-menu-files';

    private static float $menu_priority = 0.5;

    private static array $managed_models = [
        FileDetail::class => ['title' => 'Files'],
        FileSource::class => ['title' => 'Sources'],
    ];

    /**
     * Deleting and merging files changes content everywhere, so this is for administrators only.
     */
    private static array $required_permission_codes = [
        'ADMIN',
    ];

    // every action is ADMIN only as well, so none of them can be reached some other way
    private static array $allowed_actions = [
        'detail' => 'ADMIN',
        'download' => 'ADMIN',
        'diskdetail' => 'ADMIN',
        'diskdownload' => 'ADMIN',
        'preview' => 'ADMIN',
        'addtodatabase' => 'ADMIN',
        'confirmdelete' => 'ADMIN',
        'deletefile' => 'ADMIN',
        'mergeform' => 'ADMIN',
        'mergeplan' => 'ADMIN',
        'mergefiles' => 'ADMIN',
        'moveform' => 'ADMIN',
        'folders' => 'ADMIN',
        'movefile' => 'ADMIN',
        'setsource' => 'ADMIN',
        'refresh' => 'ADMIN',
        'syncbatch' => 'ADMIN',
        'scandisk' => 'ADMIN',
        'scanbatch' => 'ADMIN',
        'usagebatch' => 'ADMIN',
        'finishupdate' => 'ADMIN',
        'cleardetails' => 'ADMIN',
        'alignplan' => 'ADMIN',
        'alignrestore' => 'ADMIN',
        'alignlinks' => 'ADMIN',
        'alignrecords' => 'ADMIN',
        'restorerecord' => 'ADMIN',
        'fixplan' => 'ADMIN',
        'fixapply' => 'ADMIN',
        // these also need the default admin, see QuarantineActions
        'quarantineplan' => 'ADMIN',
        'quarantinestart' => 'ADMIN',
        'quarantinemove' => 'ADMIN',
        'quarantinelist' => 'ADMIN',
        'quarantinebatch' => 'ADMIN',
        'quarantinezip' => 'ADMIN',
        'quarantinerestore' => 'ADMIN',
        'quarantinedelete' => 'ADMIN',
    ];

    /**
     * ModelAdmin treats the first part of the address as a model, so each of our own actions
     * is routed first (the endpoints take their values from the query string or post).
     */
    private static array $url_handlers = [
        'detail' => 'detail',
        'download' => 'download',
        'diskdetail' => 'diskdetail',
        'diskdownload' => 'diskdownload',
        'preview' => 'preview',
        'addtodatabase' => 'addtodatabase',
        'confirmdelete' => 'confirmdelete',
        'deletefile' => 'deletefile',
        'mergeform' => 'mergeform',
        'mergeplan' => 'mergeplan',
        'mergefiles' => 'mergefiles',
        'moveform' => 'moveform',
        'folders' => 'folders',
        'movefile' => 'movefile',
        'setsource' => 'setsource',
        'refresh' => 'refresh',
        'syncbatch' => 'syncbatch',
        'scandisk' => 'scandisk',
        'scanbatch' => 'scanbatch',
        'usagebatch' => 'usagebatch',
        'finishupdate' => 'finishupdate',
        'cleardetails' => 'cleardetails',
        'alignplan' => 'alignplan',
        'alignrestore' => 'alignrestore',
        'alignlinks' => 'alignlinks',
        'alignrecords' => 'alignrecords',
        'restorerecord' => 'restorerecord',
        'fixplan' => 'fixplan',
        'fixapply' => 'fixapply',
        'quarantineplan' => 'quarantineplan',
        'quarantinestart' => 'quarantinestart',
        'quarantinemove' => 'quarantinemove',
        'quarantinelist' => 'quarantinelist',
        'quarantinebatch' => 'quarantinebatch',
        'quarantinezip' => 'quarantinezip',
        'quarantinerestore' => 'quarantinerestore',
        'quarantinedelete' => 'quarantinedelete',
    ];

    /**
     * Only let the default admin (the one from SS_DEFAULT_ADMIN_USERNAME in .env) in,
     * not every member with the ADMIN permission. Set to false to let all administrators in.
     */
    private static bool $default_admin_only = true;

    public $showImportForm = false;

    /**
     * Shared by the browser, the file sources admin and the file source records.
     */
    public static function isAllowed($member = null): bool
    {
        if (! static::config()->get('default_admin_only')) {
            return (bool) Permission::check('ADMIN', 'any', $member);
        }

        $member ??= Security::getCurrentUser();

        return $member instanceof Member && DefaultAdminService::isDefaultAdmin($member->Email);
    }

    #[Override]
    public function canView($member = null)
    {
        return static::isAllowed($member);
    }

    #[Override]
    protected function init()
    {
        parent::init();
        Requirements::css('sunnysideup/assets_overview: client/css/assets-overview-admin.css');
        Requirements::javascript('sunnysideup/assets_overview: client/javascript/assets-overview-admin.js');
    }

    #[Override]
    protected function getGridField(): GridField
    {
        if ($this->getModelClass() !== FileDetail::class) {
            return parent::getGridField();
        }

        $gridField = parent::getGridField()->addExtraClass('ao-grid');

        // "admin/files-review/?FileID=123" opens File Review showing just that file (the links in the
        // same-name and look-alike lists use this). Only when it is in the address: the grid's own
        // requests (sorting, paging, filtering) carry their own filter state.
        $fileID = (int) $this->getRequest()->getVar('FileID');
        if ($fileID > 0) {
            $gridField->State->GridFieldFilterHeader->Columns->FileID = (string) $fileID;
        }

        // the issue buttons below the list: "?Issue=unused"
        $issue = $this->getRequest()->getVar('Issue');
        if (is_string($issue) && isset(FileDetail::issues()[$issue])) {
            $gridField->State->GridFieldFilterHeader->Columns->Issue = $issue;
        }

        return $gridField;
    }

    /**
     * A standard GridField: sortable header, the filter header (searchable_fields of FileDetail),
     * paging, and export - with one custom column that expands a row.
     */
    #[Override]
    protected function getGridFieldConfig(): GridFieldConfig
    {
        if ($this->getModelClass() !== FileDetail::class) {
            return parent::getGridFieldConfig();
        }

        $columns = [
            'ThumbCell' => 'Thumbnail',
            'NameCell' => 'Title and path',
            'Folder' => 'Folder',
            'FlagsCell' => 'Flags',
            'SizeCell' => 'Size',
            'UsedCell' => 'Used in',
            'StatusCell' => 'Status',
            'SourceCell' => 'Source',
        ];
        $exportColumns = [
            // text that came from editors or from file names on disk: a leading = + - @ would run as a formula in a spreadsheet
            'Name' => static fn ($value): string => self::csvSafe($value),
            'Title' => static fn ($value): string => self::csvSafe($value),
            'Path' => static fn ($value): string => self::csvSafe($value),
            'Extension' => 'Type',
            'SizeBytes' => 'Size (bytes)',
            'Width' => 'Width',
            'Height' => 'Height',
            'InDatabase' => 'In database',
            'OnDisk' => 'On disk',
            'Status' => 'Status',
            'UsedExport' => 'Used in',
            'SameNameCount' => 'Same name',
            'DuplicateCount' => 'Identical',
            'LooksSameCount' => 'Look-alikes',
            'AvgColor' => 'Colour',
        ];
        $sorting = [
            'NameCell' => 'Name',
            'SizeCell' => 'SizeBytes',
            'UsedCell' => 'UsageCount',
            'StatusCell' => 'Status',
            'SourceCell' => 'Source.Title',
        ];
        // projects can add their own columns (with data they keep on FileDetail)
        $this->extend('updateFileColumns', $columns, $sorting, $exportColumns);
        $export = GridFieldExportButton::create('buttons-before-left')->setExportColumns($exportColumns);

        return GridFieldConfig::create()
            ->addComponent(GridFieldButtonRow::create('before'))
            ->addComponent(GridFieldToolbarHeader::create())
            ->addComponent(GridFieldSortableHeader::create()->setFieldSorting($sorting))
            ->addComponent(GridFieldFilterHeader::create())
            ->addComponent(GridFieldDataColumns::create()->setDisplayFields($columns))
            ->addComponent($export)
            // after the export button, so its buttons sit to the right of it
            ->addComponent(GridFieldFileExpander::create($this->Link()))
            ->addComponent(GridFieldPageCount::create('toolbar-header-right'))
            ->addComponent(GridFieldPaginator::create((int) $this->config()->get('page_size')));
    }

    /**
     * Stop a spreadsheet running a cell as a formula (CSV injection).
     */
    public static function csvSafe(mixed $value): string
    {
        $text = is_object($value) && method_exists($value, 'getValue') ? (string) $value->getValue() : (string) $value;

        return $text !== '' && strpbrk($text[0], "=+-@\t\r") !== false ? "'" . $text : $text;
    }

    /**
     * The expanded part of a row for a file in the database.
     *
     * The endpoints that show or work out things (this one and the dialogs) only answer requests made by
     * this page's JavaScript (X-Requested-With), so another website can not make an administrator's
     * browser trigger them. Downloads are plain links and are not limited like this.
     */
    public function detail(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        $file = $this->fileFromRequest($request);
        if (! $file instanceof File) {
            return $this->notFound();
        }

        return $this->html('Detail', $this->detailData($file));
    }

    /**
     * The expanded part of a row for a file without a draft record: on disk but not in the
     * database, or with a live record only.
     */
    public function diskdetail(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        $row = $this->diskRowFromRequest($request);
        if (! $row instanceof FileDetail) {
            return $this->notFound();
        }

        $isPublic = ! str_starts_with((string) $row->DiskPath, '.protected/');
        $kind = $row->OnDisk ? Preview::kindFor((string) $row->Extension) : '';
        $indexer = FileIndexer::singleton();
        $record = $row->InDatabase ? $indexer->liveRecordFor((string) $row->Path) : null;
        $onDisk = $row->OnDisk ? $this->safeDiskPath((string) $row->DiskPath) : null;
        $original = $row->CopyState ? (string) FileIndexer::originalOfCopy((string) $row->Path) : '';
        $copies = ArrayList::create();
        if (! $row->CopyState) {
            foreach ($indexer->copiesOf((string) $row->Path) as $diskPath) {
                $copies->push(ArrayData::create(['Path' => $diskPath]));
            }
        }

        $info = ArrayList::create();
        foreach ([
            'File name' => $row->Name,
            'Path' => $row->Path,
            'Where on disk' => $row->OnDisk ? $row->DiskPath . ($isPublic ? '' : ' (protected)') : 'Not on disk',
            'Type' => strtoupper((string) $row->Extension) . ' (' . $row->Category . ')',
            'Size' => File::format_size((int) $row->SizeBytes),
            'Width x height' => $row->Width ? $row->Width . ' x ' . $row->Height . ' pixels' : '',
            'Resized copy of' => $original,
            'Created' => $record ? $this->withAgo((string) $record['Created']) : '',
            // with a record there is something to compare with; without one the date is all there is to say
            'File on disk' => $record ? $this->diskDifference($onDisk, (string) ($record['FileHash'] ?? '')) : '',
            'File date on disk' => $record ? '' : $this->fileDate($onDisk),
            'Last changed' => $record ? $this->withAgo((string) $record['LastEdited']) : '',
        ] as $label => $value) {
            if ((string) $value !== '') {
                $info->push(ArrayData::create(['Label' => $label, 'Value' => $value]));
            }
        }

        $identical = ArrayList::create();
        if ($row->ContentHash) {
            foreach (File::get()->filter('FileHash', (string) $row->ContentHash)->limit(20) as $file) {
                $identical->push(ArrayData::create([
                    'Path' => (string) $file->getFilename(),
                    'BrowserLink' => Controller::join_links($this->Link(), '?FileID=' . (int) $file->ID),
                    'IsMissing' => ! FileIndexer::singleton()->isOnDisk($file),
                ]));
            }
        }

        $canRestore = ! $row->InDatabase && $row->OnDisk && ! $row->CopyState
            && RecordRestorer::singleton()->planFor((string) $row->Path)['restore'] !== [];

        return $this->html('DiskDetail', [
            'CanRestore' => $canRestore,
            'ID' => $row->ID,
            'IsLiveOnly' => (bool) $row->InDatabase,
            'IsOnDisk' => (bool) $row->OnDisk,
            'IsLeftoverCopy' => $row->CopyState === FileIndexer::COPY_LEFTOVER,
            'IsOnlyVersion' => $row->CopyState === FileIndexer::COPY_ONLY_VERSION,
            'Copies' => $copies,
            'Identical' => $identical,
            'Name' => $row->Name,
            'Info' => $info,
            'PreviewURL' => $kind === '' ? '' : static::previewLink($row),
            'PreviewKind' => $kind,
            'DownloadLink' => $this->endpointLink('diskdownload') . '?ID=' . $row->ID,
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    public function diskdownload(HTTPRequest $request): HTTPResponse
    {
        $row = $this->diskRowFromRequest($request);
        $absolute = $row instanceof FileDetail ? $this->safeDiskPath((string) $row->DiskPath) : null;
        if ($absolute === null || ! is_readable($absolute)) {
            return $this->notFound();
        }

        return HTTPRequest::send_file((string) file_get_contents($absolute), (string) $row->Name);
    }

    /**
     * A picture, video, sound, PDF or text of a file, also when it is protected or only on disk.
     * The request gives the number of a row in the list, never a path. It only reads.
     */
    public function preview(HTTPRequest $request): HTTPResponse
    {
        $id = (int) $request->getVar('ID');
        $row = $this->canView() && $id > 0 ? FileDetail::get()->byID($id) : null;
        $absolute = $row instanceof FileDetail ? $this->previewPath($row) : null;
        $preview = $absolute === null || ! is_readable($absolute) ? null : Preview::singleton()->forFile($absolute, $request->getVar('size') === 'thumb');
        if ($preview === null) {
            return $this->notFound();
        }

        $response = isset($preview['body'])
            ? HTTPResponse::create($preview['body'])
            : $this->fileResponse($preview['path'], (string) $request->getHeader('Range'));
        if (! $response instanceof HTTPResponse) {
            return $this->notFound();
        }

        HTTPCacheControlMiddleware::singleton()->privateCache(true)->setMaxAge(3600);
        // opened on its own, an SVG or a text file may not run or load anything
        if (str_starts_with($preview['type'], 'image/svg') || str_starts_with($preview['type'], 'text/')) {
            $response->addHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }

        return $response
            ->addHeader('Content-Type', $preview['type'])
            ->addHeader('X-Content-Type-Options', 'nosniff')
            ->addHeader('Content-Disposition', 'inline');
    }

    /**
     * Address of the preview of a row; "v" changes with the file, so the browser does not show an old one.
     */
    public static function previewLink(FileDetail $row, bool $thumb = false): string
    {
        // as for endpointLink: the address of an action has the model in it
        return Controller::join_links(static::singleton()->getLinkForModelClass(FileDetail::class), 'preview')
            . '?ID=' . (int) $row->ID . ($thumb ? '&size=thumb' : '') . '&v=' . (int) $row->SizeBytes . '-' . (int) strtotime((string) $row->LastEdited);
    }

    protected function previewPath(FileDetail $row): ?string
    {
        if (! $row->FileID) {
            return $this->safeDiskPath((string) $row->DiskPath);
        }

        $file = File::get()->byID((int) $row->FileID);
        if (! $file instanceof File || ! $file->canView()) {
            return null;
        }

        $absolute = FileIndexer::singleton()->absolutePathOf((string) $file->getFilename(), (string) $file->getHash());

        return $absolute === null ? null : $this->safeDiskPath(substr($absolute, strlen(ASSETS_PATH) + 1));
    }

    /**
     * A file, or the part of it that was asked for, without holding it in memory.
     */
    protected function fileResponse(string $absolute, string $range): ?HTTPResponse
    {
        $size = (int) filesize($absolute);
        $stream = fopen($absolute, 'rb');
        if ($stream === false) {
            return null;
        }

        $part = Preview::byteRange($range, $size);
        if ($part === null) {
            return HTTPStreamResponse::create($stream, $size)->addHeader('Accept-Ranges', 'bytes');
        }

        [$start, $end] = $part;
        $length = $end - $start + 1;
        if ($end === $size - 1) {
            fseek($stream, $start);
        } else {
            $slice = fopen('php://temp', 'w+b');
            stream_copy_to_stream($stream, $slice, $length, $start);
            fclose($stream);
            rewind($slice);
            $stream = $slice;
        }

        return HTTPStreamResponse::create($stream, $length, 206)
            ->addHeader('Accept-Ranges', 'bytes')
            ->addHeader('Content-Range', 'bytes ' . $start . '-' . $end . '/' . $size);
    }

    /**
     * Put a file that is on disk into the database, as a draft unless
     * AddAndRemoveFromDb.publish_added_files is set.
     */
    public function addtodatabase(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        if (! File::singleton()->canCreate()) {
            return $this->json(['ok' => false, 'message' => 'You are not allowed to add files.'], 403);
        }

        $row = $this->diskRowFromRequest($request, true);
        $absolute = $row instanceof FileDetail ? $this->safeDiskPath((string) $row->DiskPath) : null;
        if ($absolute === null) {
            return $this->json(['ok' => false, 'message' => 'This file is not on disk any more.'], 404);
        }

        // the row may be out of date: never make a second record for a file
        if ($row->CopyState) {
            return $this->json(['ok' => false, 'message' => 'A resized copy can not be added to the database.'], 400);
        }

        if ($row->InDatabase || FileIndexer::singleton()->isRecorded((string) $row->Path)) {
            return $this->json(['ok' => false, 'message' => 'This file is already in the database. Use Update file details.'], 400);
        }

        // the older overview prints progress messages: keep them out of our JSON
        ob_start();
        try {
            $file = Injector::inst()->createWithArgs(AddAndRemoveFromDb::class, [false])
                ->addFileToDb(['AbsolutePath' => $absolute, 'Path' => (string) $row->Path]);
        } finally {
            ob_end_clean();
        }

        if (! $file instanceof File) {
            return $this->json(['ok' => false, 'message' => 'Could not add this file to the database.'], 400);
        }

        $rowID = (int) $row->ID;
        FileIndexer::singleton()->syncFile($file);
        $row->delete();

        return $this->json(['ok' => true, 'message' => $file->isPublished() ? 'Added to the database and published.' : 'Added to the database as a draft.', 'removeDetail' => $rowID, 'fileID' => (int) $file->ID]);
    }

    /**
     * Bring the rows of the next files in the database up to date (new files, status, missing from
     * disk). The browser calls this again and again, passing back `last` as `after`.
     */
    public function syncbatch(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        Environment::increaseTimeLimitTo(120);
        $indexer = FileIndexer::singleton();
        $after = max(0, (int) $request->postVar('after'));
        $last = $indexer->syncDatabaseChunk($after, max(1, (int) $this->config()->get('build_chunk_size')));
        $remaining = $last > 0 ? $indexer->databaseFiles()->filter('ID:GreaterThan', $last)->count() : 0;

        return $this->json(['ok' => true, 'last' => $last, 'remaining' => $remaining]);
    }

    /**
     * Look for files on disk that are not in the database.
     */
    public function scandisk(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        Environment::increaseTimeLimitTo(300);
        $stats = FileIndexer::singleton()->syncDisk();
        FileIndexer::singleton()->removeRowsForDeletedFiles();

        return $this->json(['ok' => true, 'remaining' => 0] + $stats);
    }

    /**
     * Read the next few files that have not been read yet (size, hash, colour). `after` / `last` as
     * for usagebatch, so a file that can not be read is not tried over and over.
     */
    public function scanbatch(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        Environment::increaseTimeLimitTo(120);
        $after = max(0, (int) $request->postVar('after'));
        $todo = FileDetail::get()->filter(['InDatabase' => 1, 'OnDisk' => 1, 'IsScanned' => 0, 'FileID:GreaterThan' => $after]);
        $last = $after;
        foreach ($todo->sort('FileID')->limit(max(1, (int) $this->config()->get('scan_batch_size'))) as $row) {
            $last = (int) $row->FileID;
            $file = $row->File();
            if ($file instanceof File && FileIndexer::singleton()->isReadable($file)) {
                try {
                    FileScanner::singleton()->scan($file, $row);
                } catch (Throwable $throwable) {
                    Injector::inst()->get(LoggerInterface::class)->warning('Reading file #' . $last . ' failed: ' . $throwable->getMessage(), ['exception' => $throwable]);
                }
            }
        }

        $remaining = $last === $after ? 0 : $todo->filter('FileID:GreaterThan', $last)->count();

        return $this->json(['ok' => true, 'last' => $last, 'remaining' => $remaining]);
    }

    /**
     * Look up where the next few files are used. The browser calls this again and again, passing
     * back `last` as `after`, so every file is done once and a file that can not be checked can not
     * make it loop. Without `refresh` only files that have not been checked yet are done; with
     * `refresh=1` every file is checked again.
     */
    public function usagebatch(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        Environment::increaseTimeLimitTo(120);
        $after = max(0, (int) $request->postVar('after'));
        $refresh = (bool) $request->postVar('refresh');
        $todo = FileDetail::get()->filter(['InDatabase' => 1, 'FileID:GreaterThan' => $after]);
        if (! $refresh) {
            $todo = $todo->where('"' . FileDetail::config()->get('table_name') . '"."UsageChecked" IS NULL');
        }

        $ids = array_map('intval', $todo->sort('FileID')->limit(max(1, (int) $this->config()->get('usage_batch_size')))->column('FileID'));
        $files = $ids === [] ? [] : File::get()->filter('ID', $ids)->toArray();
        $files === [] || UsageFinder::singleton()->forFiles($files, $refresh);

        $last = $ids === [] ? $after : max($ids);
        $remaining = $ids === [] ? 0 : $todo->filter('FileID:GreaterThan', $last)->count();

        return $this->json(['ok' => true, 'done' => count($files), 'last' => $last, 'remaining' => $remaining]);
    }

    /**
     * The last step of "Update file details": counts that compare every file with every other.
     */
    public function finishupdate(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        Environment::increaseTimeLimitTo(300);
        SimilarFinder::reset();
        FileIndexer::singleton()->updateNameAndDuplicateCounts();
        FileIndexer::singleton()->updateLookalikeCounts();
        FileDetail::mark_updated();

        return $this->json(['ok' => true, 'remaining' => 0]);
    }

    /**
     * Throw away everything worked out about the files, so the next update starts from scratch.
     */
    public function cleardetails(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        FileDetail::clear_all();
        SimilarFinder::reset();

        return $this->json(['ok' => true]);
    }

    protected function diskRowFromRequest(HTTPRequest $request, bool $post = false): ?FileDetail
    {
        if (! $this->canView()) {
            return null;
        }

        $id = (int) ($post ? $request->postVar('ID') : $request->getVar('ID'));
        $row = $id > 0 ? FileDetail::get()->byID($id) : null;

        return $row instanceof FileDetail && ! $row->FileID ? $row : null;
    }

    /**
     * The absolute path of a file under the assets folder, or null if it is not a file there
     * (guards against paths that climb out of the assets folder).
     */
    protected function safeDiskPath(string $diskPath): ?string
    {
        $assets = realpath(ASSETS_PATH);
        $absolute = $diskPath !== '' ? realpath(ASSETS_PATH . '/' . $diskPath) : false;
        if ($assets === false || $absolute === false || ! is_file($absolute) || ! str_starts_with($absolute, $assets . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $absolute;
    }

    /**
     * @return array<string, mixed> what the expanded part shows about the file itself
     */
    protected function fileSummary(File $file, ?FileDetail $detail): array
    {
        return [
            'File' => $file,
            'ID' => $file->ID,
            'Name' => $file->Name,
            'AvgColor' => $detail instanceof FileDetail ? (string) $detail->AvgColor : '',
        ];
    }

    /**
     * Rescan the file (size, hash, colour) and look up its usage again.
     */
    public function refresh(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return HTTPResponse::create('Please reload the page and try again (security token).', 400);
        }

        $file = $this->fileFromRequest($request, true);
        if (! $file instanceof File) {
            return $this->notFound();
        }

        FileScanner::singleton()->scan($file);
        UsageFinder::singleton()->forFiles([$file], true);
        SimilarFinder::reset();

        return $this->html('Detail', $this->detailData($file));
    }

    /**
     * Send the file to the browser, so it can be kept before deleting.
     */
    public function download(HTTPRequest $request): HTTPResponse
    {
        $file = $this->fileFromRequest($request);
        if (! $file instanceof File || ! FileIndexer::singleton()->isReadable($file)) {
            return $this->notFound();
        }

        try {
            return HTTPRequest::send_file((string) $file->getString(), (string) $file->Name, (string) $file->getMimeType());
        } catch (FilesystemException) {
            return $this->notFound();
        }
    }

    public function confirmdelete(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        $file = $this->fileFromRequest($request);
        if (! $file instanceof File) {
            return $this->notFound();
        }

        $usage = UsageFinder::singleton()->forFiles([$file], true)[(int) $file->ID];

        return $this->html('Delete', [
            'File' => $file,
            'ID' => $file->ID,
            'Name' => $file->Name,
            'CanDelete' => $file->canDelete(),
            'UsageCount' => $usage['count'],
            'Usage' => $this->usageList($usage['items']),
            'DownloadLink' => $this->actionLink('download', (int) $file->ID),
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    public function deletefile(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        $file = $this->fileFromRequest($request, true);
        if (! $file instanceof File || ! $file->canDelete()) {
            return $this->json(['ok' => false, 'message' => 'You can not delete this file.'], 403);
        }

        $usage = UsageFinder::singleton()->forFiles([$file], true)[(int) $file->ID];
        if ($usage['count'] > 0 && ! $request->postVar('Confirmed')) {
            return $this->json(['ok' => false, 'message' => 'This file is in use. Please tick the box to confirm.'], 400);
        }

        $name = (string) $file->Name;
        $id = (int) $file->ID;
        $file->hasMethod('doArchive') ? $file->doArchive() : $file->delete();
        FileDetail::forget($id);

        return $this->json(['ok' => true, 'message' => 'Deleted ' . $name . '.', 'id' => $id]);
    }

    /**
     * Pick which file to merge into.
     */
    public function mergeform(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        $file = $this->fileFromRequest($request);
        if (! $file instanceof File) {
            return $this->notFound();
        }

        FileScanner::singleton()->ensure($file);
        $looksSameMatches = SimilarFinder::singleton()->looksSame($file);
        $candidates = ArrayList::create();
        foreach (SimilarFinder::singleton()->sameName($file) as $other) {
            $match = $looksSameMatches[(int) $other->ID] ?? null;
            unset($looksSameMatches[(int) $other->ID]);
            $candidates->push($this->miniFile($other, $match ? 'Same name, and ' . lcfirst($this->lookReason($match)) : 'Same name', $file));
        }

        foreach ($looksSameMatches as $match) {
            $candidates->push($this->miniFile($match['file'], $this->lookReason($match), $file));
        }

        return $this->html('Merge', [
            'File' => $file,
            'ID' => $file->ID,
            'Name' => $file->Name,
            'Candidates' => $candidates,
            'PlanLink' => $this->endpointLink('mergeplan'),
        ]);
    }

    /**
     * The dialog to pick another folder for a file.
     */
    public function moveform(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        $file = $this->fileFromRequest($request);
        if (! $file instanceof File) {
            return $this->notFound();
        }

        return $this->html('Move', [
            'File' => $file,
            'ID' => $file->ID,
            'Name' => $file->Name,
            'CanEdit' => $file->canEdit(),
            'CurrentFolder' => $this->folderOf($file),
            'IsPublished' => $file->isPublished(),
            'IsModified' => $file->isPublished() && $file->isModifiedOnDraft(),
            'PathLinkCount' => $this->countPathLinkOwners($file),
            'FoldersLink' => $this->endpointLink('folders'),
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    /**
     * Folders whose path contains the search text (for the "move" dialog), as JSON.
     */
    public function folders(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        if (! $this->canView()) {
            return $this->notFound();
        }

        $term = trim(mb_substr((string) $request->getVar('q'), 0, 100), " \t\n\r\0\x0B/");
        $found = [];
        if ($term !== '') {
            // a folder's path is worked out from its parents (it is not stored), so look for the last
            // part of what was typed in the folder names, then check the whole path
            $lastPart = (string) substr($term, (int) strrpos('/' . $term, '/'));
            foreach (Folder::get()->filter('Name:PartialMatch', $lastPart)->limit(300) as $folder) {
                $path = trim((string) $folder->getFilename(), '/');
                if (stripos($path, $term) !== false && $folder->canView()) {
                    $found[$path] = ['id' => (int) $folder->ID, 'path' => $path];
                }
            }

            ksort($found, SORT_NATURAL | SORT_FLAG_CASE);
            $found = array_slice(array_values($found), 0, 30);
        }

        return $this->json(['ok' => true, 'folders' => $found]);
    }

    /**
     * Move a file to another folder (or to the top level when FolderID is 0).
     *
     * A published file is moved and published (see FilePublisher), and links in text that use its
     * path are changed to the new path. A file that was never published stays a draft.
     */
    public function movefile(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        $file = $this->fileFromRequest($request, true);
        if (! $file instanceof File || ! $file->canEdit()) {
            return $this->json(['ok' => false, 'message' => 'You can not change this file.'], 403);
        }

        $folderID = (int) $request->postVar('FolderID');
        $folder = $folderID > 0 ? Folder::get()->byID($folderID) : null;
        if ($folderID > 0 && (! $folder instanceof Folder || ! $folder->canEdit())) {
            return $this->json(['ok' => false, 'message' => 'Please pick a folder you can add files to.'], 400);
        }

        if ((int) $file->ParentID === $folderID) {
            return $this->json(['ok' => false, 'message' => 'The file is in that folder already.'], 400);
        }

        if (File::get()->filter(['ParentID' => $folderID, 'Name' => $file->Name])->exclude('ID', $file->ID)->exists()) {
            return $this->json(['ok' => false, 'message' => 'A file called ' . $file->Name . ' is already in that folder. Merge the two files, or rename one first.'], 400);
        }

        try {
            $file->ParentID = $folderID;
            $updated = FilePublisher::singleton()->saveAndPublish($file);
        } catch (Throwable $throwable) {
            Injector::inst()->get(LoggerInterface::class)->error('Moving a file failed: ' . $throwable->getMessage(), ['exception' => $throwable]);

            return $this->json(['ok' => false, 'message' => 'The file could not be moved. The details are in the error log.'], 500);
        }

        FileDetail::invalidate((int) $file->ID, false);
        FileIndexer::singleton()->syncFile($file);
        $message = 'Moved ' . $file->Name . ' to ' . ($folder instanceof Folder ? trim((string) $folder->getFilename(), '/') : 'the top level') . '.';
        $message .= $updated === [] ? '' : ' Updated ' . count($updated) . ' place(s) that linked to the old path.';
        $message .= $file->isPublished() ? '' : ' It is not published, so it is still a draft.';

        return $this->json(['ok' => true, 'message' => $message, 'fileID' => (int) $file->ID]);
    }

    /**
     * Number of records with text that links to the file by its path.
     */
    protected function countPathLinkOwners(File $file): int
    {
        $owners = [];
        $hitsPerPath = $file->isPublished() ? FilePublisher::singleton()->pathLinksBeforeChange($file, true) : [];
        foreach ($hitsPerPath as $hits) {
            foreach ($hits as $hit) {
                $owners[$hit['class'] . '#' . $hit['id']] = true;
            }
        }

        return count($owners);
    }

    /**
     * Dry run: what would a merge change?
     */
    public function mergeplan(HTTPRequest $request): HTTPResponse
    {
        if (! $request->isAjax()) {
            return $this->notFound();
        }

        [$remove, $keep] = $this->requestedMergePair($request);
        if (! $remove instanceof File || ! $keep instanceof File) {
            return $this->html('MergePlan', ['Problems' => ArrayList::create([ArrayData::create(['Text' => 'Please pick a file to merge with.'])]), 'CanMerge' => false]);
        }

        $plan = FileMerger::singleton()->plan($remove, $keep);

        return $this->html('MergePlan', $this->planData($plan, $remove, $keep));
    }

    public function mergefiles(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        [$remove, $keep] = $this->requestedMergePair($request, true);
        if (! $remove instanceof File || ! $keep instanceof File || ! $request->postVar('Confirmed')) {
            return $this->json(['ok' => false, 'message' => 'Please pick two files and tick the box to confirm.'], 400);
        }

        $result = FileMerger::singleton()->merge($remove, $keep);
        SimilarFinder::reset();
        $ok = $result['problems'] === [] && $result['deleted'];

        return $this->json([
            'ok' => $ok,
            'message' => $ok ? 'Merged ' . $remove->Name . ' into ' . $keep->Name . '.' : implode(' ', $result['problems']),
            'log' => $result['log'],
            'id' => (int) $remove->ID,
            'removed' => $result['deleted'],
        ], $ok ? 200 : 400);
    }

    public function setsource(HTTPRequest $request): HTTPResponse
    {
        if (! $this->postIsAllowed($request)) {
            return $this->json(['ok' => false, 'message' => 'Please reload the page and try again (security token).'], 400);
        }

        $file = $this->fileFromRequest($request, true);
        $sourceID = (int) $request->postVar('SourceID');
        if (! $file instanceof File || ! $file->canEdit() || ($sourceID > 0 && ! FileSource::get()->byID($sourceID))) {
            return $this->json(['ok' => false, 'message' => 'You can not change this file.'], 403);
        }

        FilePublisher::singleton()->writeColumns($file, ['SourceID' => $sourceID]);

        return $this->json(['ok' => true, 'message' => 'Source saved.', 'cells' => $this->rowCells((int) $file->ID)]);
    }

    /**
     * The cells of a row in the list that can change when a setting is saved, so the list can show
     * them without reloading.
     *
     * @return array<string, string> column => HTML
     */
    public function rowCells(int $fileID): array
    {
        $row = FileDetail::get()->filter('FileID', $fileID)->setUseCache(false)->first();

        return $row instanceof FileDetail ? [
            'FlagsCell' => (string) $row->getFlagsCell()->getValue(),
            'StatusCell' => (string) $row->getStatusCell()->getValue(),
        ] : [];
    }

    /**
     * @return array<string, mixed> for the expanded part of a row
     */
    protected function detailData(File $file): array
    {
        $detail = FileScanner::singleton()->ensure($file);
        $usage = UsageFinder::singleton()->forFiles([$file])[(int) $file->ID];

        // a file with the same name that also looks the same (or is identical) is listed once, under the
        // same name, with that said in its note, so it is clear at a glance that it is the same file
        $looksSameMatches = SimilarFinder::singleton()->looksSame($file);
        $sameName = ArrayList::create();
        foreach (SimilarFinder::singleton()->sameName($file) as $other) {
            $match = $looksSameMatches[(int) $other->ID] ?? null;
            unset($looksSameMatches[(int) $other->ID]);
            $sameName->push($this->miniFile($other, $match ? 'Same name, and ' . lcfirst($this->lookReason($match)) : '', $file));
        }

        $looksSame = ArrayList::create();
        foreach ($looksSameMatches as $match) {
            $looksSame->push($this->miniFile($match['file'], $this->lookReason($match), $file));
        }

        return $this->fileSummary($file, $detail) + [
            'Info' => $this->infoList($file, $detail),
            'Usage' => $this->usageList($usage['items']),
            'UsageCount' => $usage['count'],
            'UsageChecked' => $usage['checked'],
            'OnlyInOrphans' => $detail instanceof FileDetail && $detail->OnlyInOrphans,
            'DraftChanges' => $this->draftChanges($file),
            'SameName' => $sameName,
            'LooksSame' => $looksSame,
            'HasImageHash' => $detail instanceof FileDetail && $detail->ImageHash,
            'CanEdit' => $file->canEdit(),
            'CanDelete' => $file->canDelete(),
            'HasPathLinks' => (bool) array_filter($usage['items'], static fn (array $item): bool => str_contains(implode(' ', $item['via']), '(hard-coded link)')),
            'EditLink' => AssetAdmin::singleton()->getFileEditLink($file),
            // the short address, as people pass it on
            'ReviewLink' => Controller::join_links(AdminRootController::admin_url(), (string) $this->config()->get('url_segment'), '?FileID=' . (int) $file->ID),
            'PublicLink' => $this->publicLink($file),
            'DownloadLink' => $this->actionLink('download', (int) $file->ID),
        ] + $this->previewData($file, $detail) + [
            'SecurityID' => SecurityToken::inst()->getValue(),
        ];
    }

    /**
     * The address of the file on the website, or an empty string when a visitor can not open it.
     */
    protected function publicLink(File $file): string
    {
        $live = Versioned::get_by_stage(File::class, Versioned::LIVE)->byID((int) $file->ID);

        try {
            // false: asking for the address must never give this session access to a protected file
            return $live instanceof File && $live->getVisibility() === AssetStore::VISIBILITY_PUBLIC ? (string) $live->getURL(false) : '';
        } catch (FilesystemException) {
            return '';
        }
    }

    /**
     * @return ArrayList<ArrayData>
     */
    protected function infoList(File $file, ?FileDetail $detail): ArrayList
    {
        // the source is not shown here: it is set in the main list
        $info = [
            'File ID' => (int) $file->ID,
            'Title' => (string) $file->Title,
            'Path' => $this->pathWithBoldName($file),
            'Type' => strtoupper((string) $file->getExtension()) . ' (' . $file->appCategory() . ')',
            'Size' => FileIndexer::singleton()->isReadable($file) ? File::format_size((int) $file->getAbsoluteSize()) : (FileIndexer::singleton()->isOnDisk($file) ? 'can not be read' : 'missing from disk'),
            'Width x height' => $detail instanceof FileDetail && $detail->Width ? $detail->Width . ' x ' . $detail->Height . ' pixels' : '',
            'Status' => $this->statusBadge($file),
            'Who can view it' => ViewAccess::singleton()->describe($file),
            'File on disk' => $this->diskDifference(
                FileIndexer::singleton()->absolutePathOf((string) $file->getFilename(), (string) $file->getHash()),
                (string) $file->getHash()
            ),
            'Created' => $this->withAgo((string) $file->Created),
            'Last changed' => $this->withAgo((string) $file->LastEdited),
            'Scanned' => $detail instanceof FileDetail && $detail->Scanned ? $this->withAgo((string) $detail->Scanned) : 'Not scanned yet',
        ];
        // projects can add their own lines (label => value)
        $this->extend('updateFileInfo', $info, $file);
        $list = ArrayList::create();
        foreach ($info as $label => $value) {
            if ((string) $value !== '') {
                $list->push(ArrayData::create(['Label' => $label, 'Value' => $value]));
            }
        }

        return $list;
    }

    /**
     * A warning when the content on disk is not what the record was made for, otherwise nothing.
     * A different date alone means little: copying or restoring the assets folder changes it.
     */
    protected function diskDifference(?string $absolute, string $recordHash): ?DBField
    {
        if ($absolute === null || $recordHash === '' || ! is_readable($absolute) || sha1_file($absolute) === $recordHash) {
            return null;
        }

        return DBField::create_field(
            'HTMLFragment',
            '<mark class="ao-diff">Differs from the record: the content is not the same</mark><br>File date on disk: '
            . Convert::raw2xml($this->fileDate($absolute))
        );
    }

    /**
     * When the file on disk was last written, or an empty string when that is not known.
     */
    protected function fileDate(?string $absolute): string
    {
        $time = $absolute === null ? false : @filemtime($absolute);

        return $time === false ? '' : $this->withAgo(date('Y-m-d H:i:s', $time));
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return ArrayList<ArrayData>
     */
    protected function usageList(array $items): ArrayList
    {
        $list = ArrayList::create();
        foreach ($items as $item) {
            $stage = $item['draft'] && $item['live'] ? 'draft and live' : ($item['live'] ? 'live only' : 'draft only');
            $page = $item['page'] ?? null;
            $list->push(ArrayData::create([
                'Orphan' => ! empty($item['orphan']),
                'Type' => $item['type'],
                'RecordID' => $item['id'] ?? '',
                'Title' => $item['title'] ?: '(no title)',
                'Link' => $item['link'],
                'Via' => implode(', ', $item['via']),
                'Stage' => $stage,
                'PageTitle' => $page ? $page['title'] : '',
                'PageLink' => $page ? $page['link'] : '',
            ]));
        }

        return $list;
    }

    /**
     * A file, in short, for the lists of same-name and similar files.
     *
     * @param File|null $compareTo the file this one is compared with: the folder and file name are then
     *                             shown with the parts that differ from that file marked
     */
    protected function miniFile(File $file, string $reason, ?File $compareTo = null): ArrayData
    {
        $detail = FileDetail::get_for_file((int) $file->ID);
        $folder = dirname((string) $file->getFilename());
        [$folderPart, $namePart] = $this->folderAndName($file);
        $folderHtml = Convert::raw2xml($folderPart);
        $nameHtml = Convert::raw2xml($namePart);
        $differs = '';
        if ($compareTo instanceof File) {
            [$otherFolder, $otherName] = $this->folderAndName($compareTo);
            $folderHtml = $this->markedDifference($otherFolder, $folderPart, '(top level, no folder)');
            $nameHtml = $this->markedDifference($otherName, $namePart);
            $differs = match (true) {
                $otherFolder !== $folderPart && $otherName !== $namePart => 'Different folder and different file name',
                $otherFolder !== $folderPart => 'Different folder, same file name',
                $otherName !== $namePart => 'Same folder, different file name',
                default => 'Same folder and file name',
            };
        }

        return ArrayData::create([
            'File' => $file,
            'ID' => $file->ID,
            'Name' => $file->Name,
            'FolderHTML' => DBField::create_field('HTMLFragment', $folderHtml),
            'NameHTML' => DBField::create_field('HTMLFragment', $nameHtml),
            'DiffText' => $differs,
            'FolderPath' => $folder === '.' ? '(top level)' : $folder,
            'SizeHuman' => FileIndexer::singleton()->isReadable($file) ? File::format_size((int) $file->getAbsoluteSize()) : (FileIndexer::singleton()->isOnDisk($file) ? 'can not be read' : 'missing'),
            'Dimensions' => $detail instanceof FileDetail && $detail->Width ? $detail->Width . ' x ' . $detail->Height : '',
            'UsageText' => match (true) {
                ! $detail instanceof FileDetail || ! $detail->UsageChecked => 'usage not checked',
                (bool) $detail->OnlyInOrphans => 'not in use',
                default => 'used ' . $detail->UsageCount . 'x',
            },
            'Reason' => $reason,
            'Status' => $this->statusBadge($file),
            'Thumb' => $detail instanceof FileDetail ? $detail->getThumbCell() : $file->CMSThumbnail(),
            'BrowserLink' => Controller::join_links($this->Link(), '?FileID=' . (int) $file->ID),
        ] + $this->previewData($file, $detail));
    }

    /**
     * @return array{PreviewURL: string, PreviewKind: string}
     */
    protected function previewData(File $file, ?FileDetail $detail): array
    {
        $kind = $detail instanceof FileDetail && FileIndexer::singleton()->isReadable($file) ? Preview::kindFor((string) $file->getExtension()) : '';

        return ['PreviewURL' => $kind === '' ? '' : static::previewLink($detail), 'PreviewKind' => $kind];
    }

    /**
     * @param array{file: File, distance: int, identical: bool} $match from SimilarFinder::looksSame()
     */
    protected function lookReason(array $match): string
    {
        return $match['identical'] ? 'Identical file' : 'Looks the same (difference ' . $match['distance'] . ' of 64)';
    }

    /**
     * @return array{0: string, 1: string} the folder ("Brochures/Old/", empty at the top level) and the file name
     */
    protected function folderAndName(File $file): array
    {
        $path = trim((string) $file->getFilename(), '/');

        return [dirname($path) === '.' ? '' : dirname($path) . '/', basename($path)];
    }

    /**
     * $theirs as safe HTML, with the part that differs from $mine marked. Only the middle is marked: what
     * the two have in common at the start and at the end is left alone, so "Star-reviews/a.jpg" next to
     * "Star-ratings/a.jpg" marks "ratings" and nothing else. When text is missing compared with $mine, a
     * narrow marker shows where.
     *
     * @param string $ifEmpty what to show when $theirs is empty (e.g. no folder)
     */
    protected function markedDifference(string $mine, string $theirs, string $ifEmpty = ''): string
    {
        if ($theirs === '') {
            $label = '<em>' . Convert::raw2xml($ifEmpty) . '</em>';

            return $mine === '' ? $label : '<mark class="ao-diff">' . $label . '</mark>';
        }

        if ($mine === $theirs) {
            return Convert::raw2xml($theirs);
        }

        $a = mb_str_split($mine);
        $b = mb_str_split($theirs);
        $max = min(count($a), count($b));
        $start = 0;
        while ($start < $max && $a[$start] === $b[$start]) {
            ++$start;
        }

        $end = 0;
        while ($end < $max - $start && $a[count($a) - 1 - $end] === $b[count($b) - 1 - $end]) {
            ++$end;
        }

        $middle = implode('', array_slice($b, $start, count($b) - $start - $end));

        return Convert::raw2xml(implode('', array_slice($b, 0, $start)))
            . ($middle === ''
                ? '<mark class="ao-diff ao-diff--gap" title="Text that this file has is missing here"></mark>'
                : '<mark class="ao-diff">' . Convert::raw2xml($middle) . '</mark>')
            . Convert::raw2xml(implode('', array_slice($b, count($b) - $end)));
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    protected function planData(array $plan, File $remove, File $keep): array
    {
        $texts = static function (array $strings): ArrayList {
            $list = ArrayList::create();
            foreach ($strings as $string) {
                $list->push(ArrayData::create(['Text' => $string]));
            }

            return $list;
        };

        return [
            'Remove' => $this->miniFile($remove, ''),
            'Keep' => $this->miniFile($keep, ''),
            'Problems' => $texts($plan['problems']),
            'Warnings' => $texts($plan['warnings']),
            'Changes' => $this->usageList($plan['changes']),
            'ChangeCount' => count($plan['changes']),
            'CanMerge' => $plan['problems'] === [],
            'RemoveID' => $remove->ID,
            'KeepID' => $keep->ID,
            'DownloadLink' => $this->actionLink('download', (int) $remove->ID),
            'SecurityID' => SecurityToken::inst()->getValue(),
        ];
    }

    /**
     * @return array{0: ?File, 1: ?File} file to remove, file to keep
     */
    protected function requestedMergePair(HTTPRequest $request, bool $post = false): array
    {
        $get = static fn (string $key): int => (int) ($post ? $request->postVar($key) : $request->getVar($key));
        if (! $this->canView()) {
            return [null, null];
        }

        $remove = $get('RemoveID') > 0 ? File::get()->byID($get('RemoveID')) : null;
        $keep = $get('KeepID') > 0 ? File::get()->byID($get('KeepID')) : null;

        return [$remove, $keep];
    }

    protected function fileFromRequest(HTTPRequest $request, bool $post = false): ?File
    {
        if (! $this->canView()) {
            return null;
        }

        $id = (int) ($post ? $request->postVar('ID') : $request->getVar('ID'));
        $file = $id > 0 ? File::get()->byID($id) : null;
        if (! $file instanceof File || $file instanceof Folder || ! $file->canView()) {
            return null;
        }

        return $file;
    }

    protected function postIsAllowed(HTTPRequest $request): bool
    {
        return $this->canView() && $request->isPOST() && SecurityToken::inst()->checkRequest($request);
    }

    protected function actionLink(string $action, int $id): string
    {
        return $this->endpointLink($action) . '?ID=' . $id;
    }

    /**
     * Address of one of our actions. Not Link($action): ModelAdmin only adds the model to the address
     * when there is no action, and without it the action is read as the model (a server error).
     */
    protected function endpointLink(string $action): string
    {
        return Controller::join_links($this->Link(), $action);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function html(string $template, array $data): HTTPResponse
    {
        $body = (string) $this->customise($data)->renderWith(self::class . '_' . $template);

        return HTTPResponse::create($body)->addHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function json(array $data, int $status = 200): HTTPResponse
    {
        try {
            $body = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $body = '{"ok":false,"message":"Unexpected error."}';
        }

        return HTTPResponse::create($body, $status)->addHeader('Content-Type', 'application/json');
    }

    protected function notFound(): HTTPResponse
    {
        return HTTPResponse::create('Not found', 404)->addHeader('Content-Type', 'text/plain');
    }

    /**
     * The folder as plain text and the file name in bold: "Folder/Sub/<strong>name.jpg</strong>".
     */
    protected function pathWithBoldName(File $file): DBField
    {
        $path = trim((string) $file->getFilename(), '/');
        $folder = dirname($path) === '.' ? '' : dirname($path) . '/';

        return DBField::create_field('HTMLFragment', Convert::raw2xml($folder) . '<strong>' . Convert::raw2xml(basename($path)) . '</strong>');
    }

    /**
     * "2026-12-20 10:30:00 (3 days ago)"
     */
    protected function withAgo(string $dateTime): string
    {
        if ($dateTime === '') {
            return '';
        }

        return $dateTime . ' (' . DBDatetime::create_field('Datetime', $dateTime)->Ago() . ')';
    }

    /**
     * What is different between the draft and the published version of a file, in plain words.
     * Files get "unpublished changes" when anything about them is saved but not published, most
     * often when a file is moved to another folder or renamed in the Files section.
     *
     * @param bool $brief for lists of many files: keep the "nothing differs" line short
     *
     * @return ArrayList<ArrayData> one line per change; empty when there are no unpublished changes
     */
    protected function draftChanges(File $file, bool $brief = false): ArrayList
    {
        $lines = ArrayList::create();
        if (! $file->isPublished() || ! $file->isModifiedOnDraft()) {
            return $lines;
        }

        $add = static function (string $text) use ($lines): void {
            $lines->push(ArrayData::create(['Text' => $text]));
        };
        $live = Versioned::get_by_stage(File::class, Versioned::LIVE)->byID((int) $file->ID);
        if (! $live instanceof File) {
            $add('The published version could not be loaded to compare.');

            return $lines;
        }

        $liveFolder = $this->folderOf($live);
        $draftFolder = $this->folderOf($file);
        if ((int) $live->ParentID !== (int) $file->ParentID) {
            $add('Moved to another folder: published in "' . $liveFolder . '", draft is in "' . $draftFolder . '". The live site keeps using the published location (' . $live->getFilename() . ') until the file is published.');
        } elseif ($liveFolder !== $draftFolder) {
            $add('The folder it is in was renamed or moved: published path "' . $live->getFilename() . '", draft path "' . $file->getFilename() . '". The live site keeps using the published path until the file is published.');
        }

        if ((string) $live->Name !== (string) $file->Name) {
            $add('Renamed: published as "' . $live->Name . '", draft is "' . $file->Name . '".');
        }

        if ((string) $live->Title !== (string) $file->Title) {
            $add('Title changed: published as "' . $live->Title . '", draft is "' . $file->Title . '".');
        }

        if ((string) $live->getHash() !== (string) $file->getHash()) {
            $add('The file itself has been replaced with a different one.');
        }

        if ((int) $live->ShowInSearch !== (int) $file->ShowInSearch) {
            $add('"Show in search" changed.');
        }

        if ($live->CanViewType !== $file->CanViewType || $live->CanEditType !== $file->CanEditType) {
            $add('Who can view or edit it changed.');
        }

        if ($lines->count() === 0) {
            $add($brief
                ? 'Saved again, but nothing you can see has changed.'
                : 'The file was saved again as a draft with nothing different in the name, title, folder, file or permissions that we compare. It only has a newer draft version than the published one (for example after a save or a move that was undone).');
        }

        return $lines;
    }

    /**
     * The folder as that version of the file records it (its own file path), not as the folder
     * is now.
     */
    protected function folderOf(File $file): string
    {
        $folder = dirname(trim((string) $file->getFilename(), '/'));

        return $folder === '.' ? 'top level' : $folder;
    }

    /**
     * The publish status as the CMS pill ("Draft", "Modified", "Published").
     */
    protected function statusBadge(File $file): DBField
    {
        return DBField::create_field('HTMLFragment', FileDetail::status_badge(FileIndexer::singleton()->statusOf($file)));
    }
}
