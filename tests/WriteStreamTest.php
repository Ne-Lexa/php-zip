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
use PhpZip\ZipFile;

/**
 * Output streams that cannot be written as usual files.
 *
 * @internal
 *
 * @small
 */
final class WriteStreamTest extends ZipTestCase
{
    /**
     * PHP reports a full disk in the same way: a notice from fwrite().
     *
     * @dataProvider provideWriteOptions
     */
    public function testWriteError(int $compressionMethod, ?int $encryptionMethod): void
    {
        self::assertNotFalse(file_put_contents($this->outputFilename, ''));
        $stream = fopen($this->outputFilename, 'rb');

        $zipFile = $this->createZipFile($compressionMethod, $encryptionMethod);
        $handler = static fn (): bool => false;
        set_error_handler($handler);

        try {
            $zipFile->saveAsStream($stream);
            self::fail('An exception is expected');
        } catch (ZipException $e) {
            self::assertStringContainsString('Cannot write', $e->getMessage());
        } finally {
            self::assertSame($handler, set_error_handler(null));
            restore_error_handler();
            restore_error_handler();
            $zipFile->close();
        }
    }

    /**
     * Only the data of an entry does not fit on the disk.
     *
     * @dataProvider provideWriteOptions
     */
    public function testDiskFull(int $compressionMethod, ?int $encryptionMethod): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('The device /dev/full is required.');
        }

        $zipFile = $this->createZipFile($compressionMethod, $encryptionMethod);
        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('Cannot write');
        $zipFile->saveAsStream(fopen('/dev/full', 'wb'));
    }

    /**
     * @return \Generator<string, array{int, int|null}>
     */
    public function provideWriteOptions(): \Generator
    {
        foreach (['stored' => ZipCompressionMethod::STORED, 'deflated' => ZipCompressionMethod::DEFLATED] as $name => $method) {
            yield $name => [$method, null];
            yield $name . ', AES' => [$method, ZipEncryptionMethod::WINZIP_AES_256];
            yield $name . ', PKWARE' => [$method, ZipEncryptionMethod::PKWARE];
        }
    }

    private function createZipFile(int $compressionMethod, ?int $encryptionMethod): ZipFile
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('first', str_repeat('contents ', 5000), $compressionMethod);
        $zipFile->addFromString('second', str_repeat('data ', 5000), $compressionMethod);

        if ($encryptionMethod !== null) {
            $zipFile->setPassword('password', $encryptionMethod);
        }

        return $zipFile;
    }
}
