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
use PhpZip\Tests\Internal\ShortReadStream;
use PhpZip\ZipFile;

/**
 * Entries whose contents come from a stream.
 *
 * @internal
 *
 * @small
 */
final class StreamEntryTest extends ZipTestCase
{
    private const PASSWORD = 'password';

    /**
     * @dataProvider provideWriteOptions
     *
     * @throws ZipException
     */
    public function testStreamWithShortReads(int $compressionMethod, ?int $encryptionMethod): void
    {
        $contents = random_bytes(20001);
        $zipFile = new ZipFile();
        $zipFile->addFromStream(ShortReadStream::open($contents), 'entry');
        $zipFile->getEntry('entry')->setCompressionMethod($compressionMethod);

        if ($encryptionMethod !== null) {
            $zipFile->setPassword(self::PASSWORD, $encryptionMethod);
        }

        self::assertSame($contents, $this->saveAndRead($zipFile));
    }

    /**
     * @return \Generator<string, array{int, int|null}>
     */
    public function provideWriteOptions(): \Generator
    {
        yield 'stored' => [ZipCompressionMethod::STORED, null];
        yield 'deflated' => [ZipCompressionMethod::DEFLATED, null];
        yield 'stored, AES' => [ZipCompressionMethod::STORED, ZipEncryptionMethod::WINZIP_AES_256];
        yield 'deflated, AES' => [ZipCompressionMethod::DEFLATED, ZipEncryptionMethod::WINZIP_AES_256];

        if (\PHP_INT_SIZE === 8) {
            yield 'stored, PKWARE' => [ZipCompressionMethod::STORED, ZipEncryptionMethod::PKWARE];
        }
    }

    /**
     * @throws ZipException
     */
    public function testStreamThatBecameShorter(): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('a', 1000));

        $zipFile = new ZipFile();
        $zipFile->addFromStream($stream, 'entry');
        ftruncate($stream, 100);

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('Unexpected end of data for entry "entry": read 100 of 1000 bytes.');
        $zipFile->outputAsString();
    }

    /**
     * @dataProvider provideStreams
     *
     * @throws ZipException
     */
    public function testAddFromStream(string $type, ?int $compressionMethod): void
    {
        $contents = str_repeat("line of text\n", 3000);
        self::assertTrue(mkdir($this->outputDirname, 0755, true));
        $filename = $this->outputDirname . '/contents';

        if ($type === 'gzip') {
            file_put_contents($filename, gzencode($contents));
            $stream = fopen('compress.zlib://' . $filename, 'rb');
        } else {
            file_put_contents($filename, $contents);
            $stream = $type === 'pipe'
                ? popen(escapeshellarg(\PHP_BINARY) . ' -r ' . escapeshellarg('readfile($argv[1]);') . ' ' . escapeshellarg($filename), 'r')
                : fopen($filename, 'rb');
        }

        $zipFile = new ZipFile();
        $zipFile->addFromStream($stream, 'entry', $compressionMethod);
        $entry = $zipFile->getEntry('entry');
        self::assertSame($compressionMethod ?? ZipCompressionMethod::DEFLATED, $entry->getCompressionMethod());
        self::assertSame(\strlen($contents), $entry->getUncompressedSize());
        self::assertSame(0100000, $entry->getUnixMode() & 0170000);

        // a stream that cannot be rewound must survive several saves
        $zipFile->outputAsString();
        self::assertSame($contents, $this->saveAndRead($zipFile));
    }

    /**
     * @return \Generator<string, array{string, int|null}>
     */
    public function provideStreams(): \Generator
    {
        foreach (['file', 'gzip', 'pipe'] as $type) {
            yield $type . ', auto' => [$type, null];
            yield $type . ', stored' => [$type, ZipCompressionMethod::STORED];
            yield $type . ', deflated' => [$type, ZipCompressionMethod::DEFLATED];
        }
    }

    /**
     * @throws ZipException
     */
    public function testAddFromEmptyStream(): void
    {
        $zipFile = new ZipFile();
        $zipFile->addFromStream(fopen('php://temp', 'w+b'), 'entry', ZipCompressionMethod::DEFLATED);
        self::assertSame('', $this->saveAndRead($zipFile));
    }

    /**
     * @throws ZipException
     */
    public function testAddFromStreamWithoutData(): void
    {
        [$stream, $peer] = stream_socket_pair(
            \DIRECTORY_SEPARATOR === '\\' ? \STREAM_PF_INET : \STREAM_PF_UNIX,
            \STREAM_SOCK_STREAM,
            0
        );
        stream_set_blocking($stream, false);
        fwrite($peer, 'a part of the contents');

        $this->expectException(ZipException::class);
        $this->expectExceptionMessage('Cannot read the whole stream for entry "entry".');
        (new ZipFile())->addFromStream($stream, 'entry');
    }

    /**
     * @throws ZipException
     */
    private function saveAndRead(ZipFile $zipFile): string
    {
        $archive = $zipFile->outputAsString();
        $zipFile->close();

        $zipFile = new ZipFile();
        $zipFile->openFromString($archive);
        $zipFile->setReadPassword(self::PASSWORD);

        try {
            return $zipFile->getEntryContents('entry');
        } finally {
            $zipFile->close();
        }
    }

    /**
     * PHP destroys resources in any order when a script ends.
     */
    public function testChangedStreamIsNotClosedBeforeExit(): void
    {
        $code = 'require ' . var_export(\dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$zipFile = new PhpZip\ZipFile();'
            . '$zipFile->addFromString("a", "12345");'
            . '$zipFile->openFromString($zipFile->outputAsString());'
            . '$stream = $zipFile->getEntryStream("a");'
            . 'fwrite($stream, "6");';
        $script = $this->outputFilename . '.php';
        file_put_contents($script, '<?php ' . $code);

        try {
            exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);
        } finally {
            unlink($script);
        }

        self::assertSame(0, $exitCode, implode(\PHP_EOL, $output));
        self::assertSame([], $output);
    }
}
