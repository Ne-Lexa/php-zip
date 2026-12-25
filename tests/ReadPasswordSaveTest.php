<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Constants\ZipCompressionLevel;
use PhpZip\Constants\ZipEncryptionMethod;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * Saving an encrypted archive after the read password has been set.
 *
 * @internal
 *
 * @small
 */
final class ReadPasswordSaveTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    protected function setUp(): void
    {
        parent::setUp();

        if (\PHP_INT_SIZE === 4) {
            self::markTestSkipped('Traditional PKWARE Encryption is not supported in 32-bit PHP.');
        }
    }

    /**
     * @dataProvider provideEncryptionMethods
     *
     * @throws ZipException
     */
    public function testEntriesStayEncrypted(int $encryptionMethod): void
    {
        $zipFile = $this->openEncrypted($encryptionMethod);
        $zipFile->setReadPassword(self::PASSWORD);
        $zipFile['new'] = 'new contents';
        $zipFile = $this->save($zipFile);

        self::assertFalse($zipFile->getEntry('new')->isEncrypted());
        self::assertSame('new contents', $zipFile['new']);
        $this->assertEntry($zipFile, 'a', $encryptionMethod, self::PASSWORD);
        $this->assertEntry($zipFile, 'b', $encryptionMethod, self::PASSWORD);
    }

    /**
     * @dataProvider provideEncryptionMethods
     *
     * @throws ZipException
     */
    public function testReadPasswordForOneEntry(int $encryptionMethod): void
    {
        $zipFile = $this->openEncrypted($encryptionMethod);
        $zipFile->setReadPasswordEntry('a', self::PASSWORD);
        $zipFile = $this->save($zipFile);

        $this->assertEntry($zipFile, 'a', $encryptionMethod, self::PASSWORD);
        $this->assertEntry($zipFile, 'b', $encryptionMethod, self::PASSWORD);
    }

    /**
     * The entry has to be decrypted and encrypted again.
     *
     * @dataProvider provideEncryptionMethods
     *
     * @throws ZipException
     */
    public function testRecompressedAndRenamedEntries(int $encryptionMethod): void
    {
        $zipFile = $this->openEncrypted($encryptionMethod);
        $zipFile->rename('b', 'c');
        $zipFile->setReadPassword('wrong');
        $zipFile->setReadPassword(self::PASSWORD);
        $zipFile->setCompressionLevel(ZipCompressionLevel::MAXIMUM);
        $zipFile = $this->save($zipFile);

        $this->assertEntry($zipFile, 'a', $encryptionMethod, self::PASSWORD);
        $this->assertEntry($zipFile, 'c', $encryptionMethod, self::PASSWORD);
    }

    /**
     * @dataProvider provideEncryptionMethods
     *
     * @throws ZipException
     */
    public function testWritePasswordHasPriority(int $encryptionMethod): void
    {
        $zipFile = $this->openEncrypted($encryptionMethod);
        // The read password must not replace the new one, whatever the order.
        $zipFile->setPasswordEntry('a', 'new password');
        $zipFile->setReadPassword(self::PASSWORD);
        $zipFile->setPasswordEntry('b', 'other password');
        $zipFile = $this->save($zipFile);

        $this->assertEntry($zipFile, 'a', $encryptionMethod, 'new password');
        $this->assertEntry($zipFile, 'b', $encryptionMethod, 'other password');
    }

    /**
     * @dataProvider provideEncryptionMethods
     *
     * @throws ZipException
     */
    public function testDisableEncryption(int $encryptionMethod): void
    {
        $zipFile = $this->openEncrypted($encryptionMethod);
        $zipFile->disableEncryptionEntry('a');
        $zipFile->setReadPassword(self::PASSWORD);
        $zipFile->disableEncryptionEntry('b');
        $zipFile = $this->save($zipFile);

        foreach (['a', 'b'] as $name) {
            self::assertFalse($zipFile->getEntry($name)->isEncrypted());
            self::assertSame($this->getContents($name), $zipFile[$name]);
        }
    }

    /**
     * @return \Generator<string, array{int}>
     */
    public function provideEncryptionMethods(): \Generator
    {
        yield 'PKWARE' => [ZipEncryptionMethod::PKWARE];
        yield 'AES-256' => [ZipEncryptionMethod::WINZIP_AES_256];
    }

    private function getContents(string $name): string
    {
        return str_repeat('contents of ' . ($name === 'c' ? 'b' : $name) . ' ', 100);
    }

    /**
     * @throws ZipException
     */
    private function openEncrypted(int $encryptionMethod): ZipFile
    {
        $zipFile = new ZipFile();
        $zipFile['a'] = $this->getContents('a');
        $zipFile['b'] = $this->getContents('b');
        $zipFile->setPassword(self::PASSWORD, $encryptionMethod);

        return (new ZipFile())->openFromString($zipFile->outputAsString());
    }

    /**
     * @throws ZipException
     */
    private function save(ZipFile $zipFile): ZipFile
    {
        return (new ZipFile())->openFromString($zipFile->outputAsString());
    }

    /**
     * @throws ZipException
     */
    private function assertEntry(ZipFile $zipFile, string $name, int $encryptionMethod, string $password): void
    {
        self::assertTrue($zipFile->getEntry($name)->isEncrypted());
        self::assertSame($encryptionMethod, $zipFile->getEntry($name)->getEncryptionMethod());
        $zipFile->setReadPasswordEntry($name, $password);
        self::assertSame($this->getContents($name), $zipFile[$name]);
    }
}
