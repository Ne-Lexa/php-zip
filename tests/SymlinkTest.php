<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Constants\ZipOptions;
use PhpZip\Tests\Internal\RawZipBuilder;
use PhpZip\Util\FilesUtil;
use PhpZip\ZipFile;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 *
 * @small
 */
final class SymlinkTest extends ZipTestCase
{
    protected function tearDown(): void
    {
        // A link to a directory cannot be removed as a directory.
        if (is_dir($this->outputDirname)) {
            foreach ((new Finder())->in($this->outputDirname)->ignoreDotFiles(false) as $file) {
                if ($file->isLink()) {
                    unlink($file->getPathname());
                }
            }
        }

        parent::tearDown();
    }

    /**
     * @dataProvider provideAllowSymlink
     *
     * @throws \Exception
     */
    public function testSymlink(bool $allowSymlink): void
    {
        self::skipTestForWindows();

        if (!is_dir($this->outputDirname)) {
            self::assertTrue(mkdir($this->outputDirname, 0755, true));
        }

        $contentsFile = random_bytes(100);
        $filePath = $this->outputDirname . '/file.bin';
        $symlinkPath = $this->outputDirname . '/symlink.bin';
        $symlinkTarget = basename($filePath);
        self::assertNotFalse(file_put_contents($filePath, $contentsFile));
        self::assertTrue(symlink($symlinkTarget, $symlinkPath));

        $finder = (new Finder())->in($this->outputDirname);
        $zipFile = new ZipFile();
        $zipFile->addFromFinder($finder);
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        self::assertCorrectZipArchive($this->outputFilename);

        FilesUtil::removeDir($this->outputDirname);
        self::assertDirectoryDoesNotExist($this->outputDirname);
        self::assertTrue(mkdir($this->outputDirname, 0755, true));

        $zipFile->openFile($this->outputFilename);
        $zipFile->extractTo($this->outputDirname, null, [
            ZipOptions::EXTRACT_SYMLINKS => $allowSymlink,
        ]);
        $zipFile->close();

        $splFileInfo = new \SplFileInfo($symlinkPath);

        if ($allowSymlink) {
            self::assertTrue($splFileInfo->isLink());
            self::assertSame($splFileInfo->getLinkTarget(), $symlinkTarget);
        } else {
            self::assertFalse($splFileInfo->isLink());
            self::assertStringEqualsFile($symlinkPath, $symlinkTarget);
        }
    }

    public function provideAllowSymlink(): \Generator
    {
        yield 'allow' => [true];
        yield 'deny' => [false];
    }

    /**
     * A symlink entry whose target resolves outside the extraction directory
     * must be skipped instead of created. See issue #101.
     *
     * @throws \Exception
     */
    public function testExtractSkipsSymlinkTargetOutsideRoot(): void
    {
        self::skipTestForWindows();

        $root = $this->outputDirname;
        $payloadDirname = $root . '/payload';
        $dest = $root . '/extract-root/a/b';

        self::assertTrue(mkdir($payloadDirname, 0755, true));
        self::assertTrue(mkdir($dest, 0755, true));
        self::assertNotFalse(file_put_contents($root . '/outside.txt', 'outside'));
        // When extracted into $dest, "link" resolves to
        // "extract-root/a/outside.txt", which is outside $dest.
        self::assertTrue(symlink('../outside.txt', $payloadDirname . '/link'));

        $zipFile = new ZipFile();
        $zipFile->addFromFinder((new Finder())->in($payloadDirname));
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $zipFile->openFile($this->outputFilename);
        $zipFile->extractTo($dest, null, [
            ZipOptions::EXTRACT_SYMLINKS => true,
        ], $extractedEntries);
        $zipFile->close();

        self::assertArrayNotHasKey($dest . '/link', $extractedEntries);
        self::assertFalse(is_link($dest . '/link'));
        self::assertFileDoesNotExist($root . '/extract-root/a/outside.txt');
    }

    /**
     * A symlink entry with an absolute target must be skipped.
     * See issue #101.
     *
     * @throws \Exception
     */
    public function testExtractSkipsSymlinkWithAbsoluteTarget(): void
    {
        self::skipTestForWindows();

        $root = $this->outputDirname;
        $payloadDirname = $root . '/payload';
        $dest = $root . '/extract-root';

        self::assertTrue(mkdir($payloadDirname, 0755, true));
        self::assertTrue(mkdir($dest, 0755, true));
        self::assertNotFalse(file_put_contents($payloadDirname . '/file.txt', 'contents'));
        self::assertTrue(symlink($payloadDirname . '/file.txt', $payloadDirname . '/abslink'));

        $zipFile = new ZipFile();
        $zipFile->addFromFinder((new Finder())->in($payloadDirname));
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $zipFile->openFile($this->outputFilename);
        $zipFile->extractTo($dest, null, [
            ZipOptions::EXTRACT_SYMLINKS => true,
        ], $extractedEntries);
        $zipFile->close();

        self::assertArrayNotHasKey($dest . '/abslink', $extractedEntries);
        self::assertFalse(is_link($dest . '/abslink'));
    }

    /**
     * A symlink entry whose target resolves inside the extraction directory
     * is still created. See issue #101.
     *
     * @throws \Exception
     */
    public function testExtractCreatesSymlinkTargetInsideRoot(): void
    {
        self::skipTestForWindows();

        $root = $this->outputDirname;
        $payloadDirname = $root . '/payload';
        $dest = $root . '/extract-root';

        self::assertTrue(mkdir($payloadDirname . '/sub', 0755, true));
        self::assertTrue(mkdir($dest, 0755, true));
        self::assertNotFalse(file_put_contents($payloadDirname . '/sub/file.txt', 'contents'));
        // "sub/link" resolves to "extract-root/sub/file.txt" - inside $dest.
        self::assertTrue(symlink('file.txt', $payloadDirname . '/sub/link'));

        $zipFile = new ZipFile();
        $zipFile->addFromFinder((new Finder())->in($payloadDirname));
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $zipFile->openFile($this->outputFilename);
        $zipFile->extractTo($dest, null, [
            ZipOptions::EXTRACT_SYMLINKS => true,
        ], $extractedEntries);
        $zipFile->close();

        self::assertArrayHasKey($dest . '/sub/link', $extractedEntries);
        self::assertTrue(is_link($dest . '/sub/link'));
        self::assertSame('file.txt', (string) (new \SplFileInfo($dest . '/sub/link'))->getLinkTarget());
    }

    /**
     * The target must be resolved the way the operating system does it,
     * following the links that the same archive creates.
     *
     * @dataProvider provideEscapingSymlinks
     *
     * @param array<string, string> $links    link name => target
     * @param string[]              $rejected names of the links that must not be created
     *
     * @throws \Exception
     */
    public function testExtractSkipsSymlinkEscapingThroughOtherSymlink(array $links, array $rejected): void
    {
        self::skipTestForWindows();

        $dest = $this->outputDirname . '/extract-root';
        self::assertTrue(mkdir($dest, 0755, true));
        self::assertNotFalse(file_put_contents($this->outputDirname . '/secret.txt', 'secret'));

        $extractedEntries = $this->extractSymlinks($dest, $links);

        foreach (array_keys($links) as $name) {
            $created = !\in_array($name, $rejected, true);
            self::assertSame($created, is_link($dest . '/' . $name), $name);
            self::assertSame($created, isset($extractedEntries[$dest . '/' . $name]), $name);
        }

        // No created link may lead outside, even after another archive has
        // added the links that were missing.
        $this->extractSymlinks($dest, ['missing' => '.', 'd/missing' => '..']);

        foreach (array_keys($links) as $name) {
            $realPath = realpath($dest . '/' . $name);
            self::assertTrue(
                $realPath === false || strpos($realPath . '/', realpath($dest) . '/') === 0,
                $name . ' leads to ' . $realPath
            );
        }
    }

    /**
     * @return \Generator<string, array{array<string, string>, string[]}>
     */
    public function provideEscapingSymlinks(): \Generator
    {
        yield 'link is created before the one it goes through' => [
            ['d/e/f/l1' => '../../..', 'm' => 'd/e/f/l1/../secret.txt'],
            ['m'],
        ];
        yield 'link is created after the one it goes through' => [
            ['z' => 'd/e/..', 'a' => 'z/../../secret.txt'],
            ['a'],
        ];
        yield 'chain of links' => [
            ['a' => 'b', 'b' => 'c', 'c' => '.', 'x' => 'a/../secret.txt'],
            ['x'],
        ];
        yield 'target goes through a missing component' => [
            ['m' => 'missing/../secret.txt', 'n' => 'd/missing/../../secret.txt'],
            ['m', 'n'],
        ];
        yield 'link refers to itself' => [
            ['m' => 'm/../secret.txt'],
            ['m'],
        ];
        yield 'escaping link is not used by others' => [
            ['a' => 'b/secret.txt', 'b' => '..'],
            ['b'],
        ];
        yield 'plain parent traversal' => [
            ['m' => 'd/../../secret.txt'],
            ['m'],
        ];
    }

    /**
     * Links that stay inside the root keep working, including the ones that
     * go through other links and that are created in any order.
     *
     * @throws \Exception
     */
    public function testExtractCreatesSymlinksThroughOtherSymlinks(): void
    {
        self::skipTestForWindows();

        $dest = $this->outputDirname . '/extract-root';
        self::assertTrue(mkdir($dest, 0755, true));

        $links = [
            'a' => 'z/../keep.txt',
            'b' => 'a',
            'c' => 'd/./e//keep.txt',
            'd/up' => '../d/e/keep.txt',
            'dangling' => 'd/no-such-file',
            'outside-and-back' => '../extract-root/d/e/keep.txt',
            'root' => '.',
            'z' => 'd/e/f',
        ];
        $extractedEntries = $this->extractSymlinks($dest, $links);

        foreach ($links as $name => $target) {
            self::assertTrue(is_link($dest . '/' . $name), $name);
            self::assertSame($target, readlink($dest . '/' . $name));
            self::assertArrayHasKey($dest . '/' . $name, $extractedEntries);
        }

        foreach (['a', 'b', 'c', 'd/up', 'outside-and-back'] as $name) {
            self::assertStringEqualsFile($dest . '/' . $name, 'keep', $name);
        }
    }

    /**
     * Links created by an earlier extraction are followed too.
     *
     * @throws \Exception
     */
    public function testExtractFollowsExistingSymlinks(): void
    {
        self::skipTestForWindows();

        $dest = $this->outputDirname . '/extract-root';
        self::assertTrue(mkdir($dest . '/d', 0755, true));
        self::assertTrue(symlink($this->outputDirname, $dest . '/external'));
        self::assertTrue(symlink('.', $dest . '/internal'));

        $this->extractSymlinks($dest, [
            'x' => 'external/secret.txt',
            'y' => 'internal/../secret.txt',
            'z' => 'internal/d/e/keep.txt',
        ]);

        self::assertFalse(is_link($dest . '/x'));
        self::assertFalse(is_link($dest . '/y'));
        self::assertStringEqualsFile($dest . '/z', 'keep');
    }

    /**
     * A link must not be created through an existing dangling link, because
     * its target has been checked for another directory.
     *
     * @throws \Exception
     */
    public function testExtractDoesNotReplaceExistingDanglingSymlink(): void
    {
        self::skipTestForWindows();

        $dest = $this->outputDirname . '/extract-root';
        self::assertTrue(mkdir($dest, 0755, true));

        $this->extractSymlinks($dest, ['d/e/link' => '../../new']);
        self::assertTrue(is_link($dest . '/d/e/link'));

        $extractedEntries = $this->extractSymlinks($dest, ['d/e/link' => '../../secret.txt']);
        self::assertArrayNotHasKey($dest . '/d/e/link', $extractedEntries);
        self::assertSame('../../new', readlink($dest . '/d/e/link'));
        self::assertFalse(is_link($dest . '/new'));
    }

    /**
     * @param array<string, string> $links link name => target
     *
     * @throws \Exception
     *
     * @return array<string, mixed> extracted entries
     */
    private function extractSymlinks(string $dest, array $links): array
    {
        $entries = [
            ['name' => 'd/e/keep.txt', 'data' => 'keep'],
            ['name' => 'd/e/f/keep.txt', 'data' => 'keep'],
        ];

        foreach ($links as $name => $target) {
            $entries[] = ['name' => $name, 'data' => $target, 'unixMode' => 0120777];
        }

        $zipFile = new ZipFile();
        $zipFile->openFromString(RawZipBuilder::build($entries));
        $zipFile->extractTo($dest, null, [ZipOptions::EXTRACT_SYMLINKS => true], $extractedEntries);
        $zipFile->close();

        return $extractedEntries;
    }
}
