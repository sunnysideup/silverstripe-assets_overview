<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Changes hard-coded links to files (<a href="/assets/...">) into ID links ([file_link,id=12]),
 * and plain <img src="/assets/..."> tags into inserted images ([image id=12]), which keep working
 * when a file is moved or renamed.
 *
 * The text is changed straight in the database, in the draft and the live table each on their own.
 * So nothing is published (other unpublished changes stay waiting) and no record becomes
 * "Modified". There is no new version, so back up the database first.
 *
 * Only addresses that are exactly that of one published file that anyone can view are changed.
 * An image is only changed when it will look the same: standard attributes only, a width, and the
 * same shape as the picture. Everything else is reported and left alone.
 */
class PathLinkConverter
{
    use Configurable;
    use Injectable;

    /**
     * Other host names of this site (e.g. an old domain): full addresses on these count as links
     * to our own files. The current host and relative addresses always count.
     *
     * @var string[]
     */
    private static array $own_hosts = [];

    /**
     * @var array<string, int[]> path => IDs of published files
     */
    private array $published = [];

    /**
     * @var array<string, bool> path => true, for every file record
     */
    private array $recorded = [];

    /**
     * @var array<int, bool> ID => true
     */
    private array $restricted = [];

    /**
     * @var array<int, bool> ID => on disk
     */
    private array $onDisk = [];

    private const IMAGE_ATTRIBUTES = ['src', 'alt', 'class', 'width', 'height', 'loading', 'title'];

    /**
     * @var array<int, string> ID => path of files that will have a record again (for a dry run)
     */
    private array $planned = [];

    /**
     * @var string[] when set, only addresses of these paths are looked at
     */
    private array $only = [];

    /**
     * Only change (and report) addresses of one file.
     */
    public function setOnlyFile(File $file): void
    {
        $live = Versioned::get_by_stage(File::class, Versioned::LIVE)->setDataQueryParam('Subsite.filter', false)->byID((int) $file->ID);
        $this->only = array_values(array_filter(array_unique([(string) $file->getFilename(), $live ? (string) $live->getFilename() : ''])));
    }

    /**
     * Count files that are about to be restored as published, so a dry run shows the full effect.
     *
     * @param array<int, string> $planned ID => path
     */
    public function setPlanned(array $planned): void
    {
        $this->planned = $planned;
    }

    /**
     * @param bool $apply false: only report what would change
     * @return array{links: int, images: int, records: array<string, true>, files: array<int, true>, skipped: array<string, string[]>}
     */
    public function run(bool $apply): array
    {
        $this->loadFiles();
        $report = ['links' => 0, 'images' => 0, 'records' => [], 'files' => [], 'skipped' => []];
        $draftRecords = [];
        foreach (UsageFinder::singleton()->htmlFieldTargets() as $target) {
            foreach ($target['tables'] as $table => $stage) {
                $column = $target['column'];
                // a code in a field that does not process them would show as text
                if (! DataObject::singleton($target['class'])->dbObject($column)->getProcessShortcodes()) {
                    continue;
                }

                $rows = [];
                foreach (DB::prepared_query('SELECT "ID", "' . $column . '" AS "Html" FROM "' . $table . '" WHERE "' . $column . '" LIKE ?', ['%assets/%']) as $row) {
                    $rows[(int) $row['ID']] = (string) $row['Html'];
                }

                foreach ($rows as $id => $html) {
                    $new = $this->convert($html, $table . '.' . $column . ' #' . $id, $report);
                    if ($new === $html) {
                        continue;
                    }

                    $report['records'][$target['class'] . '#' . $id] = true;
                    if (! $apply) {
                        continue;
                    }

                    DB::prepared_query('UPDATE "' . $table . '" SET "' . $column . '" = ? WHERE "ID" = ?', [$new, $id]);
                    if ($stage === 'draft') {
                        $draftRecords[$target['class'] . '#' . $id] = [$target['class'], $id];
                    }
                }
            }
        }

        if ($apply) {
            $this->updateTracking($draftRecords, array_keys($report['files']));
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     */
    protected function convert(string $html, string $where, array &$report): string
    {
        $html = (string) preg_replace_callback(
            '#<img\b([^<>\[\]]*?)\s*/?>#is',
            function (array $found) use ($where, &$report): string {
                return $this->convertImage($found[0], $found[1], $where, $report);
            },
            $html
        );

        return (string) preg_replace_callback(
            '#(<a\b[^>]*?\shref\s*=\s*)(["\'])(.*?)\2#is',
            function (array $found) use ($where, &$report): string {
                $link = $this->ownAssetLink($found[3]);
                if (! $link || ! $this->isWanted($link['path'])) {
                    return $found[0];
                }

                [$id, $problem] = $this->fileFor($link['path']);
                if ($problem !== '') {
                    $report['skipped'][$problem][] = $where . ': ' . $link['path'];

                    return $found[0];
                }

                ++$report['links'];
                $report['files'][$id] = true;

                return $found[1] . $found[2] . '[file_link,id=' . $id . ']' . htmlspecialchars($link['fragment'], ENT_QUOTES) . $found[2];
            },
            $html
        );
    }

    /**
     * @param array<string, mixed> $report
     */
    protected function convertImage(string $tag, string $attributeText, string $where, array &$report): string
    {
        preg_match_all('#([a-zA-Z_:\-]+)\s*=\s*"([^"]*)"#', $attributeText, $found, PREG_SET_ORDER);
        $attributes = [];
        foreach ($found as $match) {
            $attributes[strtolower($match[1])] = $match[2];
        }

        $link = isset($attributes['src']) ? $this->ownAssetLink($attributes['src']) : null;
        if (! $link || ! $this->isWanted($link['path'])) {
            return $tag;
        }

        $leftOver = trim((string) preg_replace('#([a-zA-Z_:\-]+)\s*=\s*"([^"]*)"#', '', $attributeText), " \t\r\n/");
        [$id, $problem] = $this->fileFor($link['path']);
        $size = $problem === '' ? @getimagesize(ASSETS_PATH . '/' . $link['path']) : false;
        $problem = match (true) {
            $problem !== '' => $problem,
            is_file(ASSETS_PATH . '/' . $link['path']) && ! is_readable(ASSETS_PATH . '/' . $link['path']) => 'The file can not be read',
            $leftOver !== '' || array_diff(array_keys($attributes), self::IMAGE_ATTRIBUTES) !== [] => 'Has extra settings',
            ! $size || ! $size[0] || ! $size[1] => 'Not a picture we can measure',
            ! ctype_digit($attributes['width'] ?? '') => 'Has no width',
            isset($attributes['height']) && ! $this->sameShape((int) $attributes['width'], (int) $attributes['height'], $size[0], $size[1]) => 'Shown in a different shape',
            default => '',
        };
        if ($problem !== '') {
            $report['skipped']['Image left as it is: ' . lcfirst($problem)][] = $where . ': ' . $link['path'];

            return $tag;
        }

        ++$report['images'];
        $report['files'][$id] = true;
        $code = '[image src="/assets/' . htmlspecialchars($link['path'], ENT_QUOTES) . '" id="' . $id . '"';
        unset($attributes['src']);
        foreach ($attributes as $name => $value) {
            $code .= ' ' . $name . '="' . $value . '"';
        }

        return $code . ']';
    }

    protected function isWanted(string $path): bool
    {
        if ($this->only === []) {
            return true;
        }

        // also the protected address and resized copies of it, so these are reported
        $path = (string) preg_replace('#(^|/)[0-9a-f]{10}/#', '$1', $path);

        return array_intersect([$path, (string) FileIndexer::originalOfCopy($path)], $this->only) !== [];
    }

    protected function sameShape(int $width, int $height, int $realWidth, int $realHeight): bool
    {
        return $height > 0 && abs($width / $height - $realWidth / $realHeight) / ($realWidth / $realHeight) <= 0.03;
    }

    /**
     * @return array{path: string, fragment: string}|null null when it is not a link to our assets
     */
    public function ownAssetLink(string $value): ?array
    {
        $url = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5));
        if (! preg_match('~^(?:(?:https?:)?//(?<host>[^/?#]+))?/?assets/(?<path>[^?#]+)(?:\?[^#]*)?(?<fragment>#.*)?$~is', $url, $found)) {
            return null;
        }

        $host = strtolower($found['host'] ?? '');
        $ownHosts = array_map('strtolower', array_merge((array) $this->config()->get('own_hosts'), [(string) Director::host()]));
        if ($host !== '' && ! in_array($host, $ownHosts, true)) {
            return null;
        }

        return ['path' => rawurldecode($found['path']), 'fragment' => $found['fragment'] ?? ''];
    }

    /**
     * @return array{0: int, 1: string} the file ID, or why the link is left alone
     */
    protected function fileFor(string $path): array
    {
        if (! isset($this->recorded[$path])) {
            // protected files have a folder named after their content in the address
            $path = (string) preg_replace('#(^|/)[0-9a-f]{10}/#', '$1', $path);
        }

        if (! isset($this->recorded[$path])) {
            return [0, 'No file record with that address'];
        }

        $ids = $this->published[$path] ?? [];
        if (count($ids) !== 1) {
            return [0, $ids === [] ? 'File is not published' : 'Several files have that address'];
        }

        $id = $ids[0];
        if (isset($this->restricted[$id])) {
            return [0, 'Only some people can view the file'];
        }

        if (! isset($this->onDisk[$id])) {
            $file = Versioned::get_by_stage(File::class, Versioned::LIVE)->setDataQueryParam('Subsite.filter', false)->byID($id);
            $this->onDisk[$id] = $file instanceof File && FileIndexer::singleton()->isOnDisk($file);
        }

        return $this->onDisk[$id] ? [$id, ''] : [0, 'File is missing from disk'];
    }

    protected function loadFiles(): void
    {
        $this->published = $this->recorded = $this->onDisk = [];
        $table = DataObject::getSchema()->tableName(File::class);
        foreach (DB::query('SELECT "ID", "FileFilename" FROM "' . $table . '_Live" WHERE "FileFilename" <> \'\'') as $row) {
            $this->published[(string) $row['FileFilename']][] = (int) $row['ID'];
            $this->recorded[(string) $row['FileFilename']] = true;
        }

        foreach (DB::query('SELECT "FileFilename" FROM "' . $table . '" WHERE "FileFilename" <> \'\'') as $row) {
            $this->recorded[(string) $row['FileFilename']] = true;
        }

        foreach ($this->planned as $id => $path) {
            $this->published[$path][] = $id;
            $this->recorded[$path] = true;
            $this->onDisk[$id] = true;
        }

        $this->restricted = array_fill_keys(ViewAccess::singleton()->restrictedIDs(), true);
    }

    /**
     * What a save in the CMS would have done: record which files each record uses, and have
     * File Review look up the usage of those files again.
     *
     * @param array<string, array{0: string, 1: int}> $records class and ID of changed draft records
     * @param int[] $fileIDs
     */
    protected function updateTracking(array $records, array $fileIDs): void
    {
        Versioned::withVersionedMode(static function () use ($records): void {
            Versioned::set_stage(Versioned::DRAFT);
            foreach ($records as [$class, $id]) {
                $record = DataObject::get($class)->setDataQueryParam('Subsite.filter', false)->byID($id);
                if ($record && $record->hasMethod('syncLinkTracking')) {
                    $record->syncLinkTracking();
                }
            }
        });

        foreach ($fileIDs as $id) {
            FileDetail::invalidate((int) $id, false);
        }
    }
}
