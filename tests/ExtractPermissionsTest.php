<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests;

use PhpZip\Exception\ZipException;
use PhpZip\Tests\Internal\RawZipBuilder;
use PhpZip\ZipFile;

/**
 * The mode stored in an archive must not grant dangerous permissions.
 *
 * @internal
 *
 * @small
 */
final class ExtractPermissionsTest extends ZipTestCase
{
    /**
     * @dataProvider provideModes
     *
     * @throws ZipException
     */
    public function testDangerousModeBitsAreCleared(string $entryName, int $mode, int $expectedPermissions): void
    {
        self::skipTestForWindows();
        self::assertTrue(mkdir($this->outputDirname, 0755, true));

        $zipFile = new ZipFile();
        $zipFile->openFromString(RawZipBuilder::build([
            ['name' => $entryName, 'data' => '', 'unixMode' => $mode],
        ]));
        $zipFile->extractTo($this->outputDirname);
        $zipFile->close();

        clearstatcache();
        $permissions = fileperms($this->outputDirname . '/' . rtrim($entryName, '/')) & 07777;
        self::assertSame(decoct($expectedPermissions), decoct($permissions));
    }

    /**
     * @return \Generator<string, array{string, int, int}>
     */
    public function provideModes(): \Generator
    {
        yield 'setuid file' => ['file', 0104755, 0755];
        yield 'setgid file' => ['file', 0102755, 0755];
        yield 'world-writable file' => ['file', 0100777, 0775];
        yield 'all bits, file' => ['file', 0106666, 0664];
        yield 'setgid directory' => ['dir/', 042755, 0755];
        yield 'world-writable directory' => ['dir/', 040777, 0775];
        yield 'safe file mode is kept' => ['file', 0100640, 0640];
        yield 'executable file mode is kept' => ['file', 0100775, 0775];
        yield 'safe directory mode is kept' => ['dir/', 040700, 0700];
    }
}
