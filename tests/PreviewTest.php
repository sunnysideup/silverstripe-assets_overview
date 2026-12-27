<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tests;

use PHPUnit\Framework\TestCase;
use Sunnysideup\AssetsOverview\Api\Preview;

class PreviewTest extends TestCase
{
    public function testKindFor(): void
    {
        foreach (['JPG' => 'image', 'avif' => 'image', 'tiff' => 'image', 'pdf' => 'pdf', 'webm' => 'video', 'mp3' => 'audio', 'csv' => 'text', 'docx' => '', 'php' => '', '' => ''] as $extension => $kind) {
            $this->assertSame($kind, Preview::kindFor((string) $extension), (string) $extension);
        }
    }

    public function testByteRange(): void
    {
        $this->assertSame([0, 1], Preview::byteRange('bytes=0-1', 100));
        $this->assertSame([10, 99], Preview::byteRange('bytes=10-', 100));
        $this->assertSame([90, 99], Preview::byteRange('bytes=-10', 100));
        $this->assertSame([0, 99], Preview::byteRange('bytes=0-5000', 100));
        foreach (['', 'bytes=-', 'bytes=100-', 'bytes=5-1', 'bytes=0-1,3-4', "bytes=0-1\n"] as $header) {
            $this->assertNull(Preview::byteRange($header, 100), $header);
        }
    }
}
