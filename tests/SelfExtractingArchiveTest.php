<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Constants\ZipConstants;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * Archives with other data before them, such as a self-extracting program.
 *
 * @internal
 *
 * @small
 */
final class SelfExtractingArchiveTest extends ZipTestCase
{
    /**
     * @dataProvider providePrefixes
     *
     * @throws ZipException
     */
    public function testOffsetsRelativeToArchive(string $prefix, bool $zip64): void
    {
        $zip = $this->createArchive();
        $zip = $prefix . ($zip64 ? self::addZip64Record($zip, 0) : $zip);

        $zipFile = new ZipFile();
        $zipFile->openFromString($zip);
        $this->assertContents($zipFile);

        // the saved archive has no other data before it
        $saved = $zipFile->outputAsString();
        self::assertStringStartsWith("PK\3\4", $saved);
        $zipFile->openFromString($saved);
        $this->assertContents($zipFile);
    }

    /**
     * @return \Generator<string, array{string, bool}>
     */
    public function providePrefixes(): \Generator
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('other.txt', 'other');
        $otherArchive = $zipFile->outputAsString();

        foreach ([false, true] as $zip64) {
            $suffix = $zip64 ? ', ZIP64' : '';
            yield 'no prefix' . $suffix => ['', $zip64];
            yield 'one byte' . $suffix => ['#', $zip64];
            yield 'script' . $suffix => ["#!/bin/sh\nexit 0\n", $zip64];
            yield 'large program' . $suffix => [str_repeat("MZ\0\1", 50000), $zip64];
            yield 'other archive' . $suffix => [$otherArchive . "\n", $zip64];
        }
    }

    /**
     * Such archives have the right offsets, e.g. after "zip -A".
     *
     * @dataProvider provideZip64
     *
     * @throws ZipException
     */
    public function testAdjustedOffsets(bool $zip64): void
    {
        $prefix = "#!/bin/sh\nexit 0\n";
        $length = \strlen($prefix);
        $zip = $this->createArchive();
        $end = \strlen($zip) - ZipConstants::END_CD_MIN_LEN;
        $centralDirectory = unpack('V', $zip, $end + 16)[1];

        for ($position = $centralDirectory; $position < $end;) {
            $lengths = unpack('v3', $zip, $position + 28);
            $offset = unpack('V', $zip, $position + 42)[1];
            $zip = substr_replace($zip, pack('V', $offset + $length), $position + 42, 4);
            $position += 46 + array_sum($lengths);
        }
        $zip = substr_replace($zip, pack('V', $centralDirectory + $length), $end + 16, 4);

        $zipFile = new ZipFile();
        $zipFile->openFromString($prefix . ($zip64 ? self::addZip64Record($zip, $length) : $zip));
        $this->assertContents($zipFile);
    }

    /**
     * @return array<string, array{bool}>
     */
    public function provideZip64(): array
    {
        return ['ZIP32' => [false], 'ZIP64' => [true]];
    }

    /**
     * @throws ZipException
     */
    public function testEmptyArchiveWithPrefix(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString('prefix' . "PK\5\6" . str_repeat("\0", 18));
        self::assertCount(0, $zipFile);
    }

    private function createArchive(): string
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('stored.txt', 'stored', 0);
        $zipFile->addFromString('dir/deflated.txt', str_repeat('deflated', 1000), 8);
        $zipFile->addFromString('encrypted.txt', 'encrypted');
        $zipFile->setPasswordEntry('encrypted.txt', 'password');

        return $zipFile->outputAsString();
    }

    private function assertContents(ZipFile $zipFile): void
    {
        $zipFile->setReadPassword('password');
        self::assertCount(3, $zipFile);
        self::assertSame('stored', $zipFile->getEntryContents('stored.txt'));
        self::assertSame(str_repeat('deflated', 1000), $zipFile->getEntryContents('dir/deflated.txt'));
        self::assertSame('encrypted', $zipFile->getEntryContents('encrypted.txt'));
    }

    /**
     * @param int $length length of the data that will be added before the archive
     */
    private static function addZip64Record(string $zip, int $length): string
    {
        $end = \strlen($zip) - ZipConstants::END_CD_MIN_LEN;
        ['count' => $count, 'size' => $size, 'offset' => $offset] = unpack(
            'vcount/Vsize/Voffset',
            $zip,
            $end + 10
        );
        $record = pack('VPvvVVPPPP', ZipConstants::ZIP64_END_CD, 44, 45, 45, 0, 0, $count, $count, $size, $offset)
            . pack('VVPV', ZipConstants::ZIP64_END_CD_LOC, 0, $end + $length, 1);

        return substr($zip, 0, $end) . $record
            . pack('VvvvvVVv', ZipConstants::END_CD, 0, 0, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0);
    }
}
