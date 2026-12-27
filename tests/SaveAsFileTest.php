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
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * @internal
 *
 * @small
 */
final class SaveAsFileTest extends ZipTestCase
{
    /**
     * @dataProvider provideCompressionMethods
     */
    public function testFailedSaveLeavesNoFiles(int $compressionMethod, ?string $password): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $filename = $this->outputDirname . '/archive.zip';
        self::assertNotFalse(file_put_contents($filename, 'previous contents'));

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('contents ', 5000));

        $zipFile = new ZipFile();
        $zipFile['first'] = 'contents';
        $zipFile->addFromStream($stream, 'broken', $compressionMethod);

        if ($password !== null) {
            $zipFile->setPassword($password);
        }
        ftruncate($stream, 20000);

        $exception = null;

        try {
            $zipFile->saveAsFile($filename);
        } catch (ZipException $e) {
            $exception = $e;
        }

        self::assertNotNull($exception);
        self::assertStringContainsString('Unexpected end of data', $exception->getMessage());
        self::assertSame(['.', '..', 'archive.zip'], scandir($this->outputDirname));
        self::assertStringEqualsFile($filename, 'previous contents');
    }

    /**
     * @return \Generator<string, array{int, string|null}>
     */
    public function provideCompressionMethods(): \Generator
    {
        yield 'stored' => [ZipCompressionMethod::STORED, null];
        yield 'deflated' => [ZipCompressionMethod::DEFLATED, null];
        yield 'encrypted' => [ZipCompressionMethod::STORED, 'password'];
    }
}
