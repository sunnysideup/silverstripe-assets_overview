<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tests;

use PHPUnit\Framework\TestCase;
use Sunnysideup\AssetsOverview\Api\FileIndexer;

class FileIndexerPathTest extends TestCase
{
    public function testNormalisePathRemovesExtraSlashes(): void
    {
        $this->assertSame('a/b/c.jpg', FileIndexer::normalisePath('/a//b///c.jpg'));
    }

    public function testPathFromDiskPathRemovesTheHashOfProtectedFiles(): void
    {
        $this->assertSame('a/c.jpg', FileIndexer::pathFromDiskPath('.protected/a/0123456789/c.jpg'));
        $this->assertSame('c.jpg', FileIndexer::pathFromDiskPath('.protected/0123456789/c.jpg'));
        $this->assertSame('a/c.jpg', FileIndexer::pathFromDiskPath('.protected/a/c.jpg'));
    }

    public function testOriginalOfCopy(): void
    {
        $this->assertSame('a/c.jpg', FileIndexer::originalOfCopy('a/c__FitMaxWzYwLDYwXQ.jpg'));
        $this->assertNull(FileIndexer::originalOfCopy('a/c.jpg'));
    }

    public function testAWebpCopyCanBelongToTheImageItWasMadeFrom(): void
    {
        $this->assertSame(['c.png.webp', 'c.png'], FileIndexer::possibleOriginals('c.png.webp'));
        $this->assertSame(['c.webp'], FileIndexer::possibleOriginals('c.webp'));
    }

    public function testPathFromDiskPathLeavesPublicFilesAlone(): void
    {
        $this->assertSame('a/0123456789/c.jpg', FileIndexer::pathFromDiskPath('a/0123456789/c.jpg'));
    }
}
