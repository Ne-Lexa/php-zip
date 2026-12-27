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
use PhpZip\Exception\ZipAuthenticationException;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * An encrypted entry has an encryption header even if it has no data.
 *
 * @internal
 *
 * @small
 */
final class EmptyEncryptedEntryTest extends ZipTestCase
{
    /**
     * @dataProvider provideMethods
     *
     * @throws ZipException
     */
    public function testEmptyEntry(int $encryptionMethod, int $compressionMethod, ?int $compressedSize): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('empty.txt', '', $compressionMethod);
        $zipFile->addFromString('file.txt', 'contents', $compressionMethod);
        $zipFile->setPassword('password', $encryptionMethod);
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        // the second time the data is copied, the third time it is encrypted again
        foreach (['password', 'password', 'new password'] as $i => $password) {
            $zipFile->openFile($this->outputFilename);
            $zipFile->setReadPassword('password');

            if ($compressedSize !== null) {
                self::assertSame($compressedSize, $zipFile->getEntry('empty.txt')->getCompressedSize());
            }
            self::assertSame(0, $zipFile->getEntry('empty.txt')->getUncompressedSize());
            self::assertSame('', $zipFile->getEntryContents('empty.txt'));
            self::assertSame('contents', $zipFile->getEntryContents('file.txt'));

            if ($i > 0) {
                $zipFile->setPassword($password, $encryptionMethod);
            }
            $zipFile->saveAsFile($this->outputFilename);
            $zipFile->close();
            self::assertCorrectZipArchive($this->outputFilename, $password);
        }
    }

    /**
     * @return \Generator<string, array{int, int, int|null}>
     */
    public function provideMethods(): \Generator
    {
        $headerSizes = [
            ZipEncryptionMethod::PKWARE => 12,
            // salt, password verifier, authentication code
            ZipEncryptionMethod::WINZIP_AES_128 => 8 + 2 + 10,
            ZipEncryptionMethod::WINZIP_AES_192 => 12 + 2 + 10,
            ZipEncryptionMethod::WINZIP_AES_256 => 16 + 2 + 10,
        ];

        foreach ($headerSizes as $method => $size) {
            $name = ZipEncryptionMethod::getEncryptionMethodName($method);
            yield $name . ', stored' => [$method, ZipCompressionMethod::STORED, $size];
            yield $name . ', deflated' => [$method, ZipCompressionMethod::DEFLATED, null];
        }
    }

    /**
     * @throws ZipException
     */
    public function testWrongPassword(): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('empty.txt', '', ZipCompressionMethod::STORED);
        $zipFile->setPassword('password');
        $zipFile->openFromString($zipFile->outputAsString());
        $zipFile->setReadPassword('wrong password');

        $this->expectException(ZipAuthenticationException::class);
        $zipFile->getEntryContents('empty.txt');
    }
}
