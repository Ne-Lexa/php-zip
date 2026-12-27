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
use PhpZip\Constants\ZipOptions;
use PhpZip\Exception\InvalidArgumentException;
use PhpZip\Exception\ZipException;
use PhpZip\Tests\Internal\RawZipBuilder;
use PhpZip\ZipFile;

/**
 * @internal
 *
 * @small
 */
final class ExtractLimitsTest extends ZipTestCase
{
    /**
     * @dataProvider provideAllowed
     *
     * @throws ZipException
     */
    public function testWithinLimits(array $options, ?array $entries = null): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $zipFile = $this->createZipFile();
        $zipFile->extractTo($this->outputDirname, $entries, $options);

        self::assertStringEqualsFile($this->outputDirname . '/dir/a.txt', '12345');
    }

    /**
     * @return \Generator<string, array>
     */
    public function provideAllowed(): \Generator
    {
        yield 'no limits' => [[]];
        yield 'null' => [[ZipOptions::MAX_EXTRACTED_SIZE => null, ZipOptions::MAX_EXTRACTED_ENTRIES => null]];
        yield 'exact limits' => [[ZipOptions::MAX_EXTRACTED_SIZE => 8, ZipOptions::MAX_EXTRACTED_ENTRIES => 3]];
        yield 'only selected entries are counted' => [
            [ZipOptions::MAX_EXTRACTED_SIZE => 5, ZipOptions::MAX_EXTRACTED_ENTRIES => 1],
            ['dir/a.txt'],
        ];
    }

    /**
     * @dataProvider provideExceeded
     */
    public function testNothingIsExtractedWhenLimitIsExceeded(array $options, bool $saved): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $zipFile = $this->createZipFile();

        if ($saved) {
            $zipFile->openFromString($zipFile->outputAsString());
        }

        try {
            $zipFile->extractTo($this->outputDirname, null, $options);
            self::fail('The limit is ignored');
        } catch (ZipException $e) {
            self::assertStringContainsString('exceeds the limit', $e->getMessage());
        }
        self::assertSame(['.', '..'], scandir($this->outputDirname));
    }

    /**
     * @return \Generator<string, array{array, bool}>
     */
    public function provideExceeded(): \Generator
    {
        foreach ([false, true] as $saved) {
            $suffix = $saved ? ', opened archive' : ', new archive';
            yield 'size' . $suffix => [[ZipOptions::MAX_EXTRACTED_SIZE => 7], $saved];
            yield 'zero size' . $suffix => [[ZipOptions::MAX_EXTRACTED_SIZE => 0], $saved];
            yield 'entries' . $suffix => [[ZipOptions::MAX_EXTRACTED_ENTRIES => 2], $saved];
        }
    }

    /**
     * The sum of the declared sizes does not fit into an integer.
     */
    public function testHugeDeclaredSizes(): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $zipFile = new ZipFile();
        $zipFile->openFromString(RawZipBuilder::build([
            ['name' => 'a', 'data' => 'a', 'size' => \PHP_INT_MAX],
            ['name' => 'b', 'data' => 'b', 'size' => \PHP_INT_MAX],
        ]));

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('exceeds the limit');
        $zipFile->extractTo($this->outputDirname, null, [ZipOptions::MAX_EXTRACTED_SIZE => \PHP_INT_MAX]);
    }

    /**
     * An entry with a false small size must not bypass the limit.
     */
    public function testDeclaredSizeIsSmallerThanData(): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $zipFile = new ZipFile();
        $zipFile->addFromString('a', str_repeat('a', 100000));
        $zip = $zipFile->outputAsString();
        $position = strpos($zip, "PK\1\2");
        self::assertIsInt($position);
        $zipFile->openFromString(substr_replace($zip, pack('V', 10), $position + 24, 4));

        try {
            $zipFile->extractTo($this->outputDirname, null, [ZipOptions::MAX_EXTRACTED_SIZE => 10]);
            self::fail('The wrong size is ignored');
        } catch (ZipException $e) {
            self::assertFileDoesNotExist($this->outputDirname . '/a');
        }
    }

    /**
     * @dataProvider provideGrownData
     *
     * @throws ZipException
     */
    public function testDataHasGrownAfterItWasAdded(string $source, int $contentsSize, bool $isExtracted): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        file_put_contents($this->outputFilename, str_repeat('a', 5));
        $stream = fopen($this->outputFilename, 'r+b');
        self::assertIsResource($stream);

        $zipFile = new ZipFile();

        if ($source === 'file') {
            $zipFile->addFile($this->outputFilename, 'a');
        } else {
            $zipFile->addFromStream($stream, 'a');
        }

        if ($source === 'symlink') {
            $zipFile->getEntry('a')->setUnixMode(0120777);
        }
        file_put_contents($this->outputFilename, str_repeat('a', $contentsSize));

        try {
            $zipFile->extractTo($this->outputDirname, null, [ZipOptions::MAX_EXTRACTED_SIZE => 5]);
            self::assertTrue($isExtracted, 'The limit is ignored');
            self::assertStringEqualsFile($this->outputDirname . '/a', str_repeat('a', $contentsSize));
        } catch (ZipException $e) {
            self::assertFalse($isExtracted, $e->getMessage());
            self::assertSame(['.', '..'], scandir($this->outputDirname));
        }
    }

    /**
     * @return \Generator<string, array{string, int, bool}>
     */
    public function provideGrownData(): \Generator
    {
        foreach (['stream', 'file', 'symlink'] as $source) {
            yield $source . ', same size' => [$source, 5, true];
            yield $source . ', one more byte' => [$source, 6, false];
            yield $source . ', much more data' => [$source, 100000, false];
        }
    }

    /**
     * A target that has grown must not be loaded into memory.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testMemoryForGrownSymlink(): void
    {
        ini_set('memory_limit', '-1');
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $stream = tmpfile();
        self::assertIsResource($stream);
        fwrite($stream, 'target');

        $zipFile = new ZipFile();
        $zipFile->addFromStream($stream, 'link');
        $zipFile->getEntry('link')->setUnixMode(0120777);
        ftruncate($stream, 100 * 1024 * 1024);

        try {
            $zipFile->extractTo($this->outputDirname, null, [ZipOptions::MAX_EXTRACTED_SIZE => 6]);
            self::fail('The limit is ignored');
        } catch (ZipException $e) {
            self::assertLessThan(50 * 1024 * 1024, memory_get_peak_usage());
        }
    }

    /**
     * The stream of an entry is writable, and its data is used for extraction.
     *
     * @dataProvider provideChangedStreams
     *
     * @throws ZipException
     */
    public function testStreamOfOpenedArchiveHasGrown(int $mode, string $addition, bool $isExtracted): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $zipFile = new ZipFile();
        $zipFile->addFromString('a', '12345');
        $zipFile->getEntry('a')->setUnixMode($mode);
        $zipFile->openFromString($zipFile->outputAsString());

        $stream = $zipFile->getEntryStream('a');
        fseek($stream, 0, \SEEK_END);
        fwrite($stream, $addition);
        fclose($stream);

        try {
            $zipFile->extractTo($this->outputDirname, null, [ZipOptions::MAX_EXTRACTED_SIZE => 5]);
            self::assertTrue($isExtracted, 'The limit is ignored');
            self::assertStringEqualsFile($this->outputDirname . '/a', '12345');
        } catch (ZipException $e) {
            self::assertFalse($isExtracted, $e->getMessage());
            self::assertSame(['.', '..'], scandir($this->outputDirname));
        }
    }

    /**
     * @return array<string, array{int, string, bool}>
     */
    public function provideChangedStreams(): array
    {
        return [
            'file, not changed' => [0100644, '', true],
            'file, one more byte' => [0100644, '6', false],
            'file, much more data' => [0100644, str_repeat('6', 100000), false],
            'symlink, not changed' => [0120777, '', true],
            'symlink, one more byte' => [0120777, '6', false],
            'symlink, much more data' => [0120777, str_repeat('6', 100000), false],
        ];
    }

    /**
     * All blocks of a small BZIP2 entry must not be decompressed at once.
     *
     * @dataProvider provideBzip2Sources
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     *
     * @medium
     */
    public function testMemoryForBzip2(bool $fromFile, ?int $encryptionMethod): void
    {
        ini_set('memory_limit', '-1');
        $contents = tmpfile();
        self::assertIsResource($contents);
        ftruncate($contents, 150 * 1024 * 1024);

        $zipFile = new ZipFile();
        $zipFile->addFromStream($contents, 'a', ZipCompressionMethod::BZIP2);

        if ($encryptionMethod !== null) {
            $zipFile->setPassword('password', $encryptionMethod);
        }
        $zip = $zipFile->outputAsString();
        $zipFile->close();
        self::assertLessThan(1000, \strlen($zip));
        $position = strpos($zip, "PK\1\2");
        self::assertIsInt($position);
        // the declared size is smaller than the actual one
        $zip = substr_replace($zip, pack('V', 10), $position + 24, 4);

        if ($fromFile) {
            file_put_contents($this->outputFilename, $zip);
            $zipFile->openFile($this->outputFilename);
        } else {
            $zipFile->openFromString($zip);
        }
        $zipFile->setReadPassword('password');

        try {
            $zipFile->getEntryContents('a');
            self::fail('The wrong size is ignored');
        } catch (ZipException $e) {
            self::assertLessThan(120 * 1024 * 1024, memory_get_peak_usage());
        }
    }

    /**
     * @return array<string, array{bool, int|null}>
     */
    public function provideBzip2Sources(): array
    {
        return [
            'file' => [true, null],
            'string' => [false, null],
            'file, WinZip AES' => [true, ZipEncryptionMethod::WINZIP_AES_256],
            'string, PKWARE' => [false, ZipEncryptionMethod::PKWARE],
        ];
    }

    /**
     * @dataProvider provideInvalidLimits
     *
     * @param mixed $limit
     */
    public function testInvalidLimit(string $option, $limit): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($option);
        $this->createZipFile()->extractTo($this->outputDirname, null, [$option => $limit]);
    }

    /**
     * @return \Generator<string, array{string, mixed}>
     */
    public function provideInvalidLimits(): \Generator
    {
        yield 'negative size' => [ZipOptions::MAX_EXTRACTED_SIZE, -1];
        yield 'string size' => [ZipOptions::MAX_EXTRACTED_SIZE, '10M'];
        yield 'negative number of entries' => [ZipOptions::MAX_EXTRACTED_ENTRIES, -1];
    }

    private function createZipFile(): ZipFile
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('dir/a.txt', '12345');
        $zipFile->addFromString('b.txt', '123');
        $zipFile->addEmptyDir('empty');

        return $zipFile;
    }
}
