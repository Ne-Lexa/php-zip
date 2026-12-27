<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Model\Data;

use PhpZip\Constants\ZipEncryptionMethod;
use PhpZip\Exception\Crc32Exception;
use PhpZip\Exception\ZipException;
use PhpZip\IO\Filter\Cipher\Pkware\PKCryptContext;
use PhpZip\IO\ZipReader;
use PhpZip\Model\ZipData;
use PhpZip\Model\ZipEntry;

class ZipSourceFileData implements ZipData
{
    private ZipReader $zipReader;

    /** @var resource|null */
    private $stream;

    private ZipEntry $sourceEntry;

    private int $offset;

    private int $uncompressedSize;

    private int $compressedSize;

    public function __construct(ZipReader $zipReader, ZipEntry $zipEntry, int $offsetData)
    {
        $this->zipReader = $zipReader;
        $this->offset = $offsetData;
        $this->sourceEntry = $zipEntry;
        $this->compressedSize = $zipEntry->getCompressedSize();
        $this->uncompressedSize = $zipEntry->getUncompressedSize();
    }

    public function hasRecompressData(ZipEntry $entry): bool
    {
        return $this->sourceEntry->getCompressionLevel() !== $entry->getCompressionLevel()
            || $this->sourceEntry->getCompressionMethod() !== $entry->getCompressionMethod()
            || $this->sourceEntry->isEncrypted() !== $entry->isEncrypted()
            || $this->sourceEntry->getEncryptionMethod() !== $entry->getEncryptionMethod()
            // The read password is set for the source entry only. An encrypted
            // entry without its own password keeps the original one.
            || ($entry->getPassword() !== null && $this->sourceEntry->getPassword() !== $entry->getPassword())
            || $this->sourceEntry->getCompressedSize() !== $entry->getCompressedSize()
            || $this->sourceEntry->getUncompressedSize() !== $entry->getUncompressedSize()
            || $this->sourceEntry->getCrc() !== $entry->getCrc()
            || $this->isPkwareCheckByteChanged($entry);
    }

    /**
     * The encrypted data contains a byte of the modification time or of the
     * CRC, and readers compare it with the header to verify the password.
     * The data cannot be copied unchanged if that byte of the header differs.
     */
    private function isPkwareCheckByteChanged(ZipEntry $entry): bool
    {
        return $entry->isEncrypted()
            && $entry->getEncryptionMethod() === ZipEncryptionMethod::PKWARE
            && PKCryptContext::getCheckByte($this->sourceEntry) !== PKCryptContext::getCheckByte($entry);
    }

    /**
     * Returns whether the uncompressed data is taken from the stream returned by
     * {@see ZipSourceFileData::getDataAsStream()} and not from the archive.
     *
     * @internal
     */
    public function hasOpenedStream(): bool
    {
        return \is_resource($this->stream);
    }

    /**
     * @throws ZipException
     *
     * @return resource returns stream data
     */
    public function getDataAsStream()
    {
        if (!\is_resource($this->stream)) {
            $this->stream = $this->zipReader->getEntryStream($this);
        }

        return $this->stream;
    }

    /**
     * @throws ZipException
     *
     * @return string returns data as string
     */
    public function getDataAsString(): string
    {
        $autoClosable = $this->stream === null;

        $stream = $this->getDataAsStream();
        $pos = ftell($stream);

        try {
            rewind($stream);

            return stream_get_contents($stream);
        } finally {
            if ($autoClosable) {
                fclose($stream);
                $this->stream = null;
            } else {
                fseek($stream, $pos);
            }
        }
    }

    /**
     * @param resource $outStream Output stream
     *
     * @throws ZipException
     * @throws Crc32Exception
     */
    public function copyDataToStream($outStream): void
    {
        if (\is_resource($this->stream)) {
            rewind($this->stream);
            stream_copy_to_stream($this->stream, $outStream);
        } else {
            $this->zipReader->copyUncompressedDataToStream($this, $outStream);
        }
    }

    /**
     * @param resource $outputStream Output stream
     *
     * @throws ZipException
     */
    public function copyCompressedDataToStream($outputStream): void
    {
        $this->zipReader->copyCompressedDataToStream($this, $outputStream);
    }

    public function getSourceEntry(): ZipEntry
    {
        return $this->sourceEntry;
    }

    public function getCompressedSize(): int
    {
        return $this->compressedSize;
    }

    public function getUncompressedSize(): int
    {
        return $this->uncompressedSize;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function __destruct()
    {
        if (\is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
