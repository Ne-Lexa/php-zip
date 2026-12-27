<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * Class Zip64Test.
 *
 * @internal
 *
 * @medium
 */
class Zip64Test extends ZipTestCase
{
    /**
     * Test support ZIP64 ext (slow test - normal).
     * Create > 65535 files in archive and open and extract to /dev/null.
     *
     * @throws ZipException
     */
    public function testOver65535FilesInZip(): void
    {
        if (\PHP_INT_SIZE === 4) { // php 32 bit
            static::markTestSkipped('Only php-64 bit.');
        }

        $countFiles = 0xFFFF + 1;

        $zipFile = new ZipFile();
        for ($i = 0; $i < $countFiles; $i++) {
            $zipFile->addFromString($i . '.txt', (string) $i, ZipCompressionMethod::STORED);
        }
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        static::assertCorrectZipArchive($this->outputFilename);

        $zipFile->openFile($this->outputFilename);
        static::assertSame($zipFile->count(), $countFiles);
        $i = 0;

        foreach ($zipFile as $entry => $content) {
            static::assertSame($entry, $i . '.txt');
            static::assertSame($content, (string) $i);
            $i++;
        }
        $zipFile->close();
    }

    /**
     * The value 65535 means that the number of entries is in the ZIP64 record.
     *
     * @dataProvider provideMaximumEntries
     *
     * @throws ZipException
     */
    public function testZip64RecordForNumberOfEntries(int $count, bool $zip64): void
    {
        if (\PHP_INT_SIZE === 4) { // php 32 bit
            static::markTestSkipped('Only php-64 bit.');
        }

        $zipFile = new ZipFile();

        for ($i = 0; $i < $count; $i++) {
            $zipFile->addFromString((string) $i, '', ZipCompressionMethod::STORED);
        }
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $end = file_get_contents($this->outputFilename, false, null, filesize($this->outputFilename) - 42);
        static::assertSame($zip64, strpos($end, "PK\6\7") === 0);
        static::assertCorrectZipArchive($this->outputFilename);

        $zipFile->openFile($this->outputFilename);
        static::assertCount($count, $zipFile);
        $zipFile->close();
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public function provideMaximumEntries(): array
    {
        return [
            '65534 entries' => [0xFFFF - 1, false],
            '65535 entries' => [0xFFFF, true],
        ];
    }
}
