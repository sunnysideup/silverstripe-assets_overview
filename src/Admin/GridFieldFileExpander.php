<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Admin;

use SilverStripe\Assets\File;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\GridField\AbstractGridFieldComponent;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridField_ColumnProvider;
use SilverStripe\Forms\GridField\GridField_HTMLProvider;
use SilverStripe\Security\SecurityToken;
use Sunnysideup\AssetsOverview\Api\FileIndexer;
use Sunnysideup\AssetsOverview\Api\ListFixer;
use Sunnysideup\AssetsOverview\Api\PathLinkConverter;
use Sunnysideup\AssetsOverview\Api\Quarantine;
use Sunnysideup\AssetsOverview\Api\RecordAligner;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Two small things for the File Review GridField:
 *
 *  - a first column with a button that expands the row (the details are loaded by the
 *    browser's JavaScript from the admin's detail endpoints)
 *  - next to "Export to CSV", an "Update file details" button when the details may be out of
 *    date (its messages go on the line below the buttons). It does all the work (every file in
 *    the list, files only on disk, reading files, usage), a few files at a time
 *  - below the list, the issue buttons and then the actions that have something to do
 *  - "FIX - where possible" above a list of one issue that we can do something about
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

        $fragments = [
            'before' => $this->status($incomplete),
            'after' => $this->issueButtons($active) . $this->actions(),
        ];
        $buttons = $incomplete > 0 || ! FileDetail::updated_recently() ? $this->updateFileDetailsButton() : '';
        $buttons .= $this->fixButton($active);
        if ($buttons !== '') {
            $fragments['buttons-before-left'] = $this->wrap('<div class="ao-bar">' . $buttons . '</div>');
        }

        return $fragments;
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
            // the empty label lines the button up with the ones above it
            $html .= '<div class="ao-issues__row"><span class="ao-issues__label" aria-hidden="true"></span>'
                . '<a class="btn btn-sm btn-outline-secondary" href="' . Convert::raw2att($this->adminLink) . '">Show all files</a></div>';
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

        // wrapped, as this line is always there and the JavaScript reads the token from the wrapper
        return $this->wrap('<div class="ao-status">' . $message . '<span class="ao-status__progress" data-ao-progress aria-live="polite"></span></div>');
    }

    protected function updateFileDetailsButton(): string
    {
        $indexer = FileIndexer::singleton();
        $table = (string) FileDetail::config()->get('table_name');
        $unchecked = $indexer->filesWithoutRow()->count() + FileDetail::get()
            ->filter(['InDatabase' => 1, 'FileID:GreaterThan' => 0])
            ->where('"' . $table . '"."UsageChecked" IS NULL')
            ->count();

        // when every file has been checked, the button checks them all again (pages change)
        return $this->updateButton('btn-outline-secondary', $unchecked === 0);
    }

    /**
     * "FIX - where possible" (for publishing: what it does) above a list that has at least one file we can do something about.
     * Each fix shows what it would change first.
     */
    protected function fixButton(string $issue): string
    {
        $attributes = match (true) {
            $issue === 'pathlink' && $this->canFixLinks() => 'data-ao-align data-ao-only="links"',
            $issue === 'missing' && $this->canFixMissing() => 'data-ao-align data-ao-only="missing"',
            $issue === 'notindb' && $this->hasIssue('notindb') && (File::singleton()->canCreate() || AssetsOverviewAdmin::canQuarantine()) => 'data-ao-align data-ao-only="add"',
            $issue === 'leftovercopy' && AssetsOverviewAdmin::canQuarantine() && $this->hasIssue('leftovercopy') => 'data-ao-quarantine-plan data-ao-only="' . Quarantine::ONLY_LEFTOVER . '"',
            ListFixer::handles($issue) && ListFixer::singleton()->canFixAny($issue) => 'data-ao-fix="' . Convert::raw2att($issue) . '"',
            default => '',
        };

        $label = match ($issue) {
            'draftonly' => 'Publish',
            'modified' => 'Publish draft changes',
            default => 'FIX - where possible',
        };

        return $attributes === '' ? '' : '<button type="button" class="btn btn-primary" ' . $attributes
            . ' title="Shows what would change first">' . $label . '</button>';
    }

    /**
     * A dry run, as many typed addresses have to stay as they are. Deleted records are not looked
     * for here: that takes long, and their files are not in the list.
     */
    protected function canFixLinks(): bool
    {
        if (! $this->hasIssue('pathlink')) {
            return false;
        }

        $report = PathLinkConverter::create()->run(false);

        return $report['links'] > 0 || $report['images'] > 0;
    }

    protected function canFixMissing(): bool
    {
        if (! $this->hasIssue('missing')) {
            return false;
        }

        $plan = RecordAligner::singleton()->plan('missing');

        return $plan['copy'] !== [] || $plan['move'] !== [] || $plan['remove'] !== [];
    }

    /**
     * The actions below the list, each with what it does. Only those with something to do are shown.
     */
    protected function actions(): string
    {
        $actions = [];
        // the second look reads every record, so only when the counts have nothing to say
        if ($this->hasIssue('pathlink', 'missing', 'notindb') || RecordAligner::singleton()->hasRecordsToAlign()) {
            $actions[] = ['data-ao-align', 'Align files', 'Fix up any data mismatches: make the website’s list of files agree with the files that are really there.', 'Puts files that pages still use back in the database if they were removed from it, turns typed file addresses into ID links, and makes the database match the files on disk. Shows what would change first.'];
        }

        if (AssetsOverviewAdmin::canQuarantine()) {
            if ($this->hasIssue('notindb', 'leftovercopy')) {
                $actions[] = ['data-ao-quarantine-plan', 'Move files not in the database', 'Tidy away stray files: visitors can no longer open files that the website does not know about.', 'Moves files that are not in the database to a private folder, so visitors can no longer open them. Files in the database stay, even if nothing uses them, and so do files that pages link to. Nothing is deleted, but links to the moved files from other websites and emails will stop working. Shows what would move first.'];
            }

            if (Quarantine::singleton()->batches() !== []) {
                $actions[] = ['data-ao-quarantine-list', 'Review moved files', 'Check what was tidied away: put it back, or delete it for good.', 'You can also download the moved files first.'];
            }
        }

        $actions[] = ['data-ao-clear', 'Clear saved file details', 'Start the checks again: use this if the numbers on this screen look wrong.', 'Forgets everything worked out about the files (sizes, look-alikes and where they are used), so it can be worked out again from scratch. Your files and their details in Files are not changed.'];

        $items = '';
        foreach ($actions as [$attribute, $label, $summary, $details]) {
            $items .= '<li><button type="button" class="btn btn-sm btn-outline-secondary" ' . $attribute . '>' . Convert::raw2xml($label) . '</button>'
                . '<span><strong>' . Convert::raw2xml($summary) . '</strong><small class="ao-muted ao-todo__details">' . Convert::raw2xml($details) . '</small></span></li>';
        }

        return '<div class="ao-issues"><div class="ao-issues__row ao-issues__row--top" role="group" aria-label="Actions">'
            . '<span class="ao-issues__label" aria-hidden="true">Actions</span><ul class="ao-todo">' . $items . '</ul></div></div>';
    }

    protected function hasIssue(string ...$keys): bool
    {
        $issues = FileDetail::issues();
        foreach ($keys as $key) {
            if (FileDetail::get()->where($issues[$key]['where'])->exists()) {
                return true;
            }
        }

        return false;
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
}
