<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Model\ZipContainer;
use PhpZip\Model\ZipEntry;
use PhpZip\ZipFile;

/**
 * PHP converts numeric array keys to integers, so an entry named "1" has
 * an integer key in the container.
 *
 * @internal
 *
 * @small
 */
final class NumericEntryNameTest extends ZipTestCase
{
    private ZipFile $zipFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zipFile = new ZipFile();
        $this->zipFile->addFromString('1', 'one');
        $this->zipFile->addFromString('2024', 'year');
        $this->zipFile->addFromString('a.txt', 'text');
    }

    protected function tearDown(): void
    {
        $this->zipFile->close();

        parent::tearDown();
    }

    public function testExtractAll(): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $this->zipFile->extractTo($this->outputDirname);

        self::assertStringEqualsFile($this->outputDirname . '/1', 'one');
        self::assertStringEqualsFile($this->outputDirname . '/2024', 'year');
        self::assertStringEqualsFile($this->outputDirname . '/a.txt', 'text');
    }

    public function testExtractSelected(): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $this->zipFile->extractTo($this->outputDirname, ['1']);

        self::assertStringEqualsFile($this->outputDirname . '/1', 'one');
        self::assertFileDoesNotExist($this->outputDirname . '/2024');
    }

    public function testIterate(): void
    {
        $entries = [];

        foreach ($this->zipFile as $name => $contents) {
            self::assertIsString($name);
            $entries[] = [$name, $contents];
        }
        self::assertSame([['1', 'one'], ['2024', 'year'], ['a.txt', 'text']], $entries);
    }

    public function testArrayAccess(): void
    {
        self::assertTrue(isset($this->zipFile[1]));
        self::assertSame('one', $this->zipFile[1]);
        unset($this->zipFile[1]);
        self::assertSame(['2024', 'a.txt'], $this->zipFile->getListFiles());
    }

    public function testDeleteByRegex(): void
    {
        $this->zipFile->deleteFromRegex('~^\d+$~');
        self::assertSame(['a.txt'], $this->zipFile->getListFiles());

        $container = new ZipContainer();
        $container->addEntry(new ZipEntry('1'));
        $container->addEntry(new ZipEntry('a.txt'));
        self::assertCount(1, $container->deleteByRegex('~^\d+$~'));
        self::assertCount(1, $container);
    }
}
