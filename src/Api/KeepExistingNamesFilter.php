<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use Override;
use SilverStripe\Assets\File;
use SilverStripe\Assets\FileNameFilter;
use SilverStripe\ORM\DB;

/**
 * Silverstripe cleans a file's name every time it is saved. For an older file with a name a new upload
 * would not get (māori.pdf, _draft.png) that renames the file, and its old address stops working.
 *
 * This filter leaves a name alone when a file already has exactly that name. All other names are
 * cleaned as usual. Switch it on in the project:
 *
 * SilverStripe\Core\Injector\Injector:
 *   SilverStripe\Assets\FileNameFilter:
 *     class: Sunnysideup\AssetsOverview\Api\KeepExistingNamesFilter
 */
class KeepExistingNamesFilter extends FileNameFilter
{
    #[Override]
    public function filter($name)
    {
        $filtered = parent::filter($name);
        if ($filtered === $name || ! $this->isNameOfAFile((string) $name)) {
            return $filtered;
        }

        return $name;
    }

    protected function isNameOfAFile(string $name): bool
    {
        $table = File::singleton()->baseTable();
        // compared again here: the database sees "māori" and "maori" as the same name
        $found = DB::prepared_query('SELECT "Name" FROM "' . $table . '" WHERE "Name" = ?', [$name])->column();

        return in_array($name, $found, true);
    }
}
