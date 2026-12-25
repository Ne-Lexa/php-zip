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
use PhpZip\Constants\ZipEncryptionMethod;
use PhpZip\Exception\ZipException;
use PhpZip\Tests\Internal\RawZipBuilder;
use PhpZip\Tests\Internal\ShortReadStream;
use PhpZip\ZipFile;

/**
 * Tests for reading the entry data from the source stream.
 *
 * @internal
 *
 * @small
 */
final class ZipEntryReadTest extends ZipTestCase
{
    /**
     * A tiny archive that declares a huge uncompressed size must fail as
     * soon as the data ends instead of looping up to the declared size.
     *
     * @throws ZipException
     */
    public function testHugeDeclaredSizeStopsAtEndOfData(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(RawZipBuilder::build([
            ['name' => 'a.txt', 'data' => 'x', 'size' => 2 ** 33],
        ]));

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('Unexpected end of data');
        $zipFile->getEntryContents('a.txt');
    }

    /**
     * @dataProvider provideEntryFormats
     *
     * @throws ZipException
     */
    public function testInflatedSizeThrowsZipException(int $compressionMethod, ?int $encryptionMethod): void
    {
        $contents = str_repeat('contents ', 10);
        $zipFile = new ZipFile();
        $zipFile->addFromString('a', $contents, $compressionMethod);

        if ($encryptionMethod !== null) {
            $zipFile->setPasswordEntry('a', 'password', $encryptionMethod);
        }
        // The data that follows the entry must not be read as its contents.
        $zipFile->addFromString('b', random_bytes(50000), ZipCompressionMethod::STORED);
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $sizePos = strpos($data, "PK\x01\x02") + 24;
        $data = substr_replace($data, pack('V', 1000000), $sizePos, 4);

        $zipFile->openFromString($data);
        $zipFile->setReadPassword('password');

        $this->expectException(ZipException::class);
        $zipFile->getEntryContents('a');
    }

    /**
     * @dataProvider provideEntryFormats
     *
     * @throws ZipException
     * @throws \Exception
     */
    public function testReadFromStreamWithShortReads(int $compressionMethod, ?int $encryptionMethod): void
    {
        $contents = random_bytes(20000) . str_repeat('hello ', 5000);
        $zipFile = new ZipFile();
        $zipFile->addFromString('a', $contents, $compressionMethod);

        if ($encryptionMethod !== null) {
            $zipFile->setPasswordEntry('a', 'password', $encryptionMethod);
        }
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile->openFromStream(ShortReadStream::open($data));
        $zipFile->setReadPassword('password');

        self::assertSame(md5($contents), md5($zipFile->getEntryContents('a')));
        $zipFile->close();
    }

    /**
     * @return \Generator<string, array{int, int|null}>
     */
    public function provideEntryFormats(): \Generator
    {
        yield 'stored' => [ZipCompressionMethod::STORED, null];
        yield 'deflated' => [ZipCompressionMethod::DEFLATED, null];
        yield 'stored, PKWARE' => [ZipCompressionMethod::STORED, ZipEncryptionMethod::PKWARE];
        yield 'deflated, PKWARE' => [ZipCompressionMethod::DEFLATED, ZipEncryptionMethod::PKWARE];
        yield 'stored, AES' => [ZipCompressionMethod::STORED, ZipEncryptionMethod::WINZIP_AES_256];
        yield 'deflated, AES' => [ZipCompressionMethod::DEFLATED, ZipEncryptionMethod::WINZIP_AES_256];
    }
}
