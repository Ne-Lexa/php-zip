<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Exception\InvalidArgumentException;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * The error handler of the application must be restored after a failure.
 *
 * @internal
 *
 * @small
 */
final class ErrorHandlerTest extends ZipTestCase
{
    /**
     * @throws ZipException
     */
    public function testExtractTo(): void
    {
        // The directory is in the way of the extracted file.
        self::assertTrue(mkdir($this->outputDirname . '/file', 0755, true));
        $zipFile = new ZipFile();
        $zipFile['file'] = 'contents';

        $this->assertErrorHandlerRestored(
            ZipException::class,
            function () use ($zipFile): void {
                $zipFile->extractTo($this->outputDirname);
            }
        );
    }

    /**
     * @throws ZipException
     */
    public function testOpenFile(): void
    {
        self::skipTestForWindows();
        self::skipTestForRootUser();

        self::assertNotFalse(file_put_contents($this->outputFilename, 'contents'));
        self::assertTrue(chmod($this->outputFilename, 0222));

        $this->assertErrorHandlerRestored(
            InvalidArgumentException::class,
            function (): void {
                (new ZipFile())->openFile($this->outputFilename);
            }
        );
    }

    public function testSaveAsFile(): void
    {
        $zipFile = new ZipFile();
        $zipFile['file'] = 'contents';

        $this->assertErrorHandlerRestored(
            InvalidArgumentException::class,
            function () use ($zipFile): void {
                $zipFile->saveAsFile($this->outputDirname . '/missing/file.zip');
            }
        );
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    private function assertErrorHandlerRestored(string $exceptionClass, callable $callback): void
    {
        $handler = static fn (): bool => true;
        set_error_handler($handler);
        $exception = null;

        try {
            $callback();
        } catch (\Throwable $e) {
            $exception = $e;
        }

        $current = set_error_handler(null);
        restore_error_handler();

        // Remove the leaked handlers, so that they do not affect other tests.
        for ($i = 0; $i < 10 && $current !== $handler; $i++) {
            restore_error_handler();
            $top = set_error_handler(null);
            restore_error_handler();

            if ($top === $handler) {
                break;
            }
        }
        restore_error_handler();

        self::assertInstanceOf($exceptionClass, $exception);
        self::assertSame($handler, $current);
    }
}
