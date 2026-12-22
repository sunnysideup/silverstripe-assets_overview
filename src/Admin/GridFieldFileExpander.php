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
 *  - a bar above the list with the state of the list (is every file in it, has it been read,
 *    has its usage been looked up?), and the buttons to fix that, a few files at a time
 *  - the "look for files on disk" button, next to the Export button, looking the same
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
        return [
            'before' => $this->bar(),
            // same fragment and classes as the Export to CSV button
            'buttons-before-left' => '<button type="button" class="btn btn-secondary font-icon-search ao-diskbutton" data-ao-batch="scandisk" data-ao-batch-text="" '
                . 'title="Looks at the assets folder for files that have no database record (ignores resized copies and old versions)">Look for files on disk that are not in the database</button>',
        ];
    }

    protected function bar(): string
    {
        $indexer = FileIndexer::singleton();
        $withoutRow = $indexer->filesWithoutRow()->count();
        $unread = FileDetail::get()->filter(['InDatabase' => 1, 'OnDisk' => 1, 'IsScanned' => 0])->count();
        $table = (string) FileDetail::config()->get('table_name');
        $unchecked = FileDetail::get()->filter(['InDatabase' => 1, 'FileID:GreaterThan' => 0])->where('"' . $table . '"."UsageChecked" IS NULL')->count();
        $message = [];

        if ($withoutRow > 0) {
            $message[] = '<span>' . $withoutRow . ' files are not in this list yet.</span> '
                . '<button type="button" class="btn btn-outline-secondary btn-sm" data-ao-batch="buildlist" data-ao-batch-text="files still to add">Add them now</button>';
        }

        if ($unread > 0) {
            $message[] = '<span>' . $unread . ' files have not been read yet (size, colour, look-alikes).</span> '
                . '<button type="button" class="btn btn-outline-secondary btn-sm" data-ao-batch="scanbatch" data-ao-batch-text="files still to read">Read them now</button>';
        }

        if ($unchecked > 0) {
            $message[] = '<span>' . $unchecked . ' files have not been checked for where they are used yet, so the "used" filter is incomplete.</span> '
                . '<button type="button" class="btn btn-outline-secondary btn-sm" data-ao-batch="usagebatch" data-ao-batch-text="files still to check">Find where they are used</button>';
        } else {
            $message[] = '<button type="button" class="btn btn-outline-secondary btn-sm" data-ao-batch="usagebatch" data-ao-refresh="1" data-ao-batch-text="files still to check" '
                . 'title="Where files are used is kept until the file changes. Use this after pages were edited a lot.">Check where files are used again</button>';
        }

        return '<div class="ao" data-ao-url="' . Convert::raw2att(rtrim($this->adminLink, '/')) . '" data-ao-token="' . Convert::raw2att(SecurityToken::inst()->getValue()) . '">'
            . '<div class="ao-bar"><span class="ao-bar__scan">' . implode(' ', $message) . '</span><span class="ao-bar__progress" data-ao-progress aria-live="polite"></span></div></div>';
    }
}
