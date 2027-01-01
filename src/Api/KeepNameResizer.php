<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use Override;
use Sunnysideup\ScaledUploads\Api\Resizer;

/**
 * The resizer used on uploads, for images that are already in use: the name and type stay (so the
 * web address stays), and the original is only replaced by something smaller.
 */
class KeepNameResizer extends Resizer
{
    #[Override]
    public function needsConvertingToWebp(): bool
    {
        return false;
    }

    /**
     * The parent says nothing changed when the first save is already small enough, so that save would
     * be thrown away.
     */
    #[Override]
    protected function compress(): bool
    {
        $modified = parent::compress();

        return $this->needsCompressing() || $modified;
    }

    #[Override]
    protected function writeToFile()
    {
        $this->transformed->writeTo($this->tmpImagePath);
        clearstatcache(true, $this->tmpImagePath);
        // saving again can make a file bigger (e.g. a PNG that only needed compressing)
        if (is_file($this->tmpImagePath) && filesize($this->tmpImagePath) < $this->file->getAbsoluteSize()) {
            parent::writeToFile();
        }
    }
}
