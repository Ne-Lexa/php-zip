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
use PhpZip\IO\Filter\Cipher\WinZipAes\WinZipAesContext;
use PhpZip\IO\Filter\Cipher\WinZipAes\WinZipAesEncryptionStreamFilter;
use PhpZip\Model\Extra\Fields\WinZipAesExtraField;
use PhpZip\Model\ZipEntry;
use PhpZip\ZipFile;

/**
 * Checks the ciphers with other tools and at the boundaries of blocks.
 *
 * @internal
 *
 * @small
 */
final class StreamCipherTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    /**
     * @dataProvider provideEncryptionMethods
     */
    public function testLengths(int $encryptionMethod): void
    {
        foreach ([1, 15, 16, 17, 4095, 4096, 8191, 8192, 8193, 20011] as $length) {
            $contents = random_bytes($length);
            $zipFile = new ZipFile();
            $zipFile->addFromString('entry', $contents, ZipCompressionMethod::STORED);
            $zipFile->setPassword(self::PASSWORD, $encryptionMethod);
            $zipFile->saveAsFile($this->outputFilename);
            $zipFile->close();

            self::assertCorrectZipArchive($this->outputFilename, self::PASSWORD);

            $zipFile->openFile($this->outputFilename);
            $zipFile->setReadPassword(self::PASSWORD);
            self::assertSame($contents, $zipFile['entry']);
            $zipFile->close();
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public function provideEncryptionMethods(): array
    {
        return [
            'PKWARE' => [ZipEncryptionMethod::PKWARE],
            'AES-128' => [ZipEncryptionMethod::WINZIP_AES_128],
            'AES-192' => [ZipEncryptionMethod::WINZIP_AES_192],
            'AES-256' => [ZipEncryptionMethod::WINZIP_AES_256],
        ];
    }

    /**
     * The counter is little-endian and starts with 1, every block is
     * encrypted with the next value.
     */
    public function testWinZipAesKeyStream(): void
    {
        $salt = str_repeat('s', 16);
        $key = substr(hash_pbkdf2('sha1', self::PASSWORD, $salt, 1000, 66, true), 0, 32);
        $data = random_bytes(16 * 600 + 5);
        $expected = '';

        foreach (str_split($data, 16) as $index => $block) {
            $counter = pack('PP', $index + 1, 0);
            $expected .= openssl_encrypt($block, 'aes-256-ctr', $key, \OPENSSL_RAW_DATA, $counter);
        }

        $context = new WinZipAesContext(256, self::PASSWORD, $salt);
        self::assertSame(
            $expected,
            $context->encrypt(substr($data, 0, 16 * 3)) . $context->encrypt(substr($data, 16 * 3))
        );
        $context = new WinZipAesContext(256, self::PASSWORD, $salt);
        self::assertSame($data, $context->decryption($expected));
    }

    /**
     * The filter may receive parts that do not consist of whole blocks.
     */
    public function testWinZipAesEncryptionInSmallParts(): void
    {
        $contents = random_bytes(1000);
        $entry = new ZipEntry('entry');
        $entry->setCompressionMethod(ZipCompressionMethod::STORED);
        $entry->setUncompressedSize(\strlen($contents));
        $entry->setPassword(self::PASSWORD, ZipEncryptionMethod::WINZIP_AES_256);
        WinZipAesExtraField::create($entry);

        WinZipAesEncryptionStreamFilter::register();
        $stream = fopen('php://memory', 'w+b');
        $filter = stream_filter_append(
            $stream,
            WinZipAesEncryptionStreamFilter::FILTER_NAME,
            \STREAM_FILTER_WRITE,
            ['entry' => $entry, 'size' => \strlen($contents)]
        );

        foreach (str_split($contents, 7) as $part) {
            fwrite($stream, $part);
        }
        stream_filter_remove($filter);
        $encrypted = stream_get_contents($stream, -1, 0);
        fclose($stream);

        $context = WinZipAesContext::createFromHeader(256, self::PASSWORD, substr($encrypted, 0, 18));
        self::assertSame($contents, $context->decryption(substr($encrypted, 18, -10)));
        $context->checkAuthCode(substr($encrypted, -10));
    }
}
