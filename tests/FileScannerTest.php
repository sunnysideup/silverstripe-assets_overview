<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tests;

use PHPUnit\Framework\TestCase;
use Sunnysideup\AssetsOverview\Api\FileScanner;

class FileScannerTest extends TestCase
{
    public function testDistanceCountsDifferentBits(): void
    {
        $this->assertSame(0, FileScanner::distance('9090808098181818', '9090808098181818'));
        $this->assertSame(1, FileScanner::distance('0000000000000000', '0000000000000001'));
        $this->assertSame(64, FileScanner::distance('0000000000000000', 'ffffffffffffffff'));
    }

    public function testDistanceIsNullWhenItCannotBeWorkedOut(): void
    {
        $this->assertNull(FileScanner::distance('', '0000000000000000'));
        $this->assertNull(FileScanner::distance('00', '0000000000000000'));
        $this->assertNull(FileScanner::distance(null, null));
    }

    public function testColorSortKeyPutsRainbowBeforeGreys(): void
    {
        $red = FileScanner::color_sort_key(255, 0, 0);
        $green = FileScanner::color_sort_key(0, 255, 0);
        $blue = FileScanner::color_sort_key(0, 0, 255);
        $darkGrey = FileScanner::color_sort_key(40, 40, 40);
        $lightGrey = FileScanner::color_sort_key(220, 220, 220);

        $this->assertLessThan($green, $red);
        $this->assertLessThan($blue, $green);
        $this->assertLessThan($darkGrey, $blue);
        $this->assertLessThan($lightGrey, $darkGrey);
    }
}
