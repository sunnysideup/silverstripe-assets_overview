<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tests;

use PHPUnit\Framework\TestCase;
use Sunnysideup\AssetsOverview\Api\HtmlLinkMatcher;

class HtmlLinkMatcherTest extends TestCase
{
    public function testMatchesShortcodesAndPaths(): void
    {
        $matcher = new HtmlLinkMatcher(12, 'Uploads/photo.jpg');

        $this->assertTrue($matcher->matches('[image src="/assets/Uploads/photo.jpg" id="12" width="5"]'));
        $this->assertTrue($matcher->matches('[file_link,id=12]'));
        $this->assertTrue($matcher->matches('<img src="/assets/Uploads/photo__ScaleWidth100.jpg">'));
        $this->assertTrue($matcher->matches('<img src="/assets/Uploads/a1b2c3d4e5/photo.jpg">'));
        $this->assertTrue($matcher->matches('<a href="https://example.com/assets/Uploads/photo.JPG">'));
    }

    public function testDoesNotMatchOtherFiles(): void
    {
        $matcher = new HtmlLinkMatcher(12, 'Uploads/photo.jpg');

        $this->assertFalse($matcher->matches('[file_link,id=120]'));
        $this->assertFalse($matcher->matches('<img src="/assets/OtherUploads/photo.jpg">'));
        $this->assertFalse($matcher->matches('<img src="/assets/Uploads/photo2.jpg">'));
    }

    public function testShortcodeSrcIsNotAHardCodedLink(): void
    {
        $matcher = new HtmlLinkMatcher(12, 'Uploads/photo.jpg');

        $this->assertFalse($matcher->matchesPath('[image src="/assets/Uploads/photo.jpg" id="12" width="5"]'));
        $this->assertTrue($matcher->matchesPath('<img src="/assets/Uploads/photo.jpg">'));
        $this->assertTrue($matcher->matchesPath('[file_link,id=12] <a href="/assets/Uploads/photo.jpg">x</a>'));
    }

    public function testRootFilesNeedAssetsInThePath(): void
    {
        $matcher = new HtmlLinkMatcher(7, 'logo.png');

        $this->assertTrue($matcher->matches('<img src="/assets/logo.png">'));
        $this->assertFalse($matcher->matches('<img src="/assets/Uploads/logo.png">'));
    }

    public function testReplaceWithKeepsVariantsAndOtherShortcodes(): void
    {
        $matcher = new HtmlLinkMatcher(12, 'Uploads/photo.jpg');
        $html = '[image src="/assets/Uploads/photo__ScaleWidth100.jpg" id="12"] [file_link,id=12] [file_link,id=120] /assets/Uploads/photo.jpg';

        $this->assertSame(
            '[image src="/assets/Other/new__ScaleWidth100.png" id="99"] [file_link,id=99] [file_link,id=120] /assets/Other/new.png',
            $matcher->replaceWith($html, 99, 'Other/new.png')
        );
    }

    public function testReplaceWithPutsAssetsBackForRootFiles(): void
    {
        $matcher = new HtmlLinkMatcher(7, 'logo.png');

        $this->assertSame('/assets/Uploads/x.jpg', $matcher->replaceWith('/assets/logo.png', 5, 'Uploads/x.jpg'));
        $this->assertSame('/assets/root.jpg', (new HtmlLinkMatcher(12, 'Uploads/photo.jpg'))->replaceWith('/assets/Uploads/photo.jpg', 5, 'root.jpg'));
    }
}
