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
use PhpZip\ZipFile;

/**
 * Changes how an encrypted entry of an existing archive is stored.
 *
 * @internal
 *
 * @small
 */
final class ChangeEncryptedEntryTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    /**
     * @dataProvider provideChanges
     */
    public function testChange(
        int $oldEncryption,
        int $newEncryption,
        int $oldCompression,
        int $newCompression
    ): void {
        $contents = str_repeat('contents ', 1000);
        $zipFile = new ZipFile();
        $zipFile->addFromString('entry', $contents, $oldCompression);
        $zipFile->setPassword(self::PASSWORD, $oldEncryption);
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile->openFromString($data);
        $zipFile->setReadPassword(self::PASSWORD);

        if ($newEncryption !== $oldEncryption) {
            $zipFile->setPassword(self::PASSWORD, $newEncryption);
        }

        if ($newCompression !== $oldCompression) {
            $zipFile->setCompressionMethodEntry('entry', $newCompression);
        }
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        self::assertCorrectZipArchive($this->outputFilename, self::PASSWORD);

        $zipFile->openFile($this->outputFilename);
        $zipFile->setReadPassword(self::PASSWORD);
        $entry = $zipFile->getEntry('entry');
        self::assertSame($newEncryption, $entry->getEncryptionMethod());
        self::assertSame($newCompression, $entry->getCompressionMethod());
        self::assertSame($contents, $zipFile['entry']);
        $zipFile->close();
    }

    /**
     * @return \Generator<string, array{int, int, int, int}>
     */
    public function provideChanges(): \Generator
    {
        $encryptionMethods = [
            'AES-256' => ZipEncryptionMethod::WINZIP_AES_256,
            'AES-128' => ZipEncryptionMethod::WINZIP_AES_128,
            'PKWARE' => ZipEncryptionMethod::PKWARE,
        ];
        $compressionMethods = [
            'stored' => ZipCompressionMethod::STORED,
            'deflated' => ZipCompressionMethod::DEFLATED,
        ];

        if (\extension_loaded('bz2')) {
            $compressionMethods['bzip2'] = ZipCompressionMethod::BZIP2;
        }

        foreach ($encryptionMethods as $oldName => $old) {
            foreach ($encryptionMethods as $newName => $new) {
                if ($old !== $new) {
                    yield $oldName . ' to ' . $newName => [
                        $old, $new, ZipCompressionMethod::DEFLATED, ZipCompressionMethod::DEFLATED,
                    ];
                }
            }

            foreach ($compressionMethods as $fromName => $from) {
                foreach ($compressionMethods as $toName => $to) {
                    if ($from !== $to) {
                        yield $oldName . ', ' . $fromName . ' to ' . $toName => [$old, $old, $from, $to];
                    }
                }
            }
        }
    }
}
