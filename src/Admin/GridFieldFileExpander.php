<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Admin;

use SilverStripe\Core\Convert;
use SilverStripe\Forms\GridField\AbstractGridFieldComponent;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridField_ColumnProvider;
use SilverStripe\Forms\GridField\GridField_HTMLProvider;
use SilverStripe\Security\SecurityToken;
use Sunnysideup\AssetsOverview\Api\FileIndexer;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Two small things for the file browser GridField:
 *
 *  - a first column with a button that expands the row (the details are loaded by the
 *    browser's JavaScript from the admin's detail endpoints)
 *  - a bar above the list with one "Update file details" button, which does all the work
 *    (every file in the list, files only on disk, reading files, usage), a few files at a time
 */
class GridFieldFileExpander extends AbstractGridFieldComponent implements GridField_ColumnProvider, GridField_HTMLProvider
{
    /**
     * @param string $adminLink link of the admin (the endpoints are below it)
     */
    public function __construct(
        private readonly string $adminLink
    ) {
    }

    public function augmentColumns($gridField, &$columns): void
    {
        array_unshift($columns, 'AOExpand');
    }

    public function getColumnsHandled($gridField): array
    {
        return ['AOExpand'];
    }

    public function getColumnContent($gridField, $record, $columnName): string
    {
        /** @var FileDetail $record */
        return '<button type="button" class="ao-expand font-icon-right-open-big" aria-expanded="false" aria-label="Show details"'
            . ' data-ao-file="' . (int) $record->FileID . '" data-ao-detail="' . (int) $record->ID . '"></button>';
    }

    public function getColumnAttributes($gridField, $record, $columnName): array
    {
        return ['class' => 'ao-expand-cell'];
    }

    public function getColumnMetadata($gridField, $columnName): array
    {
        return ['title' => ''];
    }

    public function getHTMLFragments($gridField): array
    {
        return ['before' => $this->bar()];
    }

    protected function bar(): string
    {
        $indexer = FileIndexer::singleton();
        $table = (string) FileDetail::config()->get('table_name');
        $incomplete = $indexer->filesWithoutRow()->count() + FileDetail::get()
            ->filter(['InDatabase' => 1, 'FileID:GreaterThan' => 0])
            ->where('("' . $table . '"."UsageChecked" IS NULL OR ("' . $table . '"."OnDisk" = 1 AND "' . $table . '"."IsScanned" = 0))')
            ->count();
        $unchecked = $indexer->filesWithoutRow()->count() + FileDetail::get()
            ->filter(['InDatabase' => 1, 'FileID:GreaterThan' => 0])
            ->where('"' . $table . '"."UsageChecked" IS NULL')
            ->count();

        // when every file has been checked, the button checks them all again (pages change)
        $message = '<button type="button" class="btn btn-outline-secondary btn-sm" data-ao-update' . ($unchecked > 0 ? '' : ' data-ao-recheck="1"') . ' '
            . 'title="Finds new, changed and missing files, and where files are used. Keep this page open until it says it is done.">Update file details</button>';
        if ($incomplete > 0) {
            $message = '<span>' . $incomplete . ' files still need their details worked out, so some filters and counts are incomplete.</span> ' . $message;
        }

        return '<div class="ao" data-ao-url="' . Convert::raw2att(rtrim($this->adminLink, '/')) . '" data-ao-token="' . Convert::raw2att(SecurityToken::inst()->getValue()) . '">'
            . '<div class="ao-bar"><span class="ao-bar__scan">' . $message . '</span><span class="ao-bar__progress" data-ao-progress aria-live="polite"></span></div></div>';
    }
}
