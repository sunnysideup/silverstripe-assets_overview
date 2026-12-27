<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tests;

use PHPUnit\Framework\TestCase;
use Sunnysideup\AssetsOverview\Api\HtmlLinkMatcher;
use Sunnysideup\AssetsOverview\Api\Quarantine;

class QuarantineTest extends TestCase
{
    public function testOnlyADateAndTimeIsABatchName(): void
    {
        $this->assertTrue(Quarantine::isBatchName('2030-01-31-235959'));
        foreach (['', '..', '2030-01-31-235959/..', "2030-01-31-235959\n", '../2030-01-31-235959'] as $name) {
            $this->assertFalse(Quarantine::isBatchName($name));
        }
    }

    public function testPathsCanNotClimbOutOfTheAssetsFolder(): void
    {
        $this->assertTrue(Quarantine::isSafePath('a/b c.jpg'));
        $this->assertTrue(Quarantine::isSafePath('.protected/a/0123456789/c.jpg'));
        foreach (['', '/etc/passwd', '../a.jpg', 'a/../../b.jpg', 'a//b.jpg', 'a/./b.jpg', 'a\\b.jpg', "a\0.jpg", Quarantine::FOLDER . '/x/a.jpg'] as $path) {
            $this->assertFalse(Quarantine::isSafePath($path), $path);
        }
    }

    public function testMovedFilesAreNotKeptInHiddenFolders(): void
    {
        $this->assertSame('files/public/a/b.jpg', Quarantine::storedPath('a/b.jpg'));
        $this->assertSame('files/protected/a/0123456789/b.jpg', Quarantine::storedPath('.protected/a/0123456789/b.jpg'));
    }

    public function testEncodedAndEscapedLinksAreFound(): void
    {
        $text = '<a href="/assets/My%20Folder/a.pdf">x</a> {"url":"\/assets\/json\/b.pdf"} /go?to=%2Fassets%2Fenc%2Fc.pdf';
        $links = HtmlLinkMatcher::path_links_in($text);

        foreach (['My Folder/a.pdf', 'json/b.pdf', 'enc/c.pdf'] as $path) {
            $this->assertTrue(new HtmlLinkMatcher(0, $path)->matchesPath($links), $path);
        }
    }

    public function testTheSourceOfAnIdShortcodeIsNotAPathLink(): void
    {
        $this->assertSame('', HtmlLinkMatcher::path_links_in('[image src="/assets/a/b.jpg" id="12"]'));
    }
}
