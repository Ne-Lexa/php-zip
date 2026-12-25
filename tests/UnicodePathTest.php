<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Constants\ZipEncryptionMethod;
use PhpZip\Constants\ZipPlatform;
use PhpZip\Model\Extra\Fields\UnicodePathExtraField;
use PhpZip\Model\ZipEntry;
use PhpZip\ZipFile;

/**
 * The Info-ZIP Unicode Path extra field (0x7075) replaces the raw header name.
 * The entry name and the container key must always be the same, otherwise an
 * application validates one name and extractTo() writes another one.
 *
 * @internal
 *
 * @small
 */
final class UnicodePathTest extends ZipTestCase
{
    /**
     * Builds an archive whose only entry has a Unicode Path extra field.
     */
    private static function createArchive(
        string $rawName,
        string $unicodePath,
        ?int $crc32 = null,
        ?callable $configure = null
    ): string {
        $zipFile = new ZipFile();
        $zipFile->addFromString($rawName, 'contents');
        $entry = $zipFile->getEntry($rawName);
        $entry->addExtraField(new UnicodePathExtraField($crc32 ?? crc32($rawName), $unicodePath));

        if ($configure !== null) {
            $configure($entry);
        }
        $data = $zipFile->outputAsString();
        $zipFile->close();

        return $data;
    }

    private static function assertSingleEntry(string $expectedName, ZipFile $zipFile): void
    {
        self::assertSame([$expectedName], $zipFile->getListFiles());
        self::assertSame($expectedName, $zipFile->getEntry($expectedName)->getName());
    }

    /**
     * @dataProvider provideAcceptedPaths
     */
    public function testValidatedNameIsExtractedName(string $rawName, string $unicodePath, string $expectedName): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));

        $zipFile = new ZipFile();
        $zipFile->openFromString(self::createArchive($rawName, $unicodePath));
        self::assertSingleEntry($expectedName, $zipFile);

        $zipFile->extractTo($this->outputDirname);
        self::assertStringEqualsFile($this->outputDirname . '/' . $expectedName, 'contents');
        self::assertFileDoesNotExist($this->outputDirname . '/' . $rawName);
        $zipFile->close();
    }

    public function provideAcceptedPaths(): iterable
    {
        yield 'different extension' => ['readme.txt', 'shell.php', 'shell.php'];
        yield 'non-ASCII name' => ['____.txt', 'файл.txt', 'файл.txt'];
        yield 'backslash separator' => ['dir/readme.txt', 'other\\shell.php', 'other/shell.php'];
    }

    /**
     * @dataProvider provideIgnoredPaths
     */
    public function testIgnoredUnicodePath(string $rawName, string $unicodePath, ?int $crc32 = null): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(self::createArchive($rawName, $unicodePath, $crc32));
        self::assertSingleEntry($rawName, $zipFile);
        $zipFile->close();
    }

    public function provideIgnoredPaths(): iterable
    {
        yield 'stale checksum' => ['readme.txt', 'shell.php', 1];
        yield 'empty path' => ['readme.txt', ''];
        yield 'different depth' => ['readme.txt', 'dir/shell.php'];
        yield 'different depth hidden by a leading slash' => ['dir/readme.txt', '/shell.php'];
        yield 'only a slash' => ['dir/', '/'];
        yield 'file turned into a directory' => ['dir/readme.txt', 'shell/'];
        yield 'directory turned into a file' => ['dir/sub/', 'dir/sub/shell.php'];
    }

    public function testFileContentsAreExtractedWhenPathNamesDirectory(): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));

        $zipFile = new ZipFile();
        $zipFile->openFromString(self::createArchive('dir/readme.txt', 'shell/'));
        $zipFile->extractTo($this->outputDirname);
        self::assertStringEqualsFile($this->outputDirname . '/dir/readme.txt', 'contents');
        self::assertDirectoryDoesNotExist($this->outputDirname . '/shell');
        $zipFile->close();
    }

    public function testAttributesArePreserved(): void
    {
        $data = self::createArchive('run.txt', 'run.sh', null, static function (ZipEntry $entry): void {
            $entry->setUnixMode(0100755);
        });

        $zipFile = new ZipFile();
        $zipFile->openFromString($data);
        $entry = $zipFile->getEntry('run.sh');
        self::assertSame(ZipPlatform::OS_UNIX, $entry->getCreatedOS());
        self::assertSame(0100755, $entry->getUnixMode());
        $zipFile->close();
    }

    /**
     * @dataProvider provideEncryptionMethods
     */
    public function testReadEncryptedEntry(int $encryptionMethod): void
    {
        $data = self::createArchive(
            'readme.txt',
            'файл.txt',
            null,
            static function (ZipEntry $entry) use ($encryptionMethod): void {
                $entry->setPassword('secret', $encryptionMethod);
            }
        );

        $zipFile = new ZipFile();
        $zipFile->openFromString($data);
        $zipFile->setReadPassword('secret');
        self::assertSame('contents', $zipFile->getEntryContents('файл.txt'));
        $zipFile->close();
    }

    public function provideEncryptionMethods(): iterable
    {
        yield 'PKWARE' => [ZipEncryptionMethod::PKWARE];
        yield 'WinZip AES-256' => [ZipEncryptionMethod::WINZIP_AES_256];
    }

    public function testSaveArchive(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(self::createArchive('____.txt', 'файл.txt'));
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile->openFromString($data);
        self::assertSingleEntry('файл.txt', $zipFile);
        $entry = $zipFile->getEntry('файл.txt');
        self::assertTrue($entry->isUtf8Flag());
        self::assertFalse($entry->hasExtraField(UnicodePathExtraField::HEADER_ID));
        self::assertSame('contents', $zipFile->getEntryContents('файл.txt'));
        $zipFile->close();
    }

    public function testModifyEntry(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(self::createArchive('readme.txt', 'shell.php'));

        $zipFile->rename('shell.php', 'renamed.php');
        self::assertSingleEntry('renamed.php', $zipFile);

        $zipFile->unchangeAll();
        self::assertSingleEntry('shell.php', $zipFile);

        $zipFile->deleteFromRegex('~\.php$~');
        self::assertSame([], $zipFile->getListFiles());
        $zipFile->close();
    }
}
