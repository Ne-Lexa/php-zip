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
use PhpZip\Tests\Internal\ShortReadStream;
use PhpZip\ZipFile;

/**
 * Entries whose contents come from a stream.
 *
 * @internal
 *
 * @small
 */
final class StreamEntryTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    /**
     * @dataProvider provideWriteOptions
     *
     * @throws ZipException
     */
    public function testStreamWithShortReads(int $compressionMethod, ?int $encryptionMethod): void
    {
        $contents = random_bytes(20001);
        $zipFile = new ZipFile();
        $zipFile->addFromStream(ShortReadStream::open($contents), 'entry');
        $zipFile->getEntry('entry')->setCompressionMethod($compressionMethod);

        if ($encryptionMethod !== null) {
            $zipFile->setPassword(self::PASSWORD, $encryptionMethod);
        }

        self::assertSame($contents, $this->saveAndRead($zipFile));
    }

    /**
     * @return \Generator<string, array{int, int|null}>
     */
    public function provideWriteOptions(): \Generator
    {
        yield 'stored' => [ZipCompressionMethod::STORED, null];
        yield 'deflated' => [ZipCompressionMethod::DEFLATED, null];
        yield 'stored, AES' => [ZipCompressionMethod::STORED, ZipEncryptionMethod::WINZIP_AES_256];
        yield 'deflated, AES' => [ZipCompressionMethod::DEFLATED, ZipEncryptionMethod::WINZIP_AES_256];

        if (\PHP_INT_SIZE === 8) {
            yield 'stored, PKWARE' => [ZipCompressionMethod::STORED, ZipEncryptionMethod::PKWARE];
        }
    }

    /**
     * @throws ZipException
     */
    public function testStreamThatBecameShorter(): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('a', 1000));

        $zipFile = new ZipFile();
        $zipFile->addFromStream($stream, 'entry');
        ftruncate($stream, 100);

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('Unexpected end of data for entry "entry": read 100 of 1000 bytes.');
        $zipFile->outputAsString();
    }

    /**
     * @throws ZipException
     */
    private function saveAndRead(ZipFile $zipFile): string
    {
        $archive = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile = new ZipFile();
        $zipFile->openFromString($archive);
        $zipFile->setReadPassword(self::PASSWORD);

        try {
            return $zipFile->getEntryContents('entry');
        } finally {
            $zipFile->close();
        }
    }
}
