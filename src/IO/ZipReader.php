<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\IO;

use PhpZip\Constants\DosCodePage;
use PhpZip\Constants\GeneralPurposeBitFlag;
use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\Constants\ZipConstants;
use PhpZip\Constants\ZipEncryptionMethod;
use PhpZip\Constants\ZipOptions;
use PhpZip\Exception\Crc32Exception;
use PhpZip\Exception\InvalidArgumentException;
use PhpZip\Exception\ZipAuthenticationException;
use PhpZip\Exception\ZipException;
use PhpZip\IO\Filter\Cipher\Pkware\PKDecryptionStreamFilter;
use PhpZip\IO\Filter\Cipher\WinZipAes\WinZipAesContext;
use PhpZip\IO\Filter\Cipher\WinZipAes\WinZipAesDecryptionStreamFilter;
use PhpZip\Model\Data\ZipSourceFileData;
use PhpZip\Model\EndOfCentralDirectory;
use PhpZip\Model\Extra\ExtraFieldsCollection;
use PhpZip\Model\Extra\Fields\UnicodeCommentExtraField;
use PhpZip\Model\Extra\Fields\UnicodePathExtraField;
use PhpZip\Model\Extra\Fields\UnrecognizedExtraField;
use PhpZip\Model\Extra\Fields\WinZipAesExtraField;
use PhpZip\Model\Extra\Fields\Zip64ExtraField;
use PhpZip\Model\Extra\ZipExtraDriver;
use PhpZip\Model\Extra\ZipExtraField;
use PhpZip\Model\ImmutableZipContainer;
use PhpZip\Model\ZipEntry;

/**
 * Zip reader.
 */
class ZipReader
{
    /**
     * @var int number of bytes of BZIP2 data that are decompressed at once. A
     *          block with 46 MB of equal bytes takes only about 45 bytes, so
     *          the usual 8192 bytes may need several gigabytes of memory.
     */
    private const BZIP2_CHUNK_SIZE = 32;

    /** @var int maximum length of compressed data that is copied to memory */
    private const MAX_MEMORY_SIZE = 2 * 1024 * 1024;

    /** @var int number of successive empty reads after which the stream is considered broken */
    private const MAX_EMPTY_READS = 100;

    /**
     * @var string The name of an entry is empty if its data came from standard
     *             input. Info-ZIP uses the same name for such data.
     */
    private const NAME_OF_UNNAMED_ENTRY = '-';

    /** @var int file size */
    protected int $size;

    /** @var resource */
    protected $inStream;

    protected array $options;

    /**
     * @var int length of the data before the archive that is not included in its
     *          offsets, e.g. of the program in a self-extracting archive
     */
    private int $startOffset = 0;

    /**
     * @param resource $inStream
     */
    public function __construct($inStream, array $options = [])
    {
        if (!\is_resource($inStream)) {
            throw new InvalidArgumentException('Stream must be a resource');
        }
        $type = get_resource_type($inStream);

        if ($type !== 'stream') {
            throw new InvalidArgumentException("Invalid resource type {$type}.");
        }
        $meta = stream_get_meta_data($inStream);

        $wrapperType = $meta['wrapper_type'] ?? 'Unknown';
        $supportStreamWrapperTypes = ['plainfile', 'PHP', 'user-space'];

        if (!\in_array($wrapperType, $supportStreamWrapperTypes, true)) {
            throw new InvalidArgumentException(
                'The stream wrapper type "' . $wrapperType . '" is not supported. Support: ' . implode(
                    ', ',
                    $supportStreamWrapperTypes
                )
            );
        }

        if (
            $wrapperType === 'plainfile'
            && (
                $meta['stream_type'] === 'dir'
                || (isset($meta['uri']) && is_dir($meta['uri']))
            )
        ) {
            throw new InvalidArgumentException('Directory streams are not supported');
        }

        $seekable = $meta['seekable'];

        if (!$seekable) {
            throw new InvalidArgumentException('The resource is not seekable.');
        }
        $this->size = fstat($inStream)['size'];
        $this->inStream = $inStream;

        /** @noinspection AdditionOperationOnArraysInspection */
        $options += $this->getDefaultOptions();
        $this->options = $options;
    }

    protected function getDefaultOptions(): array
    {
        return [
            ZipOptions::CHARSET => null,
        ];
    }

    /**
     * @throws ZipException
     */
    public function read(): ImmutableZipContainer
    {
        if ($this->size < ZipConstants::END_CD_MIN_LEN) {
            throw new ZipException('Corrupt zip file');
        }

        $endOfCentralDirectory = $this->readEndOfCentralDirectory();
        $entries = $this->readCentralDirectory($endOfCentralDirectory);

        return new ImmutableZipContainer($entries, $endOfCentralDirectory->getComment());
    }

    public function getStreamMetaData(): array
    {
        return stream_get_meta_data($this->inStream);
    }

    /**
     * Read End of central directory record.
     *
     * end of central dir signature    4 bytes  (0x06054b50)
     * number of this disk             2 bytes
     * number of the disk with the
     * start of the central directory  2 bytes
     * total number of entries in the
     * central directory on this disk  2 bytes
     * total number of entries in
     * the central directory           2 bytes
     * size of the central directory   4 bytes
     * offset of start of central
     * directory with respect to
     * the starting disk number        4 bytes
     * .ZIP file comment length        2 bytes
     * .ZIP file comment       (variable size)
     *
     * @throws ZipException
     */
    protected function readEndOfCentralDirectory(): EndOfCentralDirectory
    {
        if (!$this->findEndOfCentralDirectory()) {
            throw new ZipException('Invalid zip file. The end of the central directory could not be found.');
        }

        $positionECD = ftell($this->inStream) - 4;
        $sizeECD = $this->size - ftell($this->inStream);
        $buffer = fread($this->inStream, $sizeECD);

        [
            'diskNo' => $diskNo,
            'cdDiskNo' => $cdDiskNo,
            'cdEntriesDisk' => $cdEntriesDisk,
            'cdEntries' => $cdEntries,
            'cdSize' => $cdSize,
            'cdPos' => $cdPos,
            'commentLength' => $commentLength,
        ] = unpack(
            'vdiskNo/vcdDiskNo/vcdEntriesDisk/'
            . 'vcdEntries/VcdSize/VcdPos/vcommentLength',
            substr($buffer, 0, 18)
        );

        $comment = null;

        if ($commentLength > 0) {
            // .ZIP file comment       (variable sizeECD)
            $comment = substr($buffer, 18, $commentLength);
        }

        // Check for ZIP64 End Of Central Directory Locator exists.
        $zip64ECDLocatorPosition = $positionECD - ZipConstants::ZIP64_END_CD_LOC_LEN;
        // zip64 end of central dir locator
        // signature                       4 bytes  (0x07064b50)
        if (
            $zip64ECDLocatorPosition > 0
            && fseek($this->inStream, $zip64ECDLocatorPosition) === 0
            && unpack('V', self::readBytes($this->inStream, 4))[1] === ZipConstants::ZIP64_END_CD_LOC
        ) {
            if (!$this->isZip64Support()) {
                throw new ZipException('ZIP64 is not supported for this archive.');
            }

            $positionECD = $this->findZip64ECDPosition();
            $endCentralDirectory = $this->readZip64EndOfCentralDirectory($positionECD);
            $endCentralDirectory->setComment($comment);
        } else {
            // In a ZIP64 archive these fields may contain 0xFFFF, and the
            // values of the ZIP64 record are used and checked instead.
            if (
                $diskNo !== 0
                || $cdDiskNo !== 0
                || $cdEntriesDisk !== $cdEntries
            ) {
                throw new ZipException(
                    'ZIP file spanning/splitting is not supported!'
                );
            }

            $endCentralDirectory = new EndOfCentralDirectory(
                $cdEntries,
                $cdPos,
                $cdSize,
                false,
                $comment
            );
        }

        $this->detectStartOffset($endCentralDirectory, $positionECD);

        return $endCentralDirectory;
    }

    /**
     * The central directory ends where the end record starts. If it is not at the
     * declared offset, but it is right before the end record, then there is other
     * data before the archive, and all offsets are relative to the end of it.
     */
    private function detectStartOffset(EndOfCentralDirectory $endCD, int $positionECD): void
    {
        $position = $positionECD - $endCD->getCdSize();

        if (
            $endCD->getEntryCount() > 0
            && $endCD->getCdOffset() >= 0
            && $position > $endCD->getCdOffset()
            && !$this->hasSignature($endCD->getCdOffset(), ZipConstants::CENTRAL_FILE_HEADER)
            && $this->hasSignature($position, ZipConstants::CENTRAL_FILE_HEADER)
        ) {
            $this->startOffset = $position - $endCD->getCdOffset();
        }
    }

    private function hasSignature(int $position, int $signature): bool
    {
        return $position >= 0
            && $position <= $this->size - 4
            && fseek($this->inStream, $position) === 0
            && $this->readSourceData(4) === pack('V', $signature);
    }

    protected function findEndOfCentralDirectory(): bool
    {
        $max = $this->size - ZipConstants::END_CD_MIN_LEN;
        $min = $max >= 0xFFFF ? $max - 0xFFFF : 0;
        fseek($this->inStream, $min);
        $buffer = $this->readSourceData($this->size - $min);
        // end of central dir signature    4 bytes  (0x06054b50)
        $signature = pack('V', ZipConstants::END_CD);
        $found = null;
        $offset = \strlen($buffer) - ZipConstants::END_CD_MIN_LEN;

        // Search for End of central directory record from the end.
        while ($offset >= 0 && ($position = strrpos(substr($buffer, 0, $offset + 4), $signature)) !== false) {
            $commentLength = unpack('v', substr($buffer, $position + 20, 2))[1];

            if ($position + ZipConstants::END_CD_MIN_LEN + $commentLength === \strlen($buffer)) {
                $found = $position;

                break;
            }
            // The signature may be a part of the archive comment. The length is
            // also wrong if there is other data after the archive.
            $found ??= $position;
            $offset = $position - 1;
        }

        return $found !== null && fseek($this->inStream, $min + $found + 4) === 0;
    }

    /**
     * Read Zip64 end of central directory locator and returns
     * Zip64 end of central directory position.
     *
     * number of the disk with the
     * start of the zip64 end of
     * central directory               4 bytes
     * relative offset of the zip64
     * end of central directory record 8 bytes
     * total number of disks           4 bytes
     *
     * @throws ZipException
     *
     * @return int Zip64 End Of Central Directory position
     */
    protected function findZip64ECDPosition(): int
    {
        [
            'diskNo' => $diskNo,
            'zip64ECDPos' => $zip64ECDPos,
            'totalDisks' => $totalDisks,
        ] = unpack('VdiskNo/Pzip64ECDPos/VtotalDisks', self::readBytes($this->inStream, 16));

        if ($diskNo !== 0 || $totalDisks > 1) {
            throw new ZipException('ZIP file spanning/splitting is not supported!');
        }

        // The record is right before the locator. The declared position differs if
        // there is other data before the archive.
        $actualPosition = ftell($this->inStream)
            - ZipConstants::ZIP64_END_CD_LOC_LEN
            - ZipConstants::ZIP64_END_OF_CD_LEN;

        if (
            $zip64ECDPos >= 0
            && $actualPosition > $zip64ECDPos
            && !$this->hasSignature($zip64ECDPos, ZipConstants::ZIP64_END_CD)
            && $this->hasSignature($actualPosition, ZipConstants::ZIP64_END_CD)
        ) {
            return $actualPosition;
        }

        return $zip64ECDPos;
    }

    /**
     * Read zip64 end of central directory locator and zip64 end
     * of central directory record.
     *
     * zip64 end of central dir
     * signature                       4 bytes  (0x06064b50)
     * size of zip64 end of central
     * directory record                8 bytes
     * version made by                 2 bytes
     * version needed to extract       2 bytes
     * number of this disk             4 bytes
     * number of the disk with the
     * start of the central directory  4 bytes
     * total number of entries in the
     * central directory on this disk  8 bytes
     * total number of entries in the
     * central directory               8 bytes
     * size of the central directory   8 bytes
     * offset of start of central
     * directory with respect to
     * the starting disk number        8 bytes
     * zip64 extensible data sector    (variable size)
     *
     * @throws ZipException
     */
    protected function readZip64EndOfCentralDirectory(int $zip64ECDPosition): EndOfCentralDirectory
    {
        $this->seekTo($zip64ECDPosition);

        $buffer = self::readBytes($this->inStream, ZipConstants::ZIP64_END_OF_CD_LEN);

        if (unpack('V', $buffer)[1] !== ZipConstants::ZIP64_END_CD) {
            throw new ZipException('Expected ZIP64 End Of Central Directory Record!');
        }

        [
            //            'size' => $size,
            //            'versionMadeBy' => $versionMadeBy,
            //            'extractVersion' => $extractVersion,
            'diskNo' => $diskNo,
            'cdDiskNo' => $cdDiskNo,
            'cdEntriesDisk' => $cdEntriesDisk,
            'entryCount' => $entryCount,
            'cdSize' => $cdSize,
            'cdPos' => $cdPos,
        ] = unpack(
//            'Psize/vversionMadeBy/vextractVersion/'.
            'VdiskNo/VcdDiskNo/PcdEntriesDisk/PentryCount/PcdSize/PcdPos',
            substr($buffer, 16, 40)
        );

//        $platform = ZipPlatform::fromValue(($versionMadeBy & 0xFF00) >> 8);
//        $softwareVersion = $versionMadeBy & 0x00FF;

        if ($diskNo !== 0 || $cdDiskNo !== 0 || $entryCount !== $cdEntriesDisk) {
            throw new ZipException('ZIP file spanning/splitting is not supported!');
        }

        if ($entryCount < 0 || $entryCount > 0x7FFFFFFF) {
            throw new ZipException('Total Number Of Entries In The Central Directory out of range!');
        }

        // skip zip64 extensible data sector (variable sizeEndCD)

        return new EndOfCentralDirectory(
            $entryCount,
            $cdPos,
            $cdSize,
            true
        );
    }

    /**
     * Reads the central directory from the given seekable byte channel
     * and populates the internal tables with ZipEntry instances.
     *
     * The ZipEntry's will know all data that can be obtained from the
     * central directory alone, but not the data that requires the local
     * file header or additional data to be read.
     *
     * @throws ZipException
     *
     * @return ZipEntry[]
     */
    protected function readCentralDirectory(EndOfCentralDirectory $endCD): array
    {
        $entries = [];

        if ($endCD->getCdSize() < 0) {
            throw new ZipException('Corrupt zip file. Invalid size of the central directory.');
        }
        $this->seekTo($this->startOffset + $endCD->getCdOffset());

        if (!($cdStream = fopen('php://temp', 'w+b'))) {
            // @codeCoverageIgnoreStart
            throw new ZipException('A temporary resource cannot be opened for writing.');
            // @codeCoverageIgnoreEnd
        }
        stream_copy_to_stream($this->inStream, $cdStream, $endCD->getCdSize());
        rewind($cdStream);
        for ($numEntries = $endCD->getEntryCount(); $numEntries > 0; $numEntries--) {
            $zipEntry = $this->readZipEntry($cdStream);

            if ($zipEntry === null) {
                continue;
            }

            $entries[$zipEntry->getName()] = $zipEntry;
        }

        return $entries;
    }

    /**
     * Read central directory entry.
     *
     * central file header signature   4 bytes  (0x02014b50)
     * version made by                 2 bytes
     * version needed to extract       2 bytes
     * general purpose bit flag        2 bytes
     * compression method              2 bytes
     * last mod file time              2 bytes
     * last mod file date              2 bytes
     * crc-32                          4 bytes
     * compressed size                 4 bytes
     * uncompressed size               4 bytes
     * file name length                2 bytes
     * extra field length              2 bytes
     * file comment length             2 bytes
     * disk number start               2 bytes
     * internal file attributes        2 bytes
     * external file attributes        4 bytes
     * relative offset of local header 4 bytes
     *
     * file name (variable size)
     * extra field (variable size)
     * file comment (variable size)
     *
     * @param resource $stream
     *
     * @throws ZipException
     *
     * @return ZipEntry|null null if the entry is the root directory
     */
    protected function readZipEntry($stream): ?ZipEntry
    {
        if (unpack('V', self::readBytes($stream, 4))[1] !== ZipConstants::CENTRAL_FILE_HEADER) {
            throw new ZipException('Corrupt zip file. Cannot read zip entry.');
        }

        [
            'versionMadeBy' => $versionMadeBy,
            'versionNeededToExtract' => $versionNeededToExtract,
            'generalPurposeBitFlags' => $generalPurposeBitFlags,
            'compressionMethod' => $compressionMethod,
            'lastModFile' => $dosTime,
            'crc' => $crc,
            'compressedSize' => $compressedSize,
            'uncompressedSize' => $uncompressedSize,
            'fileNameLength' => $fileNameLength,
            'extraFieldLength' => $extraFieldLength,
            'fileCommentLength' => $fileCommentLength,
            'diskNumberStart' => $diskNumberStart,
            'internalFileAttributes' => $internalFileAttributes,
            'externalFileAttributes' => $externalFileAttributes,
            'offsetLocalHeader' => $offsetLocalHeader,
        ] = unpack(
            'vversionMadeBy/vversionNeededToExtract/'
            . 'vgeneralPurposeBitFlags/vcompressionMethod/'
            . 'VlastModFile/Vcrc/VcompressedSize/'
            . 'VuncompressedSize/vfileNameLength/vextraFieldLength/'
            . 'vfileCommentLength/vdiskNumberStart/vinternalFileAttributes/'
            . 'VexternalFileAttributes/VoffsetLocalHeader',
            self::readBytes($stream, 42)
        );

        // 0xFFFF means that the number is stored in the ZIP64 extra field
        if ($diskNumberStart !== 0 && $diskNumberStart !== 0xFFFF) {
            throw new ZipException('ZIP file spanning/splitting is not supported!');
        }

        $isUtf8 = ($generalPurposeBitFlags & GeneralPurposeBitFlag::UTF8) !== 0;

        $name = self::readBytes($stream, $fileNameLength);
        $extra = $extraFieldLength > 0 ? fread($stream, $extraFieldLength) : '';

        $createdOS = ($versionMadeBy & 0xFF00) >> 8;
        $softwareVersion = $versionMadeBy & 0x00FF;

        $extractedOS = ($versionNeededToExtract & 0xFF00) >> 8;
        $extractVersion = $versionNeededToExtract & 0x00FF;
        $comment = null;

        if ($fileCommentLength > 0) {
            $comment = fread($stream, $fileCommentLength);
        }

        // the checksums in the Unicode extra fields refer to the raw values
        $nameCrc32 = crc32($name);
        $commentCrc32 = crc32((string) $comment);

        // decode code page names
        $fallbackCharset = null;

        if (!$isUtf8 && isset($this->options[ZipOptions::CHARSET])) {
            $charset = $this->options[ZipOptions::CHARSET];

            $fallbackCharset = $charset;
            $name = DosCodePage::toUTF8($name, $charset);

            if ($comment !== null) {
                $comment = DosCodePage::toUTF8($comment, $charset);
            }
        }

        if (ltrim($name, '\\/') === '') {
            if ($name !== '' && $uncompressedSize === 0) {
                // Some tools add the root directory, there is nothing to extract.
                return null;
            }

            $name = self::NAME_OF_UNNAMED_ENTRY;
        }

        $zipEntry = ZipEntry::create(
            $name,
            $createdOS,
            $extractedOS,
            $softwareVersion,
            $extractVersion,
            $compressionMethod,
            $generalPurposeBitFlags,
            $dosTime,
            $crc,
            $compressedSize,
            $uncompressedSize,
            $internalFileAttributes,
            $externalFileAttributes,
            $offsetLocalHeader,
            $comment,
            $fallbackCharset
        );

        $extraZip64 = null;

        if ($extraFieldLength > 0) {
            $this->parseExtraFields(
                $extra,
                $zipEntry
            );

            /** @var Zip64ExtraField|null $extraZip64 */
            $extraZip64 = $zipEntry->getCdExtraField(Zip64ExtraField::HEADER_ID);

            if ($extraZip64 !== null) {
                $this->handleZip64Extra($extraZip64, $zipEntry);
            }
        }

        if ($diskNumberStart === 0xFFFF && ($extraZip64 === null || $extraZip64->getDiskStart() !== 0)) {
            throw new ZipException('ZIP file spanning/splitting is not supported!');
        }

        if ($this->startOffset > 0) {
            $zipEntry->setLocalHeaderOffset($this->startOffset + $zipEntry->getLocalHeaderOffset());
        }

        $this->loadLocalExtraFields($zipEntry);
        $this->handleExtraEncryptionFields($zipEntry);
        $this->handleExtraFields($zipEntry);
        $this->applyUnicodeExtraFields($zipEntry, $nameCrc32, $commentCrc32);

        return $zipEntry;
    }

    /**
     * Applies the Info-ZIP Unicode Path and Unicode Comment extra fields. They
     * must be ignored if the name or the comment was changed after they were
     * created, see sections 4.6.8 and 4.6.9.
     */
    private function applyUnicodeExtraFields(ZipEntry $zipEntry, int $nameCrc32, int $commentCrc32): void
    {
        /** @var UnicodePathExtraField|null $pathField */
        $pathField = $zipEntry->getExtraField(UnicodePathExtraField::HEADER_ID);

        if ($pathField !== null && $pathField->getCrc32() === $nameCrc32) {
            $unicodePath = ltrim(str_replace('\\', '/', $pathField->getUnicodeValue()), '/');

            if (
                $unicodePath !== ''
                && substr_count($zipEntry->getName(), '/') === substr_count($unicodePath, '/')
                // a file must not become a directory and vice versa
                && $zipEntry->isDirectory() === (substr($unicodePath, -1) === '/')
            ) {
                // The entry name and the container key must match, otherwise the name
                // checked by an application differs from the name used by extractTo().
                $zipEntry->applyUnicodePath($unicodePath);
            }
        }

        /** @var UnicodeCommentExtraField|null $commentField */
        $commentField = $zipEntry->getExtraField(UnicodeCommentExtraField::HEADER_ID);

        if ($commentField !== null && $commentField->getCrc32() === $commentCrc32) {
            $zipEntry->applyUnicodeComment($commentField->getUnicodeValue());
        }
    }

    protected function parseExtraFields(string $buffer, ZipEntry $zipEntry, bool $local = false): ExtraFieldsCollection
    {
        $collection = $local
            ? $zipEntry->getLocalExtraFields()
            : $zipEntry->getCdExtraFields();

        if (!empty($buffer)) {
            $pos = 0;
            $endPos = \strlen($buffer);

            while ($endPos - $pos >= 4) {
                [
                    'headerId' => $headerId,
                    'dataSize' => $dataSize,
                ] = unpack('vheaderId/vdataSize', substr($buffer, $pos, 4));
                $pos += 4;

                if ($endPos - $pos - $dataSize < 0) {
                    break;
                }
                $bufferData = substr($buffer, $pos, $dataSize);

                /** @var string|ZipExtraField|null $className */
                $className = ZipExtraDriver::getClassNameOrNull($headerId);

                try {
                    if ($className !== null) {
                        try {
                            $extraField = $local
                                ? $className::unpackLocalFileData($bufferData, $zipEntry)
                                : $className::unpackCentralDirData($bufferData, $zipEntry);
                        } catch (\Throwable $e) {
                            // skip errors while parsing invalid data
                            continue;
                        }
                    } else {
                        $extraField = new UnrecognizedExtraField($headerId, $bufferData);
                    }
                    $collection->add($extraField);
                } finally {
                    $pos += $dataSize;
                }
            }
        }

        return $collection;
    }

    protected function handleZip64Extra(Zip64ExtraField $extraZip64, ZipEntry $zipEntry): void
    {
        $uncompressedSize = $extraZip64->getUncompressedSize();
        $compressedSize = $extraZip64->getCompressedSize();
        $localHeaderOffset = $extraZip64->getLocalHeaderOffset();

        // the values are unsigned, but PHP has only signed integers
        if (min($uncompressedSize ?? 0, $compressedSize ?? 0, $localHeaderOffset ?? 0) < 0) {
            throw new ZipException(\sprintf('Invalid ZIP64 extra field of entry "%s".', $zipEntry->getName()));
        }

        if ($uncompressedSize !== null) {
            $zipEntry->setUncompressedSize($uncompressedSize);
        }

        if ($compressedSize !== null) {
            $zipEntry->setCompressedSize($compressedSize);
        }

        if ($localHeaderOffset !== null) {
            $zipEntry->setLocalHeaderOffset($localHeaderOffset);
        }
    }

    /**
     * Read Local File Header.
     *
     * local file header signature     4 bytes  (0x04034b50)
     * version needed to extract       2 bytes
     * general purpose bit flag        2 bytes
     * compression method              2 bytes
     * last mod file time              2 bytes
     * last mod file date              2 bytes
     * crc-32                          4 bytes
     * compressed size                 4 bytes
     * uncompressed size               4 bytes
     * file name length                2 bytes
     * extra field length              2 bytes
     * file name (variable size)
     * extra field (variable size)
     *
     * @throws ZipException
     */
    protected function loadLocalExtraFields(ZipEntry $entry): void
    {
        $offsetLocalHeader = $entry->getLocalHeaderOffset();

        $this->seekTo($offsetLocalHeader);

        if (unpack('V', self::readBytes($this->inStream, 4))[1] !== ZipConstants::LOCAL_FILE_HEADER) {
            throw new ZipException(\sprintf('%s (expected Local File Header)', $entry->getName()));
        }

        fseek($this->inStream, $offsetLocalHeader + ZipConstants::LFH_FILENAME_LENGTH_POS);
        [
            'fileNameLength' => $fileNameLength,
            'extraFieldLength' => $extraFieldLength,
        ] = unpack('vfileNameLength/vextraFieldLength', self::readBytes($this->inStream, 4));
        $offsetData = ftell($this->inStream) + $fileNameLength + $extraFieldLength;
        fseek($this->inStream, $fileNameLength, \SEEK_CUR);

        if ($extraFieldLength > 0) {
            $this->parseExtraFields(
                fread($this->inStream, $extraFieldLength),
                $entry,
                true
            );
        }

        $zipData = new ZipSourceFileData($this, $entry, $offsetData);
        $entry->setData($zipData);
    }

    /**
     * @throws ZipException
     */
    private function handleExtraEncryptionFields(ZipEntry $zipEntry): void
    {
        if ($zipEntry->isEncrypted()) {
            if ($zipEntry->getCompressionMethod() === ZipCompressionMethod::WINZIP_AES) {
                /** @var WinZipAesExtraField|null $extraField */
                $extraField = $zipEntry->getExtraField(WinZipAesExtraField::HEADER_ID);

                if ($extraField === null) {
                    throw new ZipException(
                        \sprintf(
                            'Extra field 0x%04x (WinZip-AES Encryption) expected for compression method %d',
                            WinZipAesExtraField::HEADER_ID,
                            $zipEntry->getCompressionMethod()
                        )
                    );
                }
                $zipEntry->applyWinZipAesExtraField($extraField);
            } else {
                $zipEntry->setEncryptionMethod(ZipEncryptionMethod::PKWARE);
            }
        }
    }

    /**
     * Handle extra data in zip records.
     *
     * This is a special method in which you can process ExtraField
     * and make changes to ZipEntry.
     */
    protected function handleExtraFields(ZipEntry $zipEntry): void
    {
    }

    /**
     * @throws ZipException
     * @throws Crc32Exception
     *
     * @return resource
     */
    public function getEntryStream(ZipSourceFileData $zipFileData)
    {
        $outStream = fopen('php://temp', 'w+b');
        $this->copyUncompressedDataToStream($zipFileData, $outStream);
        rewind($outStream);

        return $outStream;
    }

    /**
     * @param resource $outStream
     *
     * @throws Crc32Exception
     * @throws ZipException
     */
    public function copyUncompressedDataToStream(ZipSourceFileData $zipFileData, $outStream): void
    {
        if (!\is_resource($outStream)) {
            throw new InvalidArgumentException('outStream is not a resource');
        }

        $entry = $zipFileData->getSourceEntry();

//        if ($entry->isDirectory()) {
//            throw new InvalidArgumentException('Streams not supported for directories');
//        }

        if ($entry->isStrongEncryption()) {
            throw new ZipException('Strong encryption is not supported.');
        }

        $compressionMethod = $entry->getCompressionMethod();

        // check it before the filters are added to the source stream
        if (!\in_array($compressionMethod, ZipCompressionMethod::getSupportMethods(), true)) {
            throw new ZipException(
                \sprintf(
                    '%s (compression method %d (%s) is not supported)',
                    $entry->getName(),
                    $compressionMethod,
                    ZipCompressionMethod::getCompressionMethodName($compressionMethod)
                )
            );
        }

        $this->seekWithoutBuffer($zipFileData->getOffset());

        $filters = [];
        $filterParams = ['entry' => $entry];

        $skipCheckCrc = false;
        $isAuthenticated = false;
        $winZipAesExtra = null;
        $isEncrypted = $entry->isEncrypted();

        if ($isEncrypted) {
            if ($entry->getPassword() === null) {
                throw new ZipException('Cannot get the password for entry ' . $entry->getName());
            }

            if (ZipEncryptionMethod::isWinZipAesMethod($entry->getEncryptionMethod())) {
                /** @var WinZipAesExtraField|null $winZipAesExtra */
                $winZipAesExtra = $entry->getExtraField(WinZipAesExtraField::HEADER_ID);

                if ($winZipAesExtra === null) {
                    throw new ZipException(
                        \sprintf('WinZip AES must contain the extra field %s', WinZipAesExtraField::HEADER_ID)
                    );
                }
                $compressionMethod = $winZipAesExtra->getCompressionMethod();

                WinZipAesDecryptionStreamFilter::register();
                $cipherFilterName = WinZipAesDecryptionStreamFilter::FILTER_NAME;

                if ($winZipAesExtra->isV2()) {
                    $skipCheckCrc = true;
                }

                $filterParams['context'] = $this->authenticateWinZipAesEntry($zipFileData, $winZipAesExtra);
                $isAuthenticated = $filterParams['context'] !== null;
                $this->seekWithoutBuffer($zipFileData->getOffset());
            } else {
                PKDecryptionStreamFilter::register();
                $cipherFilterName = PKDecryptionStreamFilter::FILTER_NAME;
            }
            $encContextFilter = stream_filter_append(
                $this->inStream,
                $cipherFilterName,
                \STREAM_FILTER_READ,
                $filterParams
            );

            if (!$encContextFilter) {
                throw new \RuntimeException('Not apply filter ' . $cipherFilterName);
            }
            $filters[] = $encContextFilter;
        }

        // hack, see https://groups.google.com/forum/#!topic/alt.comp.lang.php/37_JZeW63uc
        $pos = ftell($this->inStream);
        rewind($this->inStream);
        fseek($this->inStream, $pos);

        $inStream = $this->inStream;

        if ($isAuthenticated && $winZipAesExtra !== null) {
            // The end of the data must be visible to find out whether the
            // declared size is right, see below.
            try {
                $inStream = $this->copyDecryptedDataToTemp($zipFileData, $winZipAesExtra);
            } finally {
                stream_filter_remove(array_pop($filters));
            }
        }

        $contextDecompress = null;
        $previousChunkSize = null;
        switch ($compressionMethod) {
            case ZipCompressionMethod::STORED:
                // file without compression, do nothing
                break;

            case ZipCompressionMethod::DEFLATED:
                if (!($contextDecompress = stream_filter_append(
                    $inStream,
                    'zlib.inflate',
                    \STREAM_FILTER_READ
                ))) {
                    throw new \RuntimeException('Could not append filter "zlib.inflate" to stream');
                }
                $filters[] = $contextDecompress;

                break;

            case ZipCompressionMethod::BZIP2:
                if (stream_get_meta_data($inStream)['stream_type'] === 'TEMP') {
                    $inStream = $this->copyFromTempStream($inStream, $entry);
                }

                // The filter decompresses everything that was read at once.
                $previousChunkSize = stream_set_chunk_size($inStream, self::BZIP2_CHUNK_SIZE);

                if (!($contextDecompress = stream_filter_append(
                    $inStream,
                    'bzip2.decompress',
                    \STREAM_FILTER_READ
                ))) {
                    throw new \RuntimeException('Could not append filter "bzip2.decompress" to stream');
                }
                $filters[] = $contextDecompress;

                break;
        }

        $limit = $zipFileData->getUncompressedSize();

        $offset = 0;
        $chunkSize = 8192;

        try {
            // PHP 8.4+ emits warnings (and PHP 8.5+ notices) from stream filters,
            // e.g. "fread(): zlib: data error" when a decryption filter produced
            // garbage. Convert these diagnostics into ZipException so that every
            // PHP version reports a uniform failure.
            set_error_handler(
                static function (int $errorNumber, string $errorString) use ($entry): bool {
                    throw new ZipException(
                        \sprintf(
                            'Error reading the contents of entry "%s". %s',
                            $entry->getName(),
                            $errorString
                        ),
                        $errorNumber
                    );
                },
                \E_WARNING | \E_USER_WARNING | \E_NOTICE | \E_USER_NOTICE
            );

            $contextHash = $skipCheckCrc ? null : hash_init('crc32b');
            $emptyReads = 0;

            while ($offset < $limit) {
                $buffer = fread($inStream, min($chunkSize, $limit - $offset));

                if ($buffer === false) {
                    throw new ZipException(\sprintf('Error reading the contents of entry "%s".', $entry->getName()));
                }

                if ($buffer === '') {
                    // A stream wrapper may return nothing before the end of
                    // the stream, but it must not be polled forever.
                    if (feof($inStream) || ++$emptyReads >= self::MAX_EMPTY_READS) {
                        throw new ZipException(
                            \sprintf(
                                'Unexpected end of data in entry "%s": read %d of %d bytes.',
                                $entry->getName(),
                                $offset,
                                $limit
                            )
                        );
                    }

                    continue;
                }

                $emptyReads = 0;
                fwrite($outStream, $buffer);

                if ($contextHash !== null) {
                    hash_update($contextHash, $buffer);
                }
                // The stream may return less data than requested.
                $offset += \strlen($buffer);
            }

            // The size and the CRC of a WinZip AES entry are not authenticated.
            // A smaller size must not cut the contents silently.
            if ($isAuthenticated && (string) fread($inStream, 1) !== '') {
                throw new ZipException(
                    \sprintf(
                        'The entry "%s" contains more data than the declared %d bytes.',
                        $entry->getName(),
                        $limit
                    )
                );
            }

            if ($contextHash !== null) {
                $expectedCrc = (int) hexdec(hash_final($contextHash));

                if ($expectedCrc !== $entry->getCrc()) {
                    throw new Crc32Exception($entry->getName(), $expectedCrc, $entry->getCrc());
                }
            }
        } finally {
            restore_error_handler();

            for ($i = \count($filters); $i > 0; $i--) {
                stream_filter_remove($filters[$i - 1]);
            }

            if ($previousChunkSize !== null) {
                stream_set_chunk_size($inStream, $previousChunkSize);
            }
        }
    }

    /**
     * Checks the authentication code of the whole entry before decryption.
     *
     * The sizes in the archive are not authenticated and the decompressor may
     * stop before the end of the data, so the check cannot rely on how much
     * data is read through the decryption filter.
     *
     * @throws ZipAuthenticationException
     *
     * @return WinZipAesContext|null the context for decryption or null if the entry has no data at all
     */
    private function authenticateWinZipAesEntry(
        ZipSourceFileData $zipFileData,
        WinZipAesExtraField $winZipAesExtra
    ): ?WinZipAesContext {
        $entry = $zipFileData->getSourceEntry();
        $compressedSize = $entry->getCompressedSize();

        // ZipWriter stores empty entries without the encryption header.
        if ($compressedSize === 0 && $zipFileData->getUncompressedSize() === 0) {
            return null;
        }

        $headerSize = $winZipAesExtra->getSaltSize() + WinZipAesContext::PASSWORD_VERIFIER_SIZE;
        $remaining = $compressedSize - $headerSize - WinZipAesContext::FOOTER_SIZE;
        $header = $remaining < 0 ? '' : $this->readSourceData($headerSize);

        if (\strlen($header) === $headerSize) {
            $context = WinZipAesContext::createFromHeader(
                $winZipAesExtra->getEncryptionStrength(),
                (string) $entry->getPassword(),
                $header
            );

            while ($remaining > 0) {
                $data = $this->readSourceData(min(8192, $remaining));

                if ($data === '') {
                    break;
                }
                $context->updateHmac($data);
                $remaining -= \strlen($data);
            }

            $authenticationCode = $remaining > 0 ? '' : $this->readSourceData(WinZipAesContext::FOOTER_SIZE);

            if (\strlen($authenticationCode) === WinZipAesContext::FOOTER_SIZE) {
                $context->checkAuthCode($authenticationCode);

                return $context;
            }
        }

        throw new ZipAuthenticationException(
            \sprintf('The WinZip AES authentication code of entry "%s" is missing or truncated.', $entry->getName())
        );
    }

    /**
     * Copies the decrypted, but still compressed data of an authenticated
     * entry. The decryption filter must be already applied.
     *
     * @throws ZipException
     *
     * @return resource
     */
    private function copyDecryptedDataToTemp(ZipSourceFileData $zipFileData, WinZipAesExtraField $winZipAesExtra)
    {
        $remaining = $zipFileData->getSourceEntry()->getCompressedSize()
            - $winZipAesExtra->getSaltSize()
            - WinZipAesContext::PASSWORD_VERIFIER_SIZE
            - WinZipAesContext::FOOTER_SIZE;
        $tempStream = fopen('php://temp', 'w+b');

        while ($remaining > 0) {
            $data = $this->readSourceData(min(8192, $remaining));

            if ($data === '') {
                throw new ZipException(
                    \sprintf('Unexpected end of data in entry "%s".', $zipFileData->getSourceEntry()->getName())
                );
            }
            fwrite($tempStream, $data);
            $remaining -= \strlen($data);
        }
        rewind($tempStream);

        return $tempStream;
    }

    /**
     * Copies the compressed data of an entry from php://temp, because PHP does not
     * change the chunk size of such streams.
     *
     * @param resource $stream
     *
     * @throws ZipException
     *
     * @return resource
     */
    private function copyFromTempStream($stream, ZipEntry $entry)
    {
        $remaining = $entry->getCompressedSize();
        $copy = $remaining > self::MAX_MEMORY_SIZE ? tmpfile() : fopen('php://memory', 'w+b');

        if ($copy === false) {
            // @codeCoverageIgnoreStart
            throw new ZipException('A temporary file cannot be created.');
            // @codeCoverageIgnoreEnd
        }

        while ($remaining > 0) {
            $data = self::readAvailable($stream, min(8192, $remaining));

            if ($data === '') {
                break;
            }

            if (fwrite($copy, $data) !== \strlen($data)) {
                throw new ZipException(\sprintf('Cannot copy the data of entry "%s".', $entry->getName()));
            }
            $remaining -= \strlen($data);
        }
        rewind($copy);

        return $copy;
    }

    /**
     * Reads the specified number of bytes, or less if the stream ends.
     */
    private function readSourceData(int $length): string
    {
        return self::readAvailable($this->inStream, $length);
    }

    /**
     * @param resource $stream
     */
    private static function readAvailable($stream, int $length): string
    {
        $data = '';
        $emptyReads = 0;

        while (\strlen($data) < $length && $emptyReads < self::MAX_EMPTY_READS) {
            $buffer = fread($stream, $length - \strlen($data));

            if ($buffer === false || ($buffer === '' && feof($stream))) {
                break;
            }
            $emptyReads = $buffer === '' ? $emptyReads + 1 : 0;
            $data .= $buffer;
        }

        return $data;
    }

    /**
     * Reads a part of a header.
     *
     * @param resource $stream
     *
     * @throws ZipException if the stream ends earlier
     */
    private static function readBytes($stream, int $length): string
    {
        $data = $length > 0 ? (string) fread($stream, $length) : '';

        if (\strlen($data) < $length) {
            // the stream may return less data than requested
            $data .= self::readAvailable($stream, $length - \strlen($data));
        }

        if (\strlen($data) !== $length) {
            throw new ZipException('Corrupt zip file. Unexpected end of data.');
        }

        return $data;
    }

    /**
     * @throws ZipException if the archive does not contain this position
     */
    private function seekTo(int $position): void
    {
        if ($position < 0 || $position > $this->size || fseek($this->inStream, $position) !== 0) {
            throw new ZipException(\sprintf('Corrupt zip file. Invalid offset %d.', $position));
        }
    }

    /**
     * Data that is already in the read buffer of the stream passes through a new
     * filter at once. A seek to the end always clears the buffer.
     *
     * @throws ZipException if the archive does not contain this position
     */
    private function seekWithoutBuffer(int $position): void
    {
        fseek($this->inStream, 0, \SEEK_END);
        $this->seekTo($position);
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    public function copyCompressedDataToStream(ZipSourceFileData $zipData, $outStream): void
    {
        if ($zipData->getCompressedSize() > 0) {
            fseek($this->inStream, $zipData->getOffset());
            $copied = stream_copy_to_stream($this->inStream, $outStream, $zipData->getCompressedSize());

            if ($copied !== $zipData->getCompressedSize()) {
                throw new ZipException(
                    \sprintf('Cannot copy the data of entry "%s".', $zipData->getSourceEntry()->getName())
                );
            }
        }
    }

    protected function isZip64Support(): bool
    {
        return \PHP_INT_SIZE === 8; // true for 64bit system
    }

    /**
     * @psalm-suppress InvalidPropertyAssignmentValue
     */
    public function close(): void
    {
        if (\is_resource($this->inStream)) {
            fclose($this->inStream);
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
