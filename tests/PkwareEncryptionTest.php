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
 * Traditional PKWARE encryption of archives made by other programs,
 * checked with the unzip and 7z binaries.
 *
 * @internal
 *
 * @small
 */
final class PkwareEncryptionTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    protected function setUp(): void
    {
        parent::setUp();

        if (\PHP_INT_SIZE === 4) {
            self::markTestSkipped('Traditional PKWARE Encryption is not supported in 32-bit PHP.');
        }
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
    }

    /**
     * @dataProvider provideArchivers
     *
     * @throws ZipException
     */
    public function testSetPasswordForExistingEntries(string $archiver): void
    {
        $contents = $this->createArchive($archiver);

        $zipFile = new ZipFile();
        $zipFile->openFile($this->outputFilename);
        $zipFile->setPassword(self::PASSWORD, ZipEncryptionMethod::PKWARE);
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $this->assertReadable($contents);
    }

    /**
     * An encrypted entry is copied as is, so the header must keep the flag
     * that tells which check byte the original archiver has used.
     *
     * @dataProvider provideArchivers
     *
     * @throws ZipException
     */
    public function testCopyEncryptedEntries(string $archiver): void
    {
        $contents = $this->createArchive($archiver, self::PASSWORD);

        $zipFile = new ZipFile();
        $zipFile->openFile($this->outputFilename);
        $zipFile->setArchiveComment('comment');
        $zipFile->saveAsFile($this->outputFilename);
        $zipFile->close();

        $this->assertReadable($contents);
    }

    /**
     * @dataProvider provideArchivers
     *
     * @throws ZipException
     */
    public function testChangeTimeOfEncryptedEntries(string $archiver): void
    {
        $contents = $this->createArchive($archiver, self::PASSWORD);
        $time = mktime(3, 4, 6, 1, 2, 2020);

        $zipFile = new ZipFile();
        $zipFile->openFile($this->outputFilename);
        $zipFile->setReadPassword(self::PASSWORD);

        foreach ($zipFile->getEntries() as $entry) {
            // the new time must differ in the byte that is used by the check
            self::assertNotSame(
                ($entry->getDosTime() >> 8) & 0xFF,
                ((clone $entry)->setTime($time)->getDosTime() >> 8) & 0xFF
            );
            $entry->setTime($time);
        }
        $zipFile->saveAsFile($this->outputFilename);

        self::assertSame($time, $zipFile->getEntry('big.txt')->getTime());
        $zipFile->close();

        $this->assertReadable($contents);
    }

    /**
     * The entry cannot be encrypted again without the password, and a copy
     * would be rejected by every reader.
     *
     * @throws ZipException
     */
    public function testChangeTimeOfEncryptedEntriesWithoutPassword(): void
    {
        $this->createArchive('php-zip', self::PASSWORD);

        $zipFile = new ZipFile();
        $zipFile->openFile($this->outputFilename);
        $entry = $zipFile->getEntry('big.txt');
        $entry->setDosTime($entry->getDosTime() ^ 0x0800);

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('Cannot get the password for entry big.txt');
        $zipFile->outputAsString();
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public function provideArchivers(): \Generator
    {
        yield 'zip' => ['zip'];
        yield '7z' => ['7z'];
        yield 'php-zip' => ['php-zip'];
    }

    /**
     * @throws ZipException
     *
     * @return array<string, string> contents of the entries
     */
    private function createArchive(string $archiver, ?string $password = null): array
    {
        $contents = [
            'big.txt' => str_repeat('large contents ', 3000),
            'small.txt' => 'hello world',
        ];

        foreach ($contents as $name => $data) {
            $filename = $this->outputDirname . '/' . $name;
            self::assertNotFalse(file_put_contents($filename, $data));
            self::assertTrue(touch($filename, mktime(12, 30, 0, 6, 15, 2021)));
        }

        if ($archiver === 'php-zip') {
            $zipFile = new ZipFile();
            $zipFile->addFile($this->outputDirname . '/big.txt', 'big.txt', ZipCompressionMethod::DEFLATED);
            $zipFile->addFile($this->outputDirname . '/small.txt', 'small.txt', ZipCompressionMethod::STORED);

            if ($password !== null) {
                $zipFile->setPassword($password, ZipEncryptionMethod::PKWARE);
            }
            $zipFile->saveAsFile($this->outputFilename);
            $zipFile->close();

            return $contents;
        }

        if (!self::existsProgram($archiver)) {
            self::markTestSkipped('Program ' . $archiver . ' is not installed');
        }

        $command = $archiver === 'zip' ? 'zip -q -X' : '7z a -tzip';

        if ($password !== null) {
            $command .= $archiver === 'zip'
                ? ' -P ' . escapeshellarg($password)
                : ' -mem=ZipCrypto -p' . escapeshellarg($password);
        }
        // the temporary directory may be on another drive in Windows
        $command = (\DIRECTORY_SEPARATOR === '\\' ? 'cd /d ' : 'cd ') . escapeshellarg($this->outputDirname) . ' && ' . $command
            . ' ' . escapeshellarg($this->outputFilename) . ' big.txt small.txt 2>&1';
        exec($command, $output, $returnCode);
        self::assertSame(0, $returnCode, implode(\PHP_EOL, $output));

        return $contents;
    }

    /**
     * @param array<string, string> $contents
     *
     * @throws ZipException
     */
    private function assertReadable(array $contents): void
    {
        $commands = [
            'unzip' => 'unzip -tqP ' . escapeshellarg(self::PASSWORD),
            '7z' => '7z t -p' . escapeshellarg(self::PASSWORD),
        ];

        foreach ($commands as $program => $command) {
            if (self::existsProgram($program)) {
                $output = [];
                exec($command . ' ' . escapeshellarg($this->outputFilename) . ' 2>&1', $output, $returnCode);
                self::assertSame(0, $returnCode, implode(\PHP_EOL, $output));
            }
        }

        $zipFile = new ZipFile();
        $zipFile->openFile($this->outputFilename);
        $zipFile->setReadPassword(self::PASSWORD);

        foreach ($contents as $name => $data) {
            self::assertTrue($zipFile->getEntry($name)->isEncrypted());
            self::assertSame($data, $zipFile->getEntryContents($name));
        }
        $zipFile->close();
    }
}
