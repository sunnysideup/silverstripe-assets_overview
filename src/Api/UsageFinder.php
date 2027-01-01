<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Core\ClassInfo;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Throwable;

/**
 * Finds everywhere a file is used:
 *
 *  1. has_one and many_many relations to File / Image (draft and live)
 *  2. shortcodes and hard-coded /assets/ links in every HTML field (draft and live)
 *  3. the same in the other fields named in the extra_fields config (URL fields, JSON)
 *
 * Results are kept in FileDetail until the file changes or a flush happens, so only
 * files we have not looked at yet cost anything. Look up a handful of files at a time.
 */
class UsageFinder
{
    use Injectable;
    use Configurable;

    private static array $excluded_classes = [];

    private static array $html_field_types = [];

    /**
     * Class => other fields that can hold an address of a file. Searched only: the addresses in
     * them are never turned into ID links.
     *
     * @var array<string, string[]>
     */
    private static array $extra_fields = [];

    private static int $max_items_per_file = 100;

    /**
     * @var array<int, array<string, mixed>>|null
     */
    protected static ?array $relationTargets = null;

    /**
     * @var array<int, array<string, mixed>>|null
     */
    protected static ?array $htmlTargets = null;

    /**
     * Usage for several files at once. Anything not known yet is looked up (and kept).
     *
     * @param File[] $files
     * @return array<int, array{count: int, items: array<int, array<string, mixed>>, checked: ?string}>
     */
    public function forFiles(array $files, bool $force = false): array
    {
        $result = [];
        $missing = [];
        $details = [];
        foreach ($files as $file) {
            $id = (int) $file->ID;
            $details[$id] = FileDetail::get_for_file($id) ?? FileIndexer::singleton()->syncFile($file);
            $known = $force ? null : $details[$id]->getUsageItems();
            if ($known !== null) {
                $result[$id] = [
                    'count' => (int) $details[$id]->UsageCount,
                    'items' => $known,
                    'checked' => (string) $details[$id]->UsageChecked,
                ];
            } else {
                $missing[$id] = $file;
            }
        }

        if ($missing !== []) {
            $hits = $this->findHits($missing);
            foreach ($missing as $id => $file) {
                $items = $this->describe($hits[$id] ?? []);
                $detail = $details[$id];
                $detail->UsageCount = count($items);
                // every place that uses it is a block that no page owns: the file is not really in use
                $detail->OnlyInOrphans = $items !== [] && count(array_filter($items, static fn (array $item): bool => ! empty($item['orphan']))) === count($items);
                // hard-coded links first, so they are never among the items cut off below
                usort($items, static fn (array $a, array $b): int => str_contains(implode(' ', $b['via']), '(hard-coded link)') <=> str_contains(implode(' ', $a['via']), '(hard-coded link)'));
                $detail->UsageJSON = json_encode(
                    array_slice($items, 0, (int) $this->config()->get('max_items_per_file')),
                    JSON_THROW_ON_ERROR
                );
                $detail->UsageChecked = DBDatetime::now()->Rfc2822();
                $detail->write();
                $result[$id] = [
                    'count' => count($items),
                    'items' => $detail->getUsageItems() ?? [],
                    'checked' => (string) $detail->UsageChecked,
                ];
            }
        }

        return $result;
    }

    /**
     * Raw, uncached list of every place the files are used. This is what a merge works from.
     *
     * Each hit has: kind (has_one | many_many | html), class, table, column, relation, id (of the
     * owner record), stage (draft | live), and for many_many the column of the owner and the file.
     *
     * @param File[] $files keyed by file ID or not
     * @return array<int, array<string, array<string, mixed>>> file ID => hits
     */
    public function findHits(array $files): array
    {
        $ids = [];
        $matchers = [];
        foreach ($files as $file) {
            $ids[] = (int) $file->ID;
            $matchers[(int) $file->ID] = new HtmlLinkMatcher((int) $file->ID, (string) $file->getFilename());
        }

        $hits = array_fill_keys($ids, []);
        if ($ids === []) {
            return $hits;
        }

        $this->findInRelations($ids, $hits);
        $this->findInHtml($matchers, $hits);

        return array_map($this->withoutOrphans(...), $hits);
    }

    /**
     * Turn raw hits into one entry per owner record, ready to show.
     *
     * @param array<string, array<string, mixed>> $hits
     * @return array<int, array<string, mixed>>
     */
    public function describe(array $hits): array
    {
        $owners = [];
        foreach ($hits as $hit) {
            $key = $hit['class'] . '#' . $hit['id'];
            $owners[$key] ??= [
                'class' => $hit['class'],
                'id' => $hit['id'],
                'via' => [],
                'draft' => false,
                'live' => false,
            ];
            $owners[$key]['via'][$hit['kind'] === 'html' ? 'Text: ' . $hit['relation'] . (! empty($hit['path']) ? ' (hard-coded link)' : '') : $hit['relation']] = true;
            $owners[$key][$hit['stage']] = true;
        }

        ksort($owners);
        $items = [];
        foreach ($owners as $owner) {
            $owner['via'] = array_keys($owner['via']);
            $items[] = $owner + $this->ownerDetails((string) $owner['class'], (int) $owner['id']);
        }

        return $items;
    }

    /**
     * Rows that point at a record which no longer exists (e.g. join rows left behind after a
     * delete) do not use the file in any way that matters, so they are not counted.
     *
     * @param array<string, array<string, mixed>> $hits
     * @return array<string, array<string, mixed>>
     */
    protected function withoutOrphans(array $hits): array
    {
        $idsPerClass = [];
        foreach ($hits as $hit) {
            $idsPerClass[$hit['class']][(int) $hit['id']] = true;
        }

        $existing = [];
        foreach ($idsPerClass as $class => $ids) {
            $ids = array_keys($ids);
            $found = DataObject::get($class)->filter('ID', $ids)->column('ID');
            if (Injector::inst()->get($class)->hasExtension(Versioned::class)) {
                $found = array_merge($found, Versioned::get_by_stage($class, Versioned::LIVE)->filter('ID', $ids)->column('ID'));
            }

            $existing[$class] = array_flip(array_map('intval', $found));
        }

        return array_filter($hits, static fn (array $hit): bool => isset($existing[$hit['class']][(int) $hit['id']]));
    }

    /**
     * @param int[] $ids
     * @param array<int, array<string, array<string, mixed>>> $hits
     */
    protected function findInRelations(array $ids, array &$hits): void
    {
        $in = DB::placeholders($ids);
        foreach ($this->relationTargets() as $target) {
            foreach ($target['tables'] as $table => $stage) {
                if ($target['kind'] === 'has_one') {
                    $sql = 'SELECT "ID" AS "OwnerID", "' . $target['column'] . '" AS "FileRef" FROM "' . $table . '" WHERE "' . $target['column'] . '" IN (' . $in . ')';
                    $params = $ids;
                    if ($target['classColumn']) {
                        $classes = array_values(ClassInfo::subclassesFor(File::class));
                        $sql .= ' AND "' . $target['classColumn'] . '" IN (' . DB::placeholders($classes) . ')';
                        $params = array_merge($params, $classes);
                    }
                } else {
                    $sql = 'SELECT "' . $target['parentField'] . '" AS "OwnerID", "' . $target['column'] . '" AS "FileRef" FROM "' . $table . '" WHERE "' . $target['column'] . '" IN (' . $in . ')';
                    $params = $ids;
                }

                foreach ($this->runQuery($sql, $params) as $row) {
                    $this->addHit($hits, (int) $row['FileRef'], [
                        'kind' => $target['kind'],
                        'class' => $target['class'],
                        'table' => $table,
                        'column' => $target['column'],
                        'ownerColumn' => $target['parentField'] ?? 'ID',
                        'relation' => $target['relation'],
                        'id' => (int) $row['OwnerID'],
                        'stage' => $stage,
                    ]);
                }
            }
        }
    }

    /**
     * @param array<int, HtmlLinkMatcher> $matchers
     * @param array<int, array<string, array<string, mixed>>> $hits
     */
    protected function findInHtml(array $matchers, array &$hits): void
    {
        $patterns = HtmlLinkMatcher::like_patterns();
        $recordIDs = array_flip(array_map('intval', array_merge(
            DB::query('SELECT "ID" FROM "File"')->column(),
            DB::query('SELECT "ID" FROM "File_Live"')->column()
        )));

        foreach ([...$this->htmlTargets(), ...$this->extraTargets()] as $target) {
            $where = implode(' OR ', array_fill(0, count($patterns), '"' . $target['column'] . '" LIKE ?'));
            foreach ($target['tables'] as $table => $stage) {
                $rows = $this->runQuery(
                    'SELECT "ID", "' . $target['column'] . '" AS "Html" FROM "' . $table . '" WHERE ' . $where,
                    $patterns
                );
                foreach ($rows as $row) {
                    $html = HtmlLinkMatcher::without_dead_ids((string) $row['Html'], $recordIDs);
                    foreach ($matchers as $fileID => $matcher) {
                        if ($matcher->matches($html)) {
                            $this->addHit($hits, $fileID, [
                                'kind' => 'html',
                                'class' => $target['class'],
                                'table' => $table,
                                'column' => $target['column'],
                                'ownerColumn' => 'ID',
                                'relation' => $target['column'],
                                'id' => (int) $row['ID'],
                                'stage' => $stage,
                                'path' => $matcher->matchesPath($html),
                            ]);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<int, array<string, array<string, mixed>>> $hits
     * @param array<string, mixed> $hit
     */
    protected function addHit(array &$hits, int $fileID, array $hit): void
    {
        if (isset($hits[$fileID])) {
            $hits[$fileID][implode('|', [$hit['kind'], $hit['table'], $hit['column'], $hit['id']])] = $hit;
        }
    }

    /**
     * @param mixed[] $params
     * @return iterable<array<string, mixed>>
     */
    protected function runQuery(string $sql, array $params): iterable
    {
        try {
            return DB::prepared_query($sql, $params);
        } catch (Throwable) {
            // one odd table must not stop the whole lookup
            return [];
        }
    }

    /**
     * Every HTML field that can link to a file.
     *
     * @return array<int, array{class: string, column: string, tables: array<string, string>}>
     */
    public function htmlFieldTargets(): array
    {
        return $this->htmlTargets();
    }

    /**
     * Which of these files a has_one or many_many points at.
     *
     * @param int[] $ids
     * @return int[]
     */
    public function attachedIDs(array $ids): array
    {
        $hits = array_fill_keys($ids, []);
        if ($ids !== []) {
            $this->findInRelations($ids, $hits);
        }

        return array_keys(array_filter($hits));
    }

    /**
     * Every has_one / many_many from any DataObject to a File.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function relationTargets(): array
    {
        if (self::$relationTargets !== null) {
            return self::$relationTargets;
        }

        $schema = DataObject::getSchema();
        $targets = [];
        foreach ($this->classesToScan() as $class) {
            foreach ((array) Config::inst()->get($class, 'has_one', Config::UNINHERITED) as $name => $type) {
                $type = is_array($type) ? ($type['class'] ?? '') : $type;
                $polymorphic = $type === DataObject::class;
                if (! $polymorphic && ! (is_string($type) && is_a($type, File::class, true))) {
                    continue;
                }

                $table = $schema->tableForField($class, $name . 'ID');
                if (! $table) {
                    continue;
                }

                $targets[] = [
                    'kind' => 'has_one',
                    'class' => $class,
                    'relation' => $name,
                    'column' => $name . 'ID',
                    'classColumn' => $polymorphic ? $name . 'Class' : null,
                    'tables' => $this->stageTables($table),
                ];
            }

            foreach (array_keys((array) Config::inst()->get($class, 'many_many', Config::UNINHERITED)) as $name) {
                try {
                    $component = $schema->manyManyComponent($class, $name);
                } catch (Throwable) {
                    continue;
                }

                if (! is_a((string) $component['childClass'], File::class, true)) {
                    continue;
                }

                $join = ClassInfo::hasTable((string) $component['join']) ? (string) $component['join'] : $schema->tableName((string) $component['join']);
                if (! ClassInfo::hasTable($join)) {
                    continue;
                }

                $targets[] = [
                    'kind' => 'many_many',
                    'class' => $class,
                    'relation' => $name,
                    'column' => $component['childField'],
                    'parentField' => $component['parentField'],
                    'classColumn' => null,
                    'tables' => $this->stageTables($join),
                ];
            }
        }

        return self::$relationTargets = $targets;
    }

    /**
     * Every HTMLText / HTMLVarchar column.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function htmlTargets(): array
    {
        if (self::$htmlTargets !== null) {
            return self::$htmlTargets;
        }

        $schema = DataObject::getSchema();
        $htmlTypes = (array) $this->config()->get('html_field_types');
        $targets = [];
        foreach ($this->classesToScan() as $class) {
            $table = $schema->tableName($class);
            if (! ClassInfo::hasTable($table)) {
                continue;
            }

            foreach ((array) Config::inst()->get($class, 'db', Config::UNINHERITED) as $name => $spec) {
                $field = DBField::create_field((string) $spec, null, (string) $name);
                if (! $this->isHtmlField($field, $htmlTypes)) {
                    continue;
                }

                $targets[] = [
                    'class' => $class,
                    'column' => $name,
                    'tables' => $this->stageTables($table),
                ];
            }
        }

        return self::$htmlTargets = $targets;
    }

    /**
     * The fields from extra_fields, in the same shape as htmlTargets().
     *
     * @return array<int, array<string, mixed>>
     */
    protected function extraTargets(): array
    {
        $schema = DataObject::getSchema();
        $targets = [];
        foreach ((array) $this->config()->get('extra_fields') as $class => $fields) {
            // e.g. a module that is not installed
            if (! class_exists($class) || ! ClassInfo::hasTable($schema->tableName($class))) {
                continue;
            }

            foreach ((array) $fields as $name) {
                $targets[] = ['class' => $class, 'column' => $name, 'tables' => $this->stageTables($schema->tableName($class))];
            }
        }

        return $targets;
    }

    /**
     * @param string[] $htmlTypes
     */
    protected function isHtmlField(mixed $field, array $htmlTypes): bool
    {
        foreach ($htmlTypes as $type) {
            if ($field instanceof $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[] classes that can point at files, so not files themselves and not bookkeeping
     */
    protected function classesToScan(): array
    {
        $excluded = (array) $this->config()->get('excluded_classes');
        $classes = [];
        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            if (is_a($class, File::class, true) || $this->isExcluded($class, $excluded)) {
                continue;
            }

            $classes[] = $class;
        }

        return $classes;
    }

    /**
     * @param string[] $excluded
     */
    protected function isExcluded(string $class, array $excluded): bool
    {
        foreach ($excluded as $badClass) {
            if (is_a($class, $badClass, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string> table => stage
     */
    protected function stageTables(string $table): array
    {
        $tables = [$table => 'draft'];
        if (ClassInfo::hasTable($table . '_Live')) {
            $tables[$table . '_Live'] = 'live';
        }

        return $tables;
    }

    /**
     * @return array<string, mixed> type, title, link, page
     */
    protected function ownerDetails(string $class, int $id): array
    {
        $details = ['type' => $this->singularName($class), 'title' => '', 'link' => '', 'page' => null, 'orphan' => false];
        try {
            $record = DataObject::get_by_id($class, $id);
            if (! $record && Injector::inst()->get($class)->hasExtension(Versioned::class)) {
                $record = Versioned::get_by_stage($class, Versioned::LIVE)->byID($id);
            }

            if (! $record) {
                $details['title'] = '(record not found)';

                return $details;
            }

            $details['type'] = $record->i18n_singular_name();
            $details['title'] = trim((string) $record->getTitle());
            $details['link'] = $this->editLinkOf($record);

            // items, links and blocks: say which page / object they belong to, and link to the nearest thing
            // that can be edited in the CMS (an accordion item has no edit link of its own, its block does)
            $ancestor = $record;
            $page = null;
            $linkFrom = '';
            $chain = [$record];
            for ($depth = 0; $depth < 4; ++$depth) {
                $parent = $this->parentOf($ancestor);
                if (! $parent) {
                    break;
                }

                $page = $parent;
                $chain[] = $parent;
                $linkFrom = $linkFrom ?: $this->editLinkOf($parent);
                if ($parent instanceof SiteTree) {
                    break;
                }

                $ancestor = $parent;
            }

            // a block (or an item of a block) that no page owns: the file is only "used" by something nobody can see
            $isLooseBlock = ! $page instanceof SiteTree && ($record->hasMethod('getPage') || ($page && $page->hasMethod('getPage')));
            $shownOn = $isLooseBlock ? $this->pageShowing($chain) : null;
            if ($shownOn) {
                $details['page'] = ['title' => trim((string) $shownOn->getTitle()), 'link' => $this->editLinkOf($shownOn)];
                $details['link'] = $details['link'] ?: $linkFrom;
            } elseif ($isLooseBlock) {
                $details['page'] = ['title' => 'No page found (orphaned block)', 'link' => ''];
                $details['orphan'] = true;
                $details['link'] = $details['link'] ?: $linkFrom;
            } elseif ($page) {
                $details['page'] = [
                    'title' => trim((string) $page->getTitle()),
                    'link' => $this->editLinkOf($page) ?: $linkFrom,
                ];
                $details['link'] = $details['link'] ?: $linkFrom;
            }
        } catch (Throwable) {
            // keep the plain label
        }

        $details['title'] = $details['title'] !== '' ? $details['title'] : '(no title)';

        return $details;
    }

    /**
     * A block without a page of its own can still be shown: by a virtual ("reused") copy of it on
     * another page, or by a published page that the draft no longer has.
     *
     * @param DataObject[] $records the record and what it belongs to
     */
    protected function pageShowing(array $records): ?SiteTree
    {
        foreach ([Versioned::LIVE, Versioned::DRAFT] as $stage) {
            $found = Versioned::withVersionedMode(static function () use ($records, $stage): ?SiteTree {
                Versioned::set_stage($stage);
                foreach ($records as $record) {
                    $blocks = $record->hasMethod('getVirtualElements') ? [$record, ...$record->getVirtualElements()->toArray()] : [$record];
                    foreach ($blocks as $block) {
                        $page = $block->hasMethod('getPage') ? $block->getPage() : null;
                        if ($page instanceof SiteTree) {
                            return $page;
                        }
                    }
                }

                return null;
            });
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The link to edit a record in the CMS, when it has one.
     */
    protected function editLinkOf(DataObject $record): string
    {
        foreach (['CMSEditLink', 'getCMSEditLink'] as $method) {
            if ($record->hasMethod($method)) {
                $link = $record->{$method}();
                if (is_string($link) && $link !== '') {
                    return $link;
                }
            }
        }

        return '';
    }

    protected function singularName(string $class): string
    {
        try {
            return (string) Injector::inst()->get($class)->i18n_singular_name();
        } catch (Throwable) {
            return $class;
        }
    }

    /**
     * The page or block (or other record) that a record belongs to, if we can tell.
     */
    protected function parentOf(DataObject $record): ?DataObject
    {
        try {
            if ($record->hasMethod('getPage')) {
                $page = $record->getPage();
                if ($page instanceof DataObject && $page->exists()) {
                    return $page;
                }
            }

            if ($record->hasField('OwnerClass') && $record->OwnerClass && $record->OwnerID) {
                $owner = DataObject::get_by_id((string) $record->OwnerClass, (int) $record->OwnerID);
                if ($owner) {
                    return $owner;
                }
            }

            // a has_one to a page or something with a CMS edit link (e.g. an accordion item of a block)
            foreach (array_keys((array) $record->hasOne()) as $relation) {
                $related = $record->getComponent((string) $relation);
                if ($related instanceof DataObject && $related->exists() && ! $related instanceof File
                    && ($related instanceof SiteTree || $related->hasMethod('getPage') || $this->editLinkOf($related) !== '')) {
                    return $related;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
