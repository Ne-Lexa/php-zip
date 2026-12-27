<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests\SlowTests;

use PhpZip\Constants\DosCodePage;
use PhpZip\Constants\ZipCompressionLevel;
use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\Constants\ZipOptions;
use PhpZip\Tests\ZipTestCase;
use PhpZip\ZipFile;

/**
 * @internal
 *
 * @large
 */
final class Zip64CharsetTest extends ZipTestCase
{
    /**
     * The sizes in the local header are updated after the data is written, and
     * their position depends on the length of the name in the archive. A name
     * in a DOS charset is shorter than in UTF-8.
     */
    public function testLargeEntryWithDosCharset(): void
    {
        if (\PHP_INT_SIZE === 4) {
            self::markTestSkipped('Only for 64-bit systems.');
        }

        $name = 'Большой файл.txt';
        $rawName = DosCodePage::fromUTF8($name, DosCodePage::CP_CYRILLIC_RUSSIAN);
        $size = 0xFFFFFFFF + 1000;

        // the file is sparse and does not use the disk space
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $filename = $this->outputDirname . '/source';
        $handle = fopen($filename, 'w+b');
        self::assertTrue(ftruncate($handle, $size));
        fclose($handle);

        $zipFile = new ZipFile();
        $zipFile->addFile($filename, $name, ZipCompressionMethod::DEFLATED);
        $entry = $zipFile->getEntry($name);
        $entry->setCompressionLevel(ZipCompressionLevel::SUPER_FAST);
        $entry->setCharset(DosCodePage::CP_CYRILLIC_RUSSIAN);
        $entry->enableUtf8Name(false);
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $zipFile->openFile($this->outputFilename, [ZipOptions::CHARSET => DosCodePage::CP_CYRILLIC_RUSSIAN]);
        self::assertSame([$name], $zipFile->getListFiles());
        $compressedSize = $zipFile->getEntry($name)->getCompressedSize();
        self::assertSame($size, $zipFile->getEntry($name)->getUncompressedSize());
        $zipFile->close();

        $header = (string) file_get_contents($this->outputFilename, false, null, 0, 30 + \strlen($rawName) + 20);
        self::assertSame(
            $rawName . pack('vvPP', 1, 16, $size, $compressedSize),
            substr($header, 30)
        );
    }
}
