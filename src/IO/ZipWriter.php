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
use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\Constants\ZipConstants;
use PhpZip\Constants\ZipEncryptionMethod;
use PhpZip\Constants\ZipPlatform;
use PhpZip\Constants\ZipVersion;
use PhpZip\Exception\ZipException;
use PhpZip\Exception\ZipUnsupportMethodException;
use PhpZip\IO\Filter\Cipher\Pkware\PKEncryptionStreamFilter;
use PhpZip\IO\Filter\Cipher\WinZipAes\WinZipAesEncryptionStreamFilter;
use PhpZip\Model\Data\ZipSourceFileData;
use PhpZip\Model\Extra\Fields\WinZipAesExtraField;
use PhpZip\Model\Extra\Fields\Zip64ExtraField;
use PhpZip\Model\ZipContainer;
use PhpZip\Model\ZipEntry;

class ZipWriter
{
    /** @var int Chunk read size */
    public const CHUNK_SIZE = 8192;

    /** @var int limit of successive reads that return nothing before the end of a stream */
    private const MAX_EMPTY_READS = 100;

    protected ZipContainer $zipContainer;

    /** @var string|null the first error of the current write operation */
    private ?string $writeError = null;

    /** @var int position of a temporary stream in the output stream */
    private int $startOffset = 0;

    public function __construct(ZipContainer $container)
    {
        // we clone the container so that the changes made to
        // it do not affect the data in the ZipFile class
        $this->zipContainer = clone $container;
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    public function write($outStream): void
    {
        if (!\is_resource($outStream)) {
            throw new \InvalidArgumentException('$outStream must be resource');
        }

        $this->writeError = null;
        $previousHandler = null;
        // PHP only emits a notice if the disk is full, and fwrite() does not
        // report the error at all if the stream has a filter. An exception
        // must not be thrown here, as it would interrupt the filter.
        $previousHandler = set_error_handler(
            function (int $errorNumber, string $errorString, ...$args) use (&$previousHandler) {
                if (preg_match('~: write of \d+ bytes failed~i', $errorString)) {
                    $this->writeError ??= $errorString;

                    return true;
                }

                return $previousHandler !== null ? $previousHandler($errorNumber, $errorString, ...$args) : false;
            },
            \E_NOTICE
        );

        try {
            $this->beforeWrite();

            if ($this->isRewritable($outStream)) {
                $this->writeArchive($outStream);
            } else {
                $this->writeArchiveThroughTemp($outStream);
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    private function writeArchive($outStream): void
    {
        $this->writeLocalBlock($outStream);
        $cdOffset = ftell($outStream);
        $this->writeCentralDirectoryBlock($outStream);
        $cdSize = ftell($outStream) - $cdOffset;
        $this->writeEndOfCentralDirectoryBlock($outStream, $cdOffset, $cdSize);
    }

    /**
     * Returns whether the headers can be updated after the data is written.
     *
     * @param resource $outStream
     */
    private function isRewritable($outStream): bool
    {
        $meta = stream_get_meta_data($outStream);

        return $meta['seekable']
            // everything is written to the end of the stream in this mode
            && strpos($meta['mode'], 'a') !== 0
            // the end of the stream is taken for the end of the written data
            && (fstat($outStream)['size'] ?? 0) <= ftell($outStream);
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    private function writeArchiveThroughTemp($outStream): void
    {
        $meta = stream_get_meta_data($outStream);
        $isAppend = strpos($meta['mode'], 'a') === 0;

        if ($meta['seekable']) {
            // offsets are counted from the beginning of the file
            $this->startOffset = $isAppend ? fstat($outStream)['size'] : ftell($outStream);
        }
        $tempStream = fopen('php://temp', 'w+b');

        try {
            $this->writeArchive($tempStream);
            $size = ftell($tempStream);
            rewind($tempStream);
            $copied = stream_copy_to_stream($tempStream, $outStream);
            $this->checkWriteError();

            if ($copied !== $size) {
                throw new ZipException('Cannot write the archive.');
            }
        } finally {
            $this->startOffset = 0;
            fclose($tempStream);
        }

        if (
            $meta['seekable']
            && !$isAppend
            && \in_array($meta['wrapper_type'] ?? '', ['plainfile', 'PHP'], true)
        ) {
            // the previous contents after the archive would hide its end
            ftruncate($outStream, ftell($outStream));
        }
    }

    /**
     * Writes to a stream without filters.
     *
     * @param resource $outStream
     *
     * @throws ZipException
     */
    private function writeBytes($outStream, string $data): void
    {
        $isWritten = $data === '' || fwrite($outStream, $data) === \strlen($data);
        $this->checkWriteError();

        if (!$isWritten) {
            throw new ZipException('Cannot write the archive.');
        }
    }

    /**
     * @throws ZipException if a previous write operation failed
     */
    private function checkWriteError(): void
    {
        if ($this->writeError !== null) {
            throw new ZipException('Cannot write the archive. ' . $this->writeError);
        }
    }

    protected function beforeWrite(): void
    {
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    protected function writeLocalBlock($outStream): void
    {
        $zipEntries = $this->zipContainer->getEntries();

        foreach ($zipEntries as $zipEntry) {
            $this->writeLocalHeader($outStream, $zipEntry);
            $this->writeData($outStream, $zipEntry);

            if ($zipEntry->isDataDescriptorEnabled()) {
                $this->writeDataDescriptor($outStream, $zipEntry);
            }
        }
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    protected function writeLocalHeader($outStream, ZipEntry $entry): void
    {
        $relativeOffset = ftell($outStream);
        $entry->setLocalHeaderOffset($relativeOffset);

        // The flag tells readers how to verify the password: by the time if it
        // is set, by the CRC otherwise. Data that is already encrypted is copied
        // as is, so its flag must not be changed.
        if (
            $entry->isEncrypted()
            && $entry->getEncryptionMethod() === ZipEncryptionMethod::PKWARE
            && !$this->isCopyOfSourceData($entry)
        ) {
            $entry->enableDataDescriptor(true);
        }

        $dd = $entry->isDataDescriptorRequired()
            || $entry->isDataDescriptorEnabled();

        $compressedSize = $entry->getCompressedSize();
        $uncompressedSize = $entry->getUncompressedSize();

        $entry->getLocalExtraFields()->remove(Zip64ExtraField::HEADER_ID);

        if ($compressedSize > ZipConstants::ZIP64_MAGIC || $uncompressedSize > ZipConstants::ZIP64_MAGIC) {
            $entry->getLocalExtraFields()->add(
                new Zip64ExtraField($uncompressedSize, $compressedSize)
            );

            $compressedSize = ZipConstants::ZIP64_MAGIC;
            $uncompressedSize = ZipConstants::ZIP64_MAGIC;
        }

        $compressionMethod = $entry->getCompressionMethod();
        $crc = $entry->getCrc();

        if ($entry->isEncrypted() && ZipEncryptionMethod::isWinZipAesMethod($entry->getEncryptionMethod())) {
            /** @var WinZipAesExtraField|null $winZipAesExtra */
            $winZipAesExtra = $entry->getLocalExtraField(WinZipAesExtraField::HEADER_ID);

            // the field of the source archive describes the source data
            if (
                $winZipAesExtra === null
                || (
                    !$this->isCopyOfSourceData($entry)
                    && (
                        $winZipAesExtra->getEncryptionMethod() !== $entry->getEncryptionMethod()
                        || $winZipAesExtra->getCompressionMethod() !== $entry->getCompressionMethod()
                    )
                )
            ) {
                $winZipAesExtra = WinZipAesExtraField::create($entry);
            }

            if ($winZipAesExtra->isV2()) {
                $crc = 0;
            }
            $compressionMethod = ZipCompressionMethod::WINZIP_AES;
        }

        $extra = $this->getExtraFieldsContents($entry, true);
        $name = $this->getEncodedName($entry);

        $nameLength = \strlen($name);
        $extraLength = \strlen($extra);

        $size = $nameLength + $extraLength;

        if ($size > 0xFFFF) {
            throw new ZipException(
                \sprintf(
                    '%s (the total size of %s bytes for the name, extra fields and comment exceeds the maximum size of %d bytes)',
                    $entry->getName(),
                    $size,
                    0xFFFF
                )
            );
        }

        $extractedBy = ($entry->getExtractedOS() << 8) | $entry->getExtractVersion();

        $this->writeBytes(
            $outStream,
            pack(
                'VvvvVVVVvv',
                // local file header signature     4 bytes  (0x04034b50)
                ZipConstants::LOCAL_FILE_HEADER,
                // version needed to extract       2 bytes
                $extractedBy,
                // general purpose bit flag        2 bytes
                $entry->getGeneralPurposeBitFlags(),
                // compression method              2 bytes
                $compressionMethod,
                // last mod file time              2 bytes
                // last mod file date              2 bytes
                $entry->getDosTime(),
                // crc-32                          4 bytes
                $dd ? 0 : $crc,
                // compressed size                 4 bytes
                $dd ? 0 : $compressedSize,
                // uncompressed size               4 bytes
                $dd ? 0 : $uncompressedSize,
                // file name length                2 bytes
                $nameLength,
                // extra field length              2 bytes
                $extraLength
            )
        );

        if ($nameLength > 0) {
            $this->writeBytes($outStream, $name);
        }

        if ($extraLength > 0) {
            $this->writeBytes($outStream, $extra);
        }
    }

    /**
     * Returns the name as it is written to the archive.
     */
    private function getEncodedName(ZipEntry $entry): string
    {
        $dosCharset = $entry->getCharset();

        return $dosCharset !== null && !$entry->isUtf8Flag()
            ? DosCodePage::fromUTF8($entry->getName(), $dosCharset)
            : $entry->getName();
    }

    /**
     * Merges the local file data fields of the given ZipExtraFields.
     *
     * @throws ZipException
     */
    protected function getExtraFieldsContents(ZipEntry $entry, bool $local): string
    {
        $collection = $local
            ? $entry->getLocalExtraFields()
            : $entry->getCdExtraFields();
        $extraData = '';

        foreach ($collection as $extraField) {
            if ($local) {
                $data = $extraField->packLocalFileData();
            } else {
                $data = $extraField->packCentralDirData();
            }
            $extraData .= pack(
                'vv',
                $extraField->getHeaderId(),
                \strlen($data)
            );
            $extraData .= $data;
        }

        $size = \strlen($extraData);

        if ($size > 0xFFFF) {
            throw new ZipException(
                \sprintf(
                    'Size extra out of range: %d. Extra data: %s',
                    $size,
                    $extraData
                )
            );
        }

        return $extraData;
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    protected function writeData($outStream, ZipEntry $entry): void
    {
        $zipData = $entry->getData();

        if ($zipData === null) {
            if ($entry->isDirectory()) {
                return;
            }

            throw new ZipException(\sprintf('No zip data for entry "%s"', $entry->getName()));
        }

        // data write variants:
        // --------------------
        // * data of source zip file -> copy compressed data
        // * store - simple write
        // * store and encryption - apply encryption filter and simple write
        // * deflate or bzip2 - apply compression filter and simple write
        // * (deflate or bzip2) and encryption - create temp stream and apply
        //     compression filter to it, then apply encryption filter to root
        //     stream and write temp stream data.
        //     (PHP cannot apply the filter for encryption after the compression
        //     filter, so a temporary stream is created for the compressed data)

        if ($zipData instanceof ZipSourceFileData && $this->isCopyOfSourceData($entry)) {
            // data of source zip file -> copy compressed data
            try {
                $zipData->copyCompressedDataToStream($outStream);
            } finally {
                $this->checkWriteError();
            }

            return;
        }

        if (
            $entry->isEncrypted()
            && $entry->getPassword() === null
            && $zipData instanceof ZipSourceFileData
            && $zipData->getSourceEntry()->getPassword() !== null
        ) {
            // only the read password is known, so the entry keeps it
            $entry->setPassword($zipData->getSourceEntry()->getPassword());
        }

        $entryStream = $zipData->getDataAsStream();

        if (stream_get_meta_data($entryStream)['seekable']) {
            rewind($entryStream);
        }

        $uncompressedSize = $entry->getUncompressedSize();

        $posBeforeWrite = ftell($outStream);
        $compressionMethod = $entry->getCompressionMethod();

        $contextFilter = null;

        try {
            if ($entry->isEncrypted()) {
                if ($compressionMethod === ZipCompressionMethod::STORED) {
                    $contextFilter = $this->appendEncryptionFilter($outStream, $entry, $uncompressedSize);
                    $checksum = $this->writeAndCountChecksum($entryStream, $outStream, $uncompressedSize, $entry);
                } else {
                    $compressStream = fopen('php://temp', 'w+b');
                    $contextFilter = $this->appendCompressionFilter($compressStream, $entry);
                    $checksum = $this->writeAndCountChecksum($entryStream, $compressStream, $uncompressedSize, $entry);

                    if ($contextFilter !== null) {
                        stream_filter_remove($contextFilter);
                        $contextFilter = null;
                    }

                    rewind($compressStream);

                    $compressedSize = fstat($compressStream)['size'];
                    $contextFilter = $this->appendEncryptionFilter($outStream, $entry, $compressedSize);

                    stream_copy_to_stream($compressStream, $outStream);
                }
            } else {
                $contextFilter = $this->appendCompressionFilter($outStream, $entry);
                $checksum = $this->writeAndCountChecksum($entryStream, $outStream, $uncompressedSize, $entry);
            }

            if ($contextFilter !== null) {
                stream_filter_remove($contextFilter);
                $contextFilter = null;
            }
            $this->checkWriteError();
        } catch (\Throwable $e) {
            // a filter that is still active writes the rest of its data when
            // the stream is closed
            if (\is_resource($contextFilter)) {
                stream_filter_remove($contextFilter);
            }

            throw $e;
        }

        // my hack {@see https://bugs.php.net/bug.php?id=49874}
        fseek($outStream, 0, \SEEK_END);
        $compressedSize = ftell($outStream) - $posBeforeWrite;

        if (
            $compressionMethod === ZipCompressionMethod::STORED
            && !$entry->isEncrypted()
            && $compressedSize !== $uncompressedSize
        ) {
            throw new ZipException(\sprintf('Cannot write the data of entry "%s".', $entry->getName()));
        }

        $entry->setCompressedSize($compressedSize);
        $entry->setCrc($checksum);

        if (!$entry->isDataDescriptorEnabled()) {
            if ($uncompressedSize > ZipConstants::ZIP64_MAGIC || $compressedSize > ZipConstants::ZIP64_MAGIC) {
                /** @var Zip64ExtraField|null $zip64ExtraLocal */
                $zip64ExtraLocal = $entry->getLocalExtraField(Zip64ExtraField::HEADER_ID);

                // if there is a zip64 extra record, then update it;
                // if not, write data to data descriptor
                if ($zip64ExtraLocal !== null) {
                    $zip64ExtraLocal->setCompressedSize($compressedSize);
                    $zip64ExtraLocal->setUncompressedSize($uncompressedSize);

                    $posExtra = $entry->getLocalHeaderOffset() + ZipConstants::LFH_FILENAME_POS + \strlen($this->getEncodedName($entry));
                    fseek($outStream, $posExtra);
                    $this->writeBytes($outStream, $this->getExtraFieldsContents($entry, true));
                } else {
                    $posGPBF = $entry->getLocalHeaderOffset() + 6;
                    $entry->enableDataDescriptor(true);
                    fseek($outStream, $posGPBF);
                    $this->writeBytes(
                        $outStream,
                        pack(
                            'v',
                            // general purpose bit flag        2 bytes
                            $entry->getGeneralPurposeBitFlags()
                        )
                    );
                }

                $compressedSize = ZipConstants::ZIP64_MAGIC;
                $uncompressedSize = ZipConstants::ZIP64_MAGIC;
            }

            $posChecksum = $entry->getLocalHeaderOffset() + 14;

            /** @var WinZipAesExtraField|null $winZipAesExtra */
            $winZipAesExtra = $entry->getLocalExtraField(WinZipAesExtraField::HEADER_ID);

            if ($winZipAesExtra !== null && $winZipAesExtra->isV2()) {
                $checksum = 0;
            }

            fseek($outStream, $posChecksum);
            $this->writeBytes(
                $outStream,
                pack(
                    'VVV',
                    // crc-32                          4 bytes
                    $checksum,
                    // compressed size                 4 bytes
                    $compressedSize,
                    // uncompressed size               4 bytes
                    $uncompressedSize
                )
            );
            fseek($outStream, 0, \SEEK_END);
        }
    }

    /**
     * Returns whether the data of the source archive is written unchanged.
     */
    private function isCopyOfSourceData(ZipEntry $entry): bool
    {
        $zipData = $entry->getData();

        return $zipData instanceof ZipSourceFileData && !$zipData->hasRecompressData($entry);
    }

    /**
     * @param resource $inStream
     * @param resource $outStream
     *
     * @throws ZipException if the stream contains less data than expected
     */
    private function writeAndCountChecksum($inStream, $outStream, int $size, ZipEntry $entry): int
    {
        $contextHash = hash_init('crc32b');
        $offset = 0;

        while ($offset < $size) {
            $buffer = $this->readChunk($inStream, min(self::CHUNK_SIZE, $size - $offset));

            if ($buffer === '') {
                throw new ZipException(
                    \sprintf(
                        'Unexpected end of data for entry "%s": read %d of %d bytes.',
                        $entry->getName(),
                        $offset,
                        $size
                    )
                );
            }
            fwrite($outStream, $buffer);
            $this->checkWriteError();
            hash_update($contextHash, $buffer);
            $offset += \strlen($buffer);
        }

        return (int) hexdec(hash_final($contextHash));
    }

    /**
     * Reads a chunk of the given length, it is shorter only at the end of
     * the stream. The encryption filter for WinZip AES needs whole blocks,
     * but a stream may return less data than requested.
     *
     * @param resource $stream
     */
    private function readChunk($stream, int $length): string
    {
        $chunk = '';
        $emptyReads = 0;

        while (\strlen($chunk) < $length && $emptyReads < self::MAX_EMPTY_READS) {
            $buffer = fread($stream, $length - \strlen($chunk));

            if ($buffer === false || ($buffer === '' && feof($stream))) {
                break;
            }
            $emptyReads = $buffer === '' ? $emptyReads + 1 : 0;
            $chunk .= $buffer;
        }

        return $chunk;
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipUnsupportMethodException
     *
     * @return resource|null
     */
    protected function appendCompressionFilter($outStream, ZipEntry $entry)
    {
        $contextCompress = null;
        switch ($entry->getCompressionMethod()) {
            case ZipCompressionMethod::DEFLATED:
                if (!($contextCompress = stream_filter_append(
                    $outStream,
                    'zlib.deflate',
                    \STREAM_FILTER_WRITE,
                    ['level' => $entry->getCompressionLevel()]
                ))) {
                    throw new \RuntimeException('Could not append filter "zlib.deflate" to out stream');
                }
                break;

            case ZipCompressionMethod::BZIP2:
                if (!($contextCompress = stream_filter_append(
                    $outStream,
                    'bzip2.compress',
                    \STREAM_FILTER_WRITE,
                    ['blocks' => $entry->getCompressionLevel(), 'work' => 0]
                ))) {
                    throw new \RuntimeException('Could not append filter "bzip2.compress" to out stream');
                }
                break;

            case ZipCompressionMethod::STORED:
                // file without compression, do nothing
                break;

            default:
                throw new ZipUnsupportMethodException(
                    \sprintf(
                        '%s (compression method %d (%s) is not supported)',
                        $entry->getName(),
                        $entry->getCompressionMethod(),
                        ZipCompressionMethod::getCompressionMethodName($entry->getCompressionMethod())
                    )
                );
        }

        return $contextCompress;
    }

    /**
     * @param resource $outStream
     *
     * @return resource|null
     */
    protected function appendEncryptionFilter($outStream, ZipEntry $entry, int $size)
    {
        $encContextFilter = null;

        if ($entry->isEncrypted()) {
            if ($entry->getEncryptionMethod() === ZipEncryptionMethod::PKWARE) {
                PKEncryptionStreamFilter::register();
                $cipherFilterName = PKEncryptionStreamFilter::FILTER_NAME;
            } else {
                WinZipAesEncryptionStreamFilter::register();
                $cipherFilterName = WinZipAesEncryptionStreamFilter::FILTER_NAME;
            }
            $encContextFilter = stream_filter_append(
                $outStream,
                $cipherFilterName,
                \STREAM_FILTER_WRITE,
                [
                    'entry' => $entry,
                    'size' => $size,
                ]
            );

            if (!$encContextFilter) {
                throw new \RuntimeException('Not apply filter ' . $cipherFilterName);
            }
        }

        return $encContextFilter;
    }

    /**
     * @param resource $outStream
     */
    protected function writeDataDescriptor($outStream, ZipEntry $entry): void
    {
        $crc = $entry->getCrc();

        /** @var WinZipAesExtraField|null $winZipAesExtra */
        $winZipAesExtra = $entry->getLocalExtraField(WinZipAesExtraField::HEADER_ID);

        if ($winZipAesExtra !== null && $winZipAesExtra->isV2()) {
            $crc = 0;
        }

        $this->writeBytes(
            $outStream,
            pack(
                'VV',
                // data descriptor signature       4 bytes  (0x08074b50)
                ZipConstants::DATA_DESCRIPTOR,
                // crc-32                          4 bytes
                $crc
            )
        );

        if (
            $entry->isZip64ExtensionsRequired()
            || $entry->getLocalExtraFields()->has(Zip64ExtraField::HEADER_ID)
        ) {
            $dd = pack(
                'PP',
                // compressed size                 8 bytes
                $entry->getCompressedSize(),
                // uncompressed size               8 bytes
                $entry->getUncompressedSize()
            );
        } else {
            $dd = pack(
                'VV',
                // compressed size                 4 bytes
                $entry->getCompressedSize(),
                // uncompressed size               4 bytes
                $entry->getUncompressedSize()
            );
        }

        $this->writeBytes($outStream, $dd);
    }

    /**
     * @param resource $outStream
     *
     * @throws ZipException
     */
    protected function writeCentralDirectoryBlock($outStream): void
    {
        foreach ($this->zipContainer->getEntries() as $outputEntry) {
            $this->writeCentralDirectoryHeader($outStream, $outputEntry);
        }
    }

    /**
     * Writes a Central File Header record.
     *
     * @param resource $outStream
     *
     * @throws ZipException
     */
    protected function writeCentralDirectoryHeader($outStream, ZipEntry $entry): void
    {
        $compressedSize = $entry->getCompressedSize();
        $uncompressedSize = $entry->getUncompressedSize();
        $localHeaderOffset = $this->startOffset + $entry->getLocalHeaderOffset();

        $entry->getCdExtraFields()->remove(Zip64ExtraField::HEADER_ID);

        if (
            $localHeaderOffset > ZipConstants::ZIP64_MAGIC
            || $compressedSize > ZipConstants::ZIP64_MAGIC
            || $uncompressedSize > ZipConstants::ZIP64_MAGIC
        ) {
            $zip64ExtraField = new Zip64ExtraField();

            if ($uncompressedSize >= ZipConstants::ZIP64_MAGIC) {
                $zip64ExtraField->setUncompressedSize($uncompressedSize);
                $uncompressedSize = ZipConstants::ZIP64_MAGIC;
            }

            if ($compressedSize >= ZipConstants::ZIP64_MAGIC) {
                $zip64ExtraField->setCompressedSize($compressedSize);
                $compressedSize = ZipConstants::ZIP64_MAGIC;
            }

            if ($localHeaderOffset >= ZipConstants::ZIP64_MAGIC) {
                $zip64ExtraField->setLocalHeaderOffset($localHeaderOffset);
                $localHeaderOffset = ZipConstants::ZIP64_MAGIC;
            }

            $entry->getCdExtraFields()->add($zip64ExtraField);
        }

        $extra = $this->getExtraFieldsContents($entry, false);
        $extraLength = \strlen($extra);

        $name = $this->getEncodedName($entry);
        $comment = $entry->getComment();

        $dosCharset = $entry->getCharset();

        if ($comment && $dosCharset !== null && !$entry->isUtf8Flag()) {
            $comment = DosCodePage::fromUTF8($comment, $dosCharset);
        }

        $commentLength = \strlen($comment);

        $compressionMethod = $entry->getCompressionMethod();
        $crc = $entry->getCrc();

        /** @var WinZipAesExtraField|null $winZipAesExtra */
        $winZipAesExtra = $entry->getLocalExtraField(WinZipAesExtraField::HEADER_ID);

        if ($winZipAesExtra !== null) {
            if ($winZipAesExtra->isV2()) {
                $crc = 0;
            }
            $compressionMethod = ZipCompressionMethod::WINZIP_AES;
        }

        $this->writeBytes(
            $outStream,
            pack(
                'VvvvvVVVVvvvvvVV',
                // central file header signature   4 bytes  (0x02014b50)
                ZipConstants::CENTRAL_FILE_HEADER,
                // version made by                 2 bytes
                ($entry->getCreatedOS() << 8) | $entry->getSoftwareVersion(),
                // version needed to extract       2 bytes
                ($entry->getExtractedOS() << 8) | $entry->getExtractVersion(),
                // general purpose bit flag        2 bytes
                $entry->getGeneralPurposeBitFlags(),
                // compression method              2 bytes
                $compressionMethod,
                // last mod file datetime          4 bytes
                $entry->getDosTime(),
                // crc-32                          4 bytes
                $crc,
                // compressed size                 4 bytes
                $compressedSize,
                // uncompressed size               4 bytes
                $uncompressedSize,
                // file name length                2 bytes
                \strlen($name),
                // extra field length              2 bytes
                $extraLength,
                // file comment length             2 bytes
                $commentLength,
                // disk number start               2 bytes
                0,
                // internal file attributes        2 bytes
                $entry->getInternalAttributes(),
                // external file attributes        4 bytes
                $entry->getExternalAttributes(),
                // relative offset of local header 4 bytes
                $localHeaderOffset
            )
        );

        // file name (variable size)
        $this->writeBytes($outStream, $name);

        if ($extraLength > 0) {
            // extra field (variable size)
            $this->writeBytes($outStream, $extra);
        }

        if ($commentLength > 0) {
            // file comment (variable size)
            $this->writeBytes($outStream, $comment);
        }
    }

    /**
     * @param resource $outStream
     */
    protected function writeEndOfCentralDirectoryBlock(
        $outStream,
        int $centralDirectoryOffset,
        int $centralDirectorySize
    ): void {
        $centralDirectoryOffset += $this->startOffset;
        $cdEntriesCount = \count($this->zipContainer);

        // 0xFFFF means that the number is stored in the ZIP64 record
        $cdEntriesZip64 = $cdEntriesCount >= 0xFFFF;
        $cdSizeZip64 = $centralDirectorySize > ZipConstants::ZIP64_MAGIC;
        $cdOffsetZip64 = $centralDirectoryOffset > ZipConstants::ZIP64_MAGIC;

        $zip64Required = $cdEntriesZip64
            || $cdSizeZip64
            || $cdOffsetZip64;

        if ($zip64Required) {
            $zip64EndOfCentralDirectoryOffset = $this->startOffset + ftell($outStream);

            // find max software version, version needed to extract and most common platform
            [$softwareVersion, $versionNeededToExtract] = array_reduce(
                $this->zipContainer->getEntries(),
                static function (array $carry, ZipEntry $entry) {
                    $carry[0] = max($carry[0], $entry->getSoftwareVersion() & 0xFF);
                    $carry[1] = max($carry[1], $entry->getExtractVersion() & 0xFF);

                    return $carry;
                },
                [ZipVersion::v10_DEFAULT_MIN, ZipVersion::v45_ZIP64_EXT]
            );

            $createdOS = $extractedOS = ZipPlatform::OS_DOS;
            $versionMadeBy = ($createdOS << 8) | max($softwareVersion, ZipVersion::v45_ZIP64_EXT);
            $versionExtractedBy = ($extractedOS << 8) | max($versionNeededToExtract, ZipVersion::v45_ZIP64_EXT);

            // write zip64 end of central directory signature
            $this->writeBytes(
                $outStream,
                pack(
                    'VPvvVVPPPPVVPV',
                    // signature                       4 bytes  (0x06064b50)
                    ZipConstants::ZIP64_END_CD,
                    // size of zip64 end of central
                    // directory record                8 bytes
                    ZipConstants::ZIP64_END_OF_CD_LEN - 12,
                    // version made by                 2 bytes
                    $versionMadeBy & 0xFFFF,
                    // version needed to extract       2 bytes
                    $versionExtractedBy & 0xFFFF,
                    // number of this disk             4 bytes
                    0,
                    // number of the disk with the
                    // start of the central directory  4 bytes
                    0,
                    // total number of entries in the
                    // central directory on this disk  8 bytes
                    $cdEntriesCount,
                    // total number of entries in the
                    // central directory               8 bytes
                    $cdEntriesCount,
                    // size of the central directory   8 bytes
                    $centralDirectorySize,
                    // offset of start of central
                    // directory with respect to
                    // the starting disk number        8 bytes
                    $centralDirectoryOffset,
                    // zip64 end of central dir locator
                    // signature                       4 bytes  (0x07064b50)
                    ZipConstants::ZIP64_END_CD_LOC,
                    // number of the disk with the
                    // start of the zip64 end of
                    // central directory               4 bytes
                    0,
                    // relative offset of the zip64
                    // end of central directory record 8 bytes
                    $zip64EndOfCentralDirectoryOffset,
                    // total number of disks           4 bytes
                    1
                )
            );
        }

        $comment = $this->zipContainer->getArchiveComment();
        $commentLength = $comment !== null ? \strlen($comment) : 0;

        $this->writeBytes(
            $outStream,
            pack(
                'VvvvvVVv',
                // end of central dir signature    4 bytes  (0x06054b50)
                ZipConstants::END_CD,
                // number of this disk             2 bytes
                0,
                // number of the disk with the
                // start of the central directory  2 bytes
                0,
                // total number of entries in the
                // central directory on this disk  2 bytes
                $cdEntriesZip64 ? 0xFFFF : $cdEntriesCount,
                // total number of entries in
                // the central directory           2 bytes
                $cdEntriesZip64 ? 0xFFFF : $cdEntriesCount,
                // size of the central directory   4 bytes
                $cdSizeZip64 ? ZipConstants::ZIP64_MAGIC : $centralDirectorySize,
                // offset of start of central
                // directory with respect to
                // the starting disk number        4 bytes
                $cdOffsetZip64 ? ZipConstants::ZIP64_MAGIC : $centralDirectoryOffset,
                // .ZIP file comment length        2 bytes
                $commentLength
            )
        );

        if ($comment !== null && $commentLength > 0) {
            // .ZIP file comment       (variable size)
            $this->writeBytes($outStream, $comment);
        }
    }
}
