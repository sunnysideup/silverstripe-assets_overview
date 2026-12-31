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
 * Two small things for the File Review GridField:
 *
 *  - a first column with a button that expands the row (the details are loaded by the
 *    browser's JavaScript from the admin's detail endpoints)
 *  - next to "Export to CSV", one "Update file details" button (its messages go on the line
 *    below the buttons), which does all the work
 *    (every file in the list, files only on disk, reading files, usage), a few files at a time.
 *    The default admin also gets the buttons to move files that are not in the database
 *
 * While the list is empty, there is only a green "Update file details" button, on its own line
 * below the button row, with a sentence saying to click it.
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
        // nothing listed yet: show the one thing to do, and leave out what can not do anything
        if (FileDetail::get()->count() === 0) {
            return ['before' => $this->startHere()];
        }

        $active = (string) $gridField->State->GridFieldFilterHeader->Columns->Issue('');

        $incomplete = $this->countIncomplete();

        return [
            'buttons-before-left' => $this->bar(),
            'before' => $this->status($incomplete),
            'after' => $this->issueButtons($active),
        ];
    }

    /**
     * One button for each problem, with the number of files that have it, in a row per group. Each
     * one opens the list filtered on that problem.
     */
    protected function issueButtons(string $active): string
    {
        $rows = [];
        foreach (FileDetail::issues() as $key => $issue) {
            $count = FileDetail::get()->where($issue['where'])->count();
            $label = Convert::raw2xml($issue['label']) . ' (' . $count . ')';
            $title = isset($issue['hint']) ? ' title="' . Convert::raw2att($issue['hint']) . '"' : '';
            $rows[$issue['group']] ??= '';
            $rows[$issue['group']] .= $count > 0 || $key === $active
                ? '<a' . $title . ' class="btn btn-sm ' . ($key === $active ? 'btn-primary" aria-current="true' : 'btn-outline-secondary') . '" href="'
                    . Convert::raw2att($this->adminLink . '?Issue=' . $key) . '">' . $label . '</a>'
                : '<span' . $title . ' class="btn btn-sm btn-outline-secondary disabled">' . $label . '</span>';
        }

        $html = '';
        foreach ($rows as $group => $buttons) {
            $group = Convert::raw2xml($group);
            $html .= '<div class="ao-issues__row" role="group" aria-label="' . $group . '">'
                . '<span class="ao-issues__label" aria-hidden="true">' . $group . '</span>' . $buttons . '</div>';
        }

        if ($active !== '') {
            $html .= '<div class="ao-issues__row"><a class="btn btn-sm btn-link" href="' . Convert::raw2att($this->adminLink) . '">Show all files</a></div>';
        }

        return '<nav class="ao-issues" aria-label="Filter on an issue">' . $html . '</nav>';
    }

    /**
     * Files whose usage or content has not been worked out yet.
     */
    protected function countIncomplete(): int
    {
        $table = (string) FileDetail::config()->get('table_name');

        return FileIndexer::singleton()->filesWithoutRow()->count() + FileDetail::get()
            ->filter(['InDatabase' => 1, 'FileID:GreaterThan' => 0])
            ->where('("' . $table . '"."UsageChecked" IS NULL OR ("' . $table . '"."OnDisk" = 1 AND "' . $table . '"."IsScanned" = 0))')
            ->count();
    }

    /**
     * The line below the buttons: what is still to do, and the progress of "Update file details".
     */
    protected function status(int $incomplete): string
    {
        $message = $incomplete > 0
            ? '<span>' . $incomplete . ' files still need their details worked out, so some filters and counts are incomplete.</span>'
            : '';

        return '<div class="ao-status">' . $message . '<span class="ao-status__progress" data-ao-progress aria-live="polite"></span></div>';
    }

    protected function bar(): string
    {
        $indexer = FileIndexer::singleton();
        $table = (string) FileDetail::config()->get('table_name');
        $unchecked = $indexer->filesWithoutRow()->count() + FileDetail::get()
            ->filter(['InDatabase' => 1, 'FileID:GreaterThan' => 0])
            ->where('"' . $table . '"."UsageChecked" IS NULL')
            ->count();

        // when every file has been checked, the button checks them all again (pages change)
        $button = $this->updateButton('btn-outline-secondary', $unchecked === 0);

        $align = '<button type="button" class="btn btn-outline-secondary" data-ao-align title="Restore deleted records of files in use, and use ID links. Shows what would change first.">Align files</button>';

        return $this->wrap('<div class="ao-bar">' . $button . $align . $this->quarantineButtons() . '</div>');
    }

    /**
     * For an empty list: the button and what it is for.
     */
    protected function startHere(): string
    {
        return $this->wrap(
            '<div class="ao-start">' . $this->updateButton('btn-success') . '<p>No files listed yet. '
            . 'Click <strong>Update file details</strong> to find them. Keep this page open until it says it is done.</p></div>'
        ) . $this->status(0);
    }

    protected function updateButton(string $style, bool $recheck = false): string
    {
        return '<button type="button" class="btn ' . $style . '" data-ao-update' . ($recheck ? ' data-ao-recheck="1"' : '') . ' '
            . 'title="Finds new, changed and missing files, and where files are used. Keep this page open until it says it is done.">Update file details</button>';
    }

    /**
     * The element the JavaScript reads the endpoint address and security token from.
     */
    protected function wrap(string $html): string
    {
        return '<div class="ao" data-ao-url="' . Convert::raw2att(rtrim($this->adminLink, '/')) . '" data-ao-token="' . Convert::raw2att(SecurityToken::inst()->getValue()) . '">'
            . $html . '</div>';
    }

    protected function quarantineButtons(): string
    {
        if (! AssetsOverviewAdmin::canQuarantine()) {
            return '';
        }

        return '<button type="button" class="btn btn-outline-secondary" data-ao-quarantine-plan>Move files not in the database</button>'
            . '<button type="button" class="btn btn-outline-secondary" data-ao-quarantine-list>Review moved files</button>';
    }
}
