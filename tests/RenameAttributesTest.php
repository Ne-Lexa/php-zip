<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Constants\DosAttrs;
use PhpZip\Constants\ZipPlatform;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * @internal
 *
 * @small
 */
final class RenameAttributesTest extends ZipTestCase
{
    /**
     * @dataProvider provideModes
     *
     * @throws ZipException
     */
    public function testUnixModeIsKept(string $oldName, string $newName, int $mode): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString($oldName, '');
        $zipFile->getEntry($oldName)->setUnixMode($mode);
        $zipFile->openFromString($zipFile->outputAsString());
        $attributes = $zipFile->getEntry($oldName)->getExternalAttributes();

        $zipFile->rename($oldName, $newName);
        $zipFile->openFromString($zipFile->outputAsString());

        self::assertSame(decoct($mode), decoct($zipFile->getEntry($newName)->getUnixMode()));
        self::assertSame($attributes, $zipFile->getEntry($newName)->getExternalAttributes());
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public function provideModes(): \Generator
    {
        yield 'executable file' => ['run.sh', 'bin/run.sh', 0100755];
        yield 'private file' => ['key', 'key.pem', 0100600];
        yield 'symlink' => ['link', 'link2', 0120777];
        yield 'directory' => ['dir/', 'dir2/', 040700];
    }

    /**
     * @throws ZipException
     */
    public function testDosAttributesAreKept(): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('file', '');
        $attributes = DosAttrs::DOS_ARCHIVE | DosAttrs::DOS_SYSTEM;
        $zipFile->getEntry('file')->setCreatedOS(ZipPlatform::OS_DOS)->setExternalAttributes($attributes);
        $zipFile->rename('file', 'file2');

        self::assertSame($attributes, $zipFile->getEntry('file2')->getExternalAttributes());
    }

    /**
     * The mode contains the type of the entry, so it cannot be kept.
     *
     * @throws ZipException
     */
    public function testTypeIsChanged(): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('name', '');
        $zipFile->getEntry('name')->setUnixMode(0100600);
        $zipFile->rename('name', 'name/');

        self::assertTrue($zipFile->getEntry('name/')->isDirectory());
        self::assertSame(decoct(040755), decoct($zipFile->getEntry('name/')->getUnixMode()));
    }
}
