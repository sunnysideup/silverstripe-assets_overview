<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\ORM\HasManyList;

/**
 * The files of one source, linked and unlinked without saving them: saving can move a file
 * (see FilePublisher::writeColumns()).
 */
class SourceFilesList extends HasManyList
{
    public function add(mixed $item): void
    {
        $file = $item instanceof File ? $item : File::get()->byID((int) $item);
        if ($file instanceof File) {
            FilePublisher::singleton()->writeColumns($file, ['SourceID' => (int) $this->getForeignID()]);
        }
    }

    public function remove(mixed $item): void
    {
        // only a file that does have this source
        if ($item instanceof File && (int) $item->SourceID === (int) $this->getForeignID()) {
            FilePublisher::singleton()->writeColumns($item, ['SourceID' => 0]);
        }
    }
}
