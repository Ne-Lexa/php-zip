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
use PhpZip\Util\FilesUtil;
use PhpZip\ZipFile;

/**
 * @internal
 *
 * @small
 */
final class FilesUtilTest extends ZipTestCase
{
    /**
     * @dataProvider provideGlobPatterns
     */
    public function testConvertGlobToRegEx(string $globPattern, string $expectedRegEx): void
    {
        self::assertSame($expectedRegEx, FilesUtil::convertGlobToRegEx($globPattern));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public function provideGlobPatterns(): \Generator
    {
        yield 'plain name' => ['a.txt', 'a\.txt'];
        yield 'wildcards' => ['a*b?.txt', 'a.*b.\.txt'];
        yield 'leading asterisks' => ['**.{xml,json}', '\.(xml|json)'];
        yield 'prefix before braces' => ['logs/*.{log,txt}', 'logs/.*\.(log|txt)'];
        yield 'several groups' => ['{a,b}/x.{c,d}', '(a|b)/x\.(c|d)'];
        yield 'nested groups' => ['x{a,b{c,d}}y', 'x(a|b(c|d))y'];
        yield 'closing brace without a group' => ['a}b', 'a}b'];
        yield 'escaped braces' => ['a\{b\}c', 'a\{b\}c'];
        yield 'comma outside a group' => ['a,b', 'a,b'];
        yield 'escaped comma' => ['a{b\,*,c}d', 'a(b\,.*|c)d'];
        yield 'brackets' => ['file[1].txt', 'file\[1\]\.txt'];
        yield 'escaped brackets' => ['file\[1\].txt', 'file\[1\]\.txt'];
    }

    /**
     * @throws ZipException
     */
    public function testDeleteFromGlobKeepsUnrelatedEntries(): void
    {
        $zipFile = new ZipFile();

        foreach (['logs/a.log', 'logs/b.txt', 'src/catalog.php', 'img/a.jpg', 'file1.txt', 'file[1].txt'] as $name) {
            $zipFile[$name] = 'contents';
        }

        $zipFile->deleteFromGlob('logs/*.{log,txt}');
        self::assertSame(['src/catalog.php', 'img/a.jpg', 'file1.txt', 'file[1].txt'], $zipFile->getListFiles());

        $zipFile->deleteFromGlob('file[1].txt');
        self::assertSame(['src/catalog.php', 'img/a.jpg', 'file1.txt'], $zipFile->getListFiles());
        $zipFile->close();
    }
}
