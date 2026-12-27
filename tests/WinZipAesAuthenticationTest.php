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
use PhpZip\Model\Extra\Fields\WinZipAesExtraField;
use PhpZip\ZipFile;

/**
 * An entry encrypted with WinZip AES must never be returned without a check
 * of its authentication code.
 *
 * @internal
 *
 * @small
 */
final class WinZipAesAuthenticationTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    /** Salt of AES-256 and the password verifier. */
    private const HEADER_SIZE = 18;

    private const CD_CRC_POS = 16;

    private const CD_COMPRESSED_SIZE_POS = 20;

    private const CD_UNCOMPRESSED_SIZE_POS = 24;

    /**
     * @dataProvider provideCompressedSizeDelta
     *
     * @throws ZipException
     */
    public function testTamperedAe2EntryWithChangedCompressedSize(int $delta): void
    {
        $archive = $this->createArchive('amount=100;ok');
        self::assertFalse($this->isVendorVersion1($archive));
        $archive = $this->tamperAmount($archive, 'amount=100;ok');
        $archive = $this->addToCentralDirectoryField($archive, self::CD_COMPRESSED_SIZE_POS, $delta);

        $this->expectException(ZipAuthenticationException::class);
        $this->read($archive);
    }

    /**
     * The attacker can recalculate the CRC-32 of an AE-1 entry, because the
     * checksum is linear and the cipher is a stream cipher.
     *
     * @dataProvider provideCompressedSizeDelta
     *
     * @throws ZipException
     */
    public function testTamperedAe1EntryWithPatchedCrc(int $delta): void
    {
        $contents = 'transfer amount=100 to account A';
        $archive = $this->createArchive($contents);
        self::assertTrue($this->isVendorVersion1($archive));
        $archive = $this->tamperAmount($archive, $contents);
        $cdPos = strpos($archive, "PK\x01\x02");
        $archive = substr_replace(
            $archive,
            pack('V', crc32(str_replace('100', '999', $contents))),
            $cdPos + self::CD_CRC_POS,
            4
        );
        $archive = $this->addToCentralDirectoryField($archive, self::CD_COMPRESSED_SIZE_POS, $delta);

        $this->expectException(ZipAuthenticationException::class);
        $this->read($archive);
    }

    /**
     * @return \Generator<string, array{int}>
     */
    public function provideCompressedSizeDelta(): \Generator
    {
        yield 'intact size' => [0];
        yield 'inflated beyond the archive' => [100000];
        yield 'inflated by one byte' => [1];
        yield 'reduced by a part of the footer' => [-1];
        yield 'reduced by the footer' => [-10];
    }

    /**
     * The footer of these entries is split between two reads of 8192 bytes
     * or falls entirely into the second one.
     *
     * @throws ZipException
     */
    public function testFooterOnReadBoundary(): void
    {
        for ($length = 8160; $length <= 8180; $length++) {
            $contents = str_repeat('b', $length);
            $archive = $this->createArchive($contents);
            self::assertSame($contents, $this->read($archive), 'length ' . $length);

            $footerPos = $this->getDataOffset($archive) + self::HEADER_SIZE + $length;
            $archive[$footerPos] = $archive[$footerPos] ^ "\x01";

            try {
                $this->read($archive);
                self::fail('Corrupted authentication code was accepted, length ' . $length);
            } catch (ZipAuthenticationException $e) {
                self::assertStringContainsString('tampered', $e->getMessage());
            }
        }
    }

    /**
     * @dataProvider provideCompressionMethods
     *
     * @throws ZipException
     */
    public function testReducedUncompressedSizeDoesNotSkipAuthentication(int $compressionMethod): void
    {
        foreach ([-1, -30000] as $delta) {
            $archive = $this->createArchive(str_repeat('0123456789', 3000), $compressionMethod);
            $offset = $this->getDataOffset($archive) + self::HEADER_SIZE;
            // Corrupt the tail of the encrypted data.
            $cdPos = strpos($archive, "PK\x01\x02");
            $compressedSize = unpack('V', substr($archive, $cdPos + self::CD_COMPRESSED_SIZE_POS, 4))[1];
            $lastPos = $offset + $compressedSize - self::HEADER_SIZE - 11;
            $archive[$lastPos] = $archive[$lastPos] ^ "\x01";
            $archive = $this->addToCentralDirectoryField($archive, self::CD_UNCOMPRESSED_SIZE_POS, $delta);

            try {
                $this->read($archive);
                self::fail('Entry was not authenticated, delta ' . $delta);
            } catch (ZipAuthenticationException $e) {
                self::assertStringContainsString('tampered', $e->getMessage());
            }
        }
    }

    /**
     * The attacker does not have to touch the encrypted data to cut the
     * contents, the size and the CRC are stored unencrypted. The CRC of
     * nothing is always known.
     *
     * @dataProvider provideReducedSizes
     *
     * @throws ZipException
     */
    public function testReducedUncompressedSizeDoesNotCutContents(
        int $compressionMethod,
        int $vendorVersion,
        int $size
    ): void {
        $contents = str_repeat('0123456789', 5000);
        $archive = $this->createArchive($contents, $compressionMethod);
        $cdPos = strpos($archive, "PK\x01\x02");
        $crc = $vendorVersion === 2 ? 0 : crc32(substr($contents, 0, $size));
        $archive = substr_replace($archive, pack('V', $crc), $cdPos + self::CD_CRC_POS, 4);
        $archive = substr_replace($archive, pack('V', $size), $cdPos + self::CD_UNCOMPRESSED_SIZE_POS, 4);

        // the vendor version in the extra field of the central directory
        $archive = substr_replace(
            $archive,
            pack('v', $vendorVersion),
            strpos($archive, "\x01\x99\x07\x00", $cdPos) + 4,
            2
        );

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('contains more data than the declared ' . $size . ' bytes');
        $this->read($archive);
    }

    /**
     * @return \Generator<string, array{int, int, int}>
     */
    public function provideReducedSizes(): \Generator
    {
        $compressionMethods = [
            'stored' => ZipCompressionMethod::STORED,
            'deflated' => ZipCompressionMethod::DEFLATED,
        ];

        if (\extension_loaded('bz2')) {
            $compressionMethods['bzip2'] = ZipCompressionMethod::BZIP2;
        }

        foreach ($compressionMethods as $name => $compressionMethod) {
            foreach ([1, 2] as $vendorVersion) {
                foreach ([0, 100, 49999] as $size) {
                    yield \sprintf('%s, AE-%d, %d bytes', $name, $vendorVersion, $size) => [
                        $compressionMethod,
                        $vendorVersion,
                        $size,
                    ];
                }
            }
        }
    }

    /**
     * @return \Generator<string, array{int}>
     */
    public function provideCompressionMethods(): \Generator
    {
        yield 'stored' => [ZipCompressionMethod::STORED];
        yield 'deflated' => [ZipCompressionMethod::DEFLATED];
    }

    /**
     * @dataProvider provideCompressionMethods
     *
     * @throws ZipException
     * @throws \Exception
     */
    public function testValidEntries(int $compressionMethod): void
    {
        foreach ([1, 15, 16, 17, 8192, 8193, 100000] as $length) {
            $contents = random_bytes($length);
            self::assertSame(
                md5($contents),
                md5($this->read($this->createArchive($contents, $compressionMethod))),
                'length ' . $length
            );
        }
    }

    /**
     * @throws ZipException
     */
    public function testInvalidPasswordMessage(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString($this->createArchive('contents'));
        $zipFile->setReadPassword('wrong');

        $this->expectException(ZipAuthenticationException::class);
        $this->expectExceptionMessage('Invalid password');
        $zipFile->getEntryContents('a');
    }

    /**
     * @throws ZipException
     */
    private function createArchive(
        string $contents,
        int $compressionMethod = ZipCompressionMethod::STORED
    ): string {
        $zipFile = new ZipFile();
        $zipFile->addFromString('a', $contents, $compressionMethod);
        $zipFile->setPasswordEntry('a', self::PASSWORD, ZipEncryptionMethod::WINZIP_AES_256);

        try {
            return $zipFile->outputAsString();
        } finally {
            $zipFile->close();
        }
    }

    /**
     * @throws ZipException
     */
    private function read(string $archive): string
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString($archive);
        $zipFile->setReadPassword(self::PASSWORD);

        return $zipFile->getEntryContents('a');
    }

    /**
     * @throws ZipException
     */
    private function isVendorVersion1(string $archive): bool
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString($archive);
        /** @var WinZipAesExtraField $extraField */
        $extraField = $zipFile->getEntry('a')->getExtraField(WinZipAesExtraField::HEADER_ID);

        return $extraField->isV1();
    }

    private function getDataOffset(string $archive): int
    {
        $header = unpack('vname/vextra', substr($archive, 26, 4));

        return 30 + $header['name'] + $header['extra'];
    }

    private function tamperAmount(string $archive, string $contents): string
    {
        $amountPos = $this->getDataOffset($archive) + self::HEADER_SIZE + strpos($contents, '100');

        for ($i = 0; $i < 3; $i++) {
            $archive[$amountPos + $i] = $archive[$amountPos + $i] ^ '100'[$i] ^ '999'[$i];
        }

        return $archive;
    }

    private function addToCentralDirectoryField(string $archive, int $fieldPos, int $delta): string
    {
        $pos = strpos($archive, "PK\x01\x02") + $fieldPos;
        $value = unpack('V', substr($archive, $pos, 4))[1];

        return substr_replace($archive, pack('V', $value + $delta), $pos, 4);
    }
}
