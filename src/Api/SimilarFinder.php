<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DB;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Finds other files that are the same as one file: same name, same bytes,
 * or an image that looks the same (any size) using the hash in FileDetail.
 */
class SimilarFinder
{
    use Injectable;
    use Configurable;

    private static int $max_results = 20;

    /**
     * file ID => [high 32 bits, low 32 bits] of the image hash
     *
     * @var array<int, array{0: int, 1: int}>|null
     */
    protected static ?array $index = null;

    public static function reset(): void
    {
        self::$index = null;
    }

    /**
     * @return File[]
     */
    public function sameName(File $file): array
    {
        return $this->files()->filter('Name', $file->Name)->exclude('ID', $file->ID)->limit($this->maxResults())->toArray();
    }

    /**
     * Identical files and images that look the same, closest first.
     *
     * @return array<int, array{file: File, distance: int, identical: bool}>
     */
    public function looksSame(File $file): array
    {
        $found = [];
        if ($file->getHash()) {
            foreach ($this->files()->filter('FileHash', $file->getHash())->exclude('ID', $file->ID)->limit($this->maxResults()) as $other) {
                $found[(int) $other->ID] = ['file' => $other, 'distance' => 0, 'identical' => true];
            }
        }

        $detail = FileDetail::get_for_file((int) $file->ID);
        if ($detail && $detail->ImageHash) {
            $distances = $this->closeIDs((string) $detail->ImageHash, (int) $file->ID);
            $ids = array_keys($distances);
            if ($ids !== []) {
                foreach ($this->files()->filter('ID', array_slice($ids, 0, $this->maxResults())) as $other) {
                    $found[(int) $other->ID] ??= ['file' => $other, 'distance' => $distances[(int) $other->ID], 'identical' => false];
                }
            }
        }

        uasort($found, static fn (array $a, array $b): int => $a['distance'] <=> $b['distance']);

        return array_slice($found, 0, $this->maxResults(), true);
    }

    /**
     * @return array<int, int> file ID => distance, closest first
     */
    protected function closeIDs(string $hash, int $exceptID): array
    {
        $index = $this->index();
        $limit = (int) FileIndexer::singleton()->config()->get('similar_distance');
        $mine = [hexdec(substr($hash, 0, 8)), hexdec(substr($hash, 8, 8))];
        $close = [];
        foreach ($index as $id => $other) {
            if ($id === $exceptID) {
                continue;
            }

            $distance = substr_count(decbin($mine[0] ^ $other[0]), '1') + substr_count(decbin($mine[1] ^ $other[1]), '1');
            if ($distance <= $limit) {
                $close[$id] = $distance;
            }
        }

        asort($close);

        return $close;
    }

    /**
     * @return array<int, array{0: int, 1: int}>
     */
    protected function index(): array
    {
        if (self::$index === null) {
            self::$index = [];
            foreach (DB::query('SELECT "FileID", "ImageHash" FROM "' . FileDetail::config()->get('table_name') . '" WHERE "FileID" > 0 AND "ImageHash" IS NOT NULL AND "ImageHash" <> \'\'') as $row) {
                $hash = (string) $row['ImageHash'];
                if (strlen($hash) === 16) {
                    self::$index[(int) $row['FileID']] = [hexdec(substr($hash, 0, 8)), hexdec(substr($hash, 8, 8))];
                }
            }
        }

        return self::$index;
    }

    /**
     * @return DataList<File>
     */
    protected function files(): DataList
    {
        return File::get()->exclude('ClassName', $this->folderClasses());
    }

    /**
     * @return string[]
     */
    protected function folderClasses(): array
    {
        return array_values(ClassInfo::subclassesFor(Folder::class));
    }

    protected function maxResults(): int
    {
        return (int) $this->config()->get('max_results');
    }
}
