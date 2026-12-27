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
use PhpZip\Exception\ZipException;
use PhpZip\Model\Extra\Fields\ExtendedTimestampExtraField;
use PhpZip\Model\Extra\Fields\NtfsExtraField;
use PhpZip\Model\Extra\Fields\OldUnixExtraField;
use PhpZip\Model\Extra\Fields\UnicodeCommentExtraField;
use PhpZip\Model\Extra\Fields\UnicodePathExtraField;
use PhpZip\Model\Extra\Fields\Zip64ExtraField;
use PhpZip\Model\Extra\ZipExtraField;
use PhpZip\ZipFile;

/**
 * Checks how archives are read against the ZIP file format specification.
 * The archives are built here byte by byte, as ZipFile cannot write some
 * of them.
 *
 * @internal
 *
 * @small
 */
final class ZipFormatTest extends ZipTestCase
{
    /**
     * The extra fields are stored before the comment, see section 4.3.12.
     */
    public function testEntryWithExtraFieldsAndComment(): void
    {
        $extra = pack('vvCV', ExtendedTimestampExtraField::HEADER_ID, 5, 1, 1600000000);
        $data = self::buildArchive([
            ['name' => 'a.txt', 'data' => 'A', 'extra' => $extra, 'comment' => 'The comment of a.txt'],
            ['name' => 'b.txt', 'data' => 'B'],
        ]);

        $zipFile = new ZipFile();
        $zipFile->openFromString($data);
        self::assertSame('The comment of a.txt', $zipFile->getEntryComment('a.txt'));
        self::assertSame('', $zipFile->getEntryComment('b.txt'));
        self::assertNotNull(
            $zipFile->getEntry('a.txt')->getCdExtraField(ExtendedTimestampExtraField::HEADER_ID)
        );

        // both must survive saving
        self::assertStringContainsString($extra . 'The comment of a.txt', $zipFile->outputAsString());
        $zipFile->close();
    }

    public function testCommentOfWinZipAesEntry(): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('a.txt', 'contents');
        $zipFile->setEntryComment('a.txt', 'The comment');
        $zipFile->setPassword('password', ZipEncryptionMethod::WINZIP_AES_256);
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile->openFromString($data);
        $zipFile->setReadPassword('password');
        self::assertSame('The comment', $zipFile->getEntryComment('a.txt'));
        self::assertSame('contents', $zipFile['a.txt']);
        $zipFile->close();
    }

    /**
     * An entry with an unsupported compression method must not affect others.
     *
     * @dataProvider provideUnsupportedCompression
     */
    public function testUnsupportedCompressionMethod(int $encryptionMethod): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromString('lzma', str_repeat('contents ', 100), ZipCompressionMethod::STORED);
        $zipFile->addFromString('stored', str_repeat('data ', 100), ZipCompressionMethod::STORED);
        $zipFile->setPassword('password', $encryptionMethod);
        $data = $zipFile->outputAsString();
        $zipFile->close();

        // 14 is LZMA, replace the method of the first entry in both headers
        foreach ([strpos($data, "PK\x03\x04"), strpos($data, "PK\x01\x02")] as $index => $position) {
            self::assertIsInt($position);
            $offset = $encryptionMethod === ZipEncryptionMethod::PKWARE
                ? $position + ($index === 0 ? 8 : 10)
                : strpos($data, "\x01\x99\x07\x00", $position) + 9;
            $data = substr_replace($data, "\x0e\x00", $offset, 2);
        }

        $zipFile->openFromString($data);
        $zipFile->setReadPassword('password');
        self::assertSame(['lzma', 'stored'], $zipFile->getListFiles());
        self::assertSame(14, $zipFile->getEntry('lzma')->getCompressionMethod());

        try {
            $zipFile->getEntryContents('lzma');
            self::fail('An exception is expected');
        } catch (ZipException $e) {
            self::assertStringContainsString('compression method 14 (LZMA) is not supported', $e->getMessage());
        }
        self::assertSame(str_repeat('data ', 100), $zipFile['stored']);

        // the entry is copied unchanged
        $saved = $zipFile->outputAsString();
        $zipFile->close();
        self::assertSame($data, $saved);
    }

    /**
     * @return array<string, array{int}>
     */
    public function provideUnsupportedCompression(): array
    {
        return [
            'WinZip AES' => [ZipEncryptionMethod::WINZIP_AES_256],
            'PKWARE' => [ZipEncryptionMethod::PKWARE],
        ];
    }

    /**
     * @dataProvider provideArchiveComments
     */
    public function testSignatureInArchiveComment(string $comment): void
    {
        $data = self::buildArchive([['name' => 'a.txt', 'data' => 'A']], ['comment' => $comment]);

        $zipFile = new ZipFile();
        $zipFile->openFromString($data);
        self::assertSame($comment, $zipFile->getArchiveComment());
        self::assertSame('A', $zipFile['a.txt']);
        $zipFile->close();
    }

    /**
     * @return array<string, array{string}>
     */
    public function provideArchiveComments(): array
    {
        return [
            'one signature' => ["see PK\x05\x06 here, and some more text"],
            'many signatures' => [str_repeat("PK\x05\x06", 1000)],
            'at the end' => ["a long comment with the signature PK\x05\x06"],
            'maximum length' => [str_repeat('c', 0xFFFF)],
        ];
    }

    /**
     * Data after the archive is allowed, as before.
     */
    public function testDataAfterArchive(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(self::buildArchive([['name' => 'a.txt', 'data' => 'A']]) . 'other data');
        self::assertSame('A', $zipFile['a.txt']);
        $zipFile->close();
    }

    /**
     * All fields that are replaced by the ZIP64 records have the maximum
     * value, see sections 4.4.13 and 4.4.19 - 4.4.24.
     */
    public function testZip64DiskNumbers(): void
    {
        $entry = [
            'name' => 'a.txt',
            'data' => 'A',
            'disk' => 0xFFFF,
            'extra' => pack('vvV', Zip64ExtraField::HEADER_ID, 4, 0),
        ];
        $end = [
            'zip64' => true,
            'disk' => 0xFFFF,
            'entries' => 0xFFFF,
            'size' => 0xFFFFFFFF,
            'offset' => 0xFFFFFFFF,
        ];

        $zipFile = new ZipFile();
        $zipFile->openFromString(self::buildArchive([$entry], $end));
        self::assertSame('A', $zipFile['a.txt']);
        $zipFile->close();
    }

    /**
     * @dataProvider provideSplitArchives
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $end
     */
    public function testSplitArchive(array $entry, array $end): void
    {
        $data = self::buildArchive([$entry + ['name' => 'a.txt', 'data' => 'A']], $end);

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('spanning/splitting is not supported');
        (new ZipFile())->openFromString($data);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public function provideSplitArchives(): array
    {
        return [
            'disk of the archive' => [[], ['disk' => 1]],
            'maximum disk without ZIP64' => [[], ['disk' => 0xFFFF]],
            'disk of the entry' => [['disk' => 1], []],
            'maximum disk of the entry without ZIP64' => [['disk' => 0xFFFF], []],
            'disk of the entry in ZIP64' => [
                ['disk' => 0xFFFF, 'extra' => pack('vvV', Zip64ExtraField::HEADER_ID, 4, 1)],
                ['zip64' => true],
            ],
        ];
    }

    /**
     * The name is empty if the data came from standard input, see 4.4.17.1.
     */
    public function testEntryWithoutName(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(self::buildArchive([
            ['name' => '', 'data' => 'input'],
            ['name' => 'b.txt', 'data' => 'B'],
        ]));
        self::assertSame(['-', 'b.txt'], $zipFile->getListFiles());
        self::assertSame('input', $zipFile['-']);
        self::assertSame('B', $zipFile['b.txt']);
        $zipFile->close();
    }

    /**
     * The checksums refer to the raw values, before they are decoded.
     *
     * @dataProvider provideUnicodeExtraFields
     */
    public function testUnicodeExtraFields(
        string $name,
        string $comment,
        string $extra,
        ?string $charset,
        string $expectedName,
        string $expectedComment
    ): void {
        $data = self::buildArchive([
            ['name' => $name, 'comment' => $comment, 'extra' => $extra, 'data' => 'A'],
        ]);
        $options = $charset === null ? [] : [ZipOptions::CHARSET => $charset];

        $zipFile = new ZipFile();
        $zipFile->openFromString($data, $options);
        self::assertSame([$expectedName], $zipFile->getListFiles());
        self::assertSame($expectedComment, $zipFile->getEntryComment($expectedName));
        $saved = $zipFile->outputAsString();
        $zipFile->close();

        // the charset is not needed anymore
        $zipFile->openFromString($saved);
        self::assertSame([$expectedName], $zipFile->getListFiles());
        self::assertSame($expectedComment, $zipFile->getEntryComment($expectedName));
        self::assertTrue($zipFile->getEntry($expectedName)->isUtf8Flag());
        self::assertSame('A', $zipFile[$expectedName]);
        $zipFile->close();
    }

    /**
     * @return \Generator<string, array{string, string, string, string|null, string, string}>
     */
    public function provideUnicodeExtraFields(): \Generator
    {
        $field = static fn (int $headerId, string $raw, string $value): string => pack(
            'vvCV',
            $headerId,
            5 + \strlen($value),
            1,
            crc32($raw)
        ) . $value;
        // "Файл.txt" and "Текст" in CP866
        $name = "\x94\xa0\xa9\xab.txt";
        $comment = "\x92\xa5\xaa\xe1\xe2";
        $path = $field(UnicodePathExtraField::HEADER_ID, $name, '文件.txt');
        $text = $field(UnicodeCommentExtraField::HEADER_ID, $comment, '註釋');

        yield 'comment' => ['a.txt', $comment, $text, null, 'a.txt', '註釋'];
        yield 'comment with charset' => [$name, $comment, $text, 'CP866', 'Файл.txt', '註釋'];
        yield 'path with charset' => [$name, $comment, $path, 'CP866', '文件.txt', 'Текст'];
        yield 'both' => [$name, $comment, $path . $text, 'CP866', '文件.txt', '註釋'];
        yield 'path with a leading slash' => [
            '/a.txt', '', $field(UnicodePathExtraField::HEADER_ID, '/a.txt', '/файл.txt'), null, 'файл.txt', '',
        ];
    }

    public function testOutdatedUnicodeComment(): void
    {
        $value = 'old';
        $extra = pack('vvCV', UnicodeCommentExtraField::HEADER_ID, 5 + \strlen($value), 1, crc32('other')) . $value;

        $zipFile = new ZipFile();
        $zipFile->openFromString(self::buildArchive([['name' => 'a.txt', 'comment' => 'new', 'extra' => $extra]]));
        self::assertSame('new', $zipFile->getEntryComment('a.txt'));
        $zipFile->close();
    }

    /**
     * @dataProvider provideTimeExtraFields
     */
    public function testSetTimeUpdatesExtraFields(ZipExtraField $local, ZipExtraField $central, ?int $accessTime): void
    {
        $pack = static fn (int $headerId, string $data): string => pack('vv', $headerId, \strlen($data)) . $data;
        $data = self::buildArchive([[
            'name' => 'a.txt',
            'localExtra' => $pack($local->getHeaderId(), $local->packLocalFileData()),
            'extra' => $pack($central->getHeaderId(), $central->packCentralDirData()),
        ]]);

        $zipFile = new ZipFile();
        $zipFile->openFromString($data);
        self::assertSame(1500000000, $zipFile->getEntry('a.txt')->getMTime()->getTimestamp());
        $zipFile->getEntry('a.txt')->setTime(1600000001);
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile->openFromString($data);
        $entry = $zipFile->getEntry('a.txt');
        self::assertSame(1600000001, $entry->getMTime()->getTimestamp());
        self::assertSame(1600000000, $entry->getTime());
        self::assertSame($accessTime, $entry->getATime()->getTimestamp());
        $entry->getLocalExtraFields()->clear();
        self::assertSame(1600000001, $entry->getMTime()->getTimestamp());
        $zipFile->close();
    }

    /**
     * @return array<string, array{ZipExtraField, ZipExtraField, int}>
     */
    public function provideTimeExtraFields(): array
    {
        $modifyTime = new \DateTimeImmutable('@1500000000');
        $accessTime = new \DateTimeImmutable('@1500000005');
        $ntfs = NtfsExtraField::create($modifyTime, $accessTime, $modifyTime);
        $extended = ExtendedTimestampExtraField::create(1500000000, 1500000005, null);
        $oldUnix = new OldUnixExtraField(1500000005, 1500000000, 1000, 1000);

        return [
            'NTFS' => [$ntfs, $ntfs, 1500000005],
            'extended timestamp' => [$extended, $extended, 1500000005],
            'old Unix' => [$oldUnix, $oldUnix, 1500000005],
        ];
    }

    /**
     * @testWith ["/"]
     *           ["\\\\"]
     *           ["//"]
     */
    public function testRootDirectory(string $name): void
    {
        self::assertTrue(mkdir($this->outputDirname, 0755, true));

        $zipFile = new ZipFile();
        $zipFile->openFromString(self::buildArchive([
            ['name' => $name, 'comment' => 'root', 'extra' => pack('vvCV', 0x5455, 5, 1, 1600000000)],
            ['name' => 'a.txt', 'data' => 'A'],
        ]));
        self::assertSame(['a.txt'], $zipFile->getListFiles());
        $zipFile->extractTo($this->outputDirname);
        self::assertSame(['.', '..', 'a.txt'], scandir($this->outputDirname));
        $data = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile->openFromString($data);
        self::assertSame('A', $zipFile['a.txt']);
        $zipFile->close();
    }

    /**
     * The contents must not be lost silently.
     */
    public function testRootNameWithContents(): void
    {
        $zipFile = new ZipFile();
        $zipFile->openFromString(self::buildArchive([['name' => '/', 'data' => 'contents']]));
        self::assertSame(['-'], $zipFile->getListFiles());
        self::assertSame('contents', $zipFile['-']);
        $zipFile->close();
    }

    /**
     * Damaged headers must be reported by ZipException only.
     */
    public function testDamagedHeaders(): void
    {
        $extra = pack('vvPPP', Zip64ExtraField::HEADER_ID, 24, 5, 5, 0);
        $archives = [
            self::buildArchive([['name' => 'a.txt', 'data' => 'hello'], ['name' => 'b.txt', 'comment' => 'comment']]),
            self::buildArchive([['name' => 'a.txt', 'data' => 'hello', 'extra' => $extra]], ['zip64' => true]),
        ];
        $opened = 0;

        foreach ($archives as $archive) {
            for ($position = 0, $length = \strlen($archive); $position < $length; $position++) {
                foreach (["\0", "\x7f", "\xff"] as $byte) {
                    foreach ([1, 4, 8] as $count) {
                        $data = substr(substr_replace($archive, str_repeat($byte, $count), $position, $count), 0, $length);

                        try {
                            $zipFile = new ZipFile();
                            $zipFile->openFromString($data);

                            foreach ($zipFile->getListFiles() as $name) {
                                $zipFile->getEntryContents($name);
                            }
                            $opened++;
                        } catch (ZipException $e) {
                            self::assertNotSame('', $e->getMessage());
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(0, $opened);
    }

    /**
     * Builds an archive of stored entries. Only the name is required, the
     * other keys replace the default values of the central directory.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed>             $end
     */
    private static function buildArchive(array $entries, array $end = []): string
    {
        $local = '';
        $central = '';

        foreach ($entries as $entry) {
            $entry += [
                'data' => '',
                'extra' => '',
                'comment' => '',
                'method' => 0,
                'flags' => 0,
                'dosTime' => 0x5A210000,
                'disk' => 0,
            ];
            $offset = \strlen($local);
            $size = \strlen($entry['data']);
            $common = pack(
                'vvVVVV',
                $entry['flags'],
                $entry['method'],
                $entry['dosTime'],
                crc32($entry['data']),
                $size,
                $size
            );
            $lengths = pack('vv', \strlen($entry['name']), \strlen($entry['localExtra'] ?? $entry['extra']));
            $local .= "PK\x03\x04" . pack('v', 20) . $common . $lengths
                . $entry['name'] . ($entry['localExtra'] ?? $entry['extra']) . $entry['data'];
            $central .= "PK\x01\x02" . pack('vv', 0x0314, 20) . $common . pack(
                'vvvvvVV',
                \strlen($entry['name']),
                \strlen($entry['extra']),
                \strlen($entry['comment']),
                $entry['disk'],
                0,
                0100644 << 16,
                $offset
            ) . $entry['name'] . $entry['extra'] . $entry['comment'];
        }

        $count = \count($entries);
        $end += [
            'zip64' => false,
            'disk' => 0,
            'entries' => $count,
            'size' => \strlen($central),
            'offset' => \strlen($local),
            'comment' => '',
        ];
        $zip64 = '';

        if ($end['zip64']) {
            $zip64 = "PK\x06\x06" . pack(
                'PvvVVPPPP',
                44,
                45,
                45,
                0,
                0,
                $count,
                $count,
                \strlen($central),
                \strlen($local)
            );
            $zip64 .= "PK\x06\x07" . pack('VPV', 0, \strlen($local . $central), 1);
        }

        return $local . $central . $zip64 . "PK\x05\x06" . pack(
            'vvvvVVv',
            $end['disk'],
            $end['disk'],
            $end['entries'],
            $end['entries'],
            $end['size'],
            $end['offset'],
            \strlen($end['comment'])
        ) . $end['comment'];
    }
}
