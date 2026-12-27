<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Util;

use PhpZip\Exception\ZipException;
use PhpZip\Util\Iterator\IgnoreFilesFilterIterator;
use PhpZip\Util\Iterator\IgnoreFilesRecursiveFilterIterator;

/**
 * Files util.
 *
 * @internal
 */
final class FilesUtil
{
    /** @var int limit of symlinks in one path, the same as in Linux */
    private const MAX_FOLLOWED_SYMLINKS = 40;

    /**
     * Is empty directory.
     *
     * @param string $dir Directory
     */
    public static function isEmptyDir(string $dir): bool
    {
        if (!is_readable($dir)) {
            return false;
        }

        return \count(scandir($dir)) === 2;
    }

    /**
     * Remove recursive directory.
     *
     * @param string $dir directory path
     */
    public static function removeDir(string $dir): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var \SplFileInfo $fileInfo */
        foreach ($files as $fileInfo) {
            $function = ($fileInfo->isDir() ? 'rmdir' : 'unlink');
            $function($fileInfo->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Convert glob pattern to regex pattern.
     *
     * The result has no delimiters and no anchors. The characters "~", "%"
     * and "@" are escaped, so they can be used as the delimiter.
     */
    public static function convertGlobToRegEx(string $globPattern): string
    {
        // Successive asterisks mean the same as one, but slow down the regex
        $globPattern = preg_replace('~(?<!\\\\)\*+~', '*', $globPattern);
        $escaping = false;
        $inCurrent = 0;
        $chars = str_split($globPattern);
        $regexPattern = '';

        foreach ($chars as $currentChar) {
            switch ($currentChar) {
                case '*':
                    $regexPattern .= ($escaping ? '\\*' : '.*');
                    $escaping = false;
                    break;

                case '?':
                    $regexPattern .= ($escaping ? '\\?' : '.');
                    $escaping = false;
                    break;

                case '.':
                case '(':
                case ')':
                case '[':
                case ']':
                case '+':
                case '|':
                case '^':
                case '$':
                case '@':
                case '%':
                case '~':
                    $regexPattern .= '\\' . $currentChar;
                    $escaping = false;
                    break;

                case '\\':
                    if ($escaping) {
                        $regexPattern .= '\\\\';
                        $escaping = false;
                    } else {
                        $escaping = true;
                    }
                    break;

                case '{':
                    if ($escaping) {
                        $regexPattern .= '\\{';
                    } else {
                        $regexPattern .= '(';
                        $inCurrent++;
                    }
                    $escaping = false;
                    break;

                case '}':
                    if ($inCurrent > 0 && !$escaping) {
                        $regexPattern .= ')';
                        $inCurrent--;
                    } elseif ($escaping) {
                        $regexPattern .= '\\}';
                    } else {
                        $regexPattern .= '}';
                    }
                    $escaping = false;
                    break;

                case ',':
                    if ($inCurrent > 0 && !$escaping) {
                        $regexPattern .= '|';
                    } elseif ($escaping) {
                        $regexPattern .= '\\,';
                    } else {
                        $regexPattern .= ',';
                    }
                    $escaping = false;
                    break;
                default:
                    $escaping = false;
                    $regexPattern .= $currentChar;
            }
        }

        return $regexPattern;
    }

    /**
     * Search files.
     *
     * @return array Searched file list
     */
    public static function fileSearchWithIgnore(string $inputDir, bool $recursive = true, array $ignoreFiles = []): array
    {
        if ($recursive) {
            $directoryIterator = new \RecursiveDirectoryIterator($inputDir);

            if (!empty($ignoreFiles)) {
                $directoryIterator = new IgnoreFilesRecursiveFilterIterator($directoryIterator, $ignoreFiles);
            }
            $iterator = new \RecursiveIteratorIterator($directoryIterator);
        } else {
            $directoryIterator = new \DirectoryIterator($inputDir);

            if (!empty($ignoreFiles)) {
                $directoryIterator = new IgnoreFilesFilterIterator($directoryIterator, $ignoreFiles);
            }
            $iterator = new \IteratorIterator($directoryIterator);
        }

        $fileList = [];

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $fileList[] = $file->getPathname();
            }
        }

        return $fileList;
    }

    /**
     * Search files from glob pattern.
     *
     * @return array Searched file list
     */
    public static function globFileSearch(string $globPattern, int $flags = 0, bool $recursive = true): array
    {
        $files = glob($globPattern, $flags);

        if (!$recursive) {
            return $files;
        }

        foreach (glob(\dirname($globPattern) . \DIRECTORY_SEPARATOR . '*', \GLOB_ONLYDIR | \GLOB_NOSORT) as $dir) {
            // Unpacking the argument via ... is supported starting from php 5.6 only
            /** @noinspection SlowArrayOperationsInLoopInspection */
            $files = array_merge($files, self::globFileSearch($dir . \DIRECTORY_SEPARATOR . basename($globPattern), $flags, $recursive));
        }

        return $files;
    }

    /**
     * Search files from regex pattern.
     *
     * @return array Searched file list
     */
    public static function regexFileSearch(string $folder, string $pattern, bool $recursive = true): array
    {
        if ($recursive) {
            $directoryIterator = new \RecursiveDirectoryIterator($folder);
            $iterator = new \RecursiveIteratorIterator($directoryIterator);
        } else {
            $directoryIterator = new \DirectoryIterator($folder);
            $iterator = new \IteratorIterator($directoryIterator);
        }

        $regexIterator = new \RegexIterator($iterator, $pattern, \RegexIterator::MATCH);
        $fileList = [];

        foreach ($regexIterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $fileList[] = $file->getPathname();
            }
        }

        return $fileList;
    }

    /**
     * Convert bytes to human size.
     *
     * @param int         $size Size bytes
     * @param string|null $unit Unit support 'GB', 'MB', 'KB'
     */
    public static function humanSize(int $size, ?string $unit = null): string
    {
        if (($unit === null && $size >= 1 << 30) || $unit === 'GB') {
            return number_format($size / (1 << 30), 2) . 'GB';
        }

        if (($unit === null && $size >= 1 << 20) || $unit === 'MB') {
            return number_format($size / (1 << 20), 2) . 'MB';
        }

        if (($unit === null && $size >= 1 << 10) || $unit === 'KB') {
            return number_format($size / (1 << 10), 2) . 'KB';
        }

        return number_format($size) . ' bytes';
    }

    /**
     * Normalizes zip path.
     *
     * Treats both "/" and "\" as path separators, removes "." and ".."
     * components and rejects absolute, drive-relative, UNC and stream-wrapper
     * style names, so that a crafted archive cannot escape the extraction
     * directory (Zip Slip). See issues #39, #100. Names that end with "\" or
     * with a dot segment are rejected too, because they have no file name.
     *
     * @param string $path Zip path
     *
     * @throws ZipException if the entry name is unsafe
     */
    public static function normalizeZipPath(string $path): string
    {
        if (strpos($path, "\0") !== false) {
            throw new ZipException(\sprintf('Invalid zip entry name "%s": contains NUL byte', $path));
        }

        // A Windows drive-relative name ("C:evil.txt", "C:\dir\file.txt"),
        // a UNC path ("\\server\share\file") or a stream-wrapper-like name
        // would bypass the extraction directory when joined with it.
        if (preg_match('#^([A-Za-z]:|\\\\\\\\|[A-Za-z0-9+.-]+://)#', $path) === 1) {
            throw new ZipException(\sprintf('Invalid zip entry name "%s": absolute or unsafe path', $path));
        }

        // Without the last component the entry would be written under the name
        // of its parent: "shell.php/." as "shell.php". Directories end with "/".
        if (preg_match('#(^|[/\\\\])\.\.?$|\\\\$#D', $path) === 1) {
            throw new ZipException(\sprintf('Invalid zip entry name "%s": no file name', $path));
        }

        $parts = preg_split('#[/\\\\]#', $path);

        return implode(
            \DIRECTORY_SEPARATOR,
            array_filter(
                $parts === false ? [] : $parts,
                static fn ($part) => $part !== '.' && $part !== '..'
            )
        );
    }

    /**
     * Returns whether the file path is an absolute path.
     *
     * @param string $file A file path
     *
     * @see source symfony filesystem component
     */
    public static function isAbsolutePath(string $file): bool
    {
        return strspn($file, '/\\', 0, 1)
            || (
                \strlen($file) > 3 && ctype_alpha($file[0])
                && $file[1] === ':'
                && strspn($file, '/\\', 2, 1)
            )
            || parse_url($file, \PHP_URL_SCHEME) !== null;
    }

    public static function symlink(string $target, string $path, bool $allowSymlink): bool
    {
        if (\DIRECTORY_SEPARATOR === '\\' || !$allowSymlink) {
            return file_put_contents($path, $target) !== false;
        }

        // PHP follows an existing dangling link and would create the new one in
        // another directory, where its relative target has another meaning.
        if (is_link($path)) {
            return false;
        }

        return symlink($target, $path);
    }

    /**
     * Checks that a symlink target stays inside the given extraction root.
     * See issue #101.
     *
     * The target is resolved the way the operating system does it: ".." is
     * applied to the directory a link leads to, not to the link name. A ".."
     * after a component that does not exist is rejected, because the result
     * depends on what is created there later. In this case the path of the
     * component is returned in $missingPath, and the check can be repeated
     * after this path has been created.
     *
     * @param string      $target       the raw symlink target stored in the zip entry
     * @param string      $linkPath     the filesystem path of the link being created
     * @param string      $rootRealPath the realpath of the extraction directory
     * @param string|null $missingPath  the path that must exist to resolve the target
     */
    public static function isSymlinkTargetInsideRoot(
        string $target,
        string $linkPath,
        string $rootRealPath,
        ?string &$missingPath = null
    ): bool {
        $missingPath = null;
        $rootRealPath = rtrim($rootRealPath, '/');

        if ($rootRealPath === ''
            || $target === ''
            || \strlen($target) > \PHP_MAXPATHLEN
            || strpos($target, "\0") !== false
            || self::isAbsolutePath($target)
            // "\" is a part of the name here, but a separator on Windows
            || preg_match('#(^|[/\\\\])\.\.\\\\|\\\\\.\.([/\\\\]|$)#', $target) === 1
        ) {
            return false;
        }

        $path = realpath(\dirname($linkPath));

        if ($path === false) {
            return false;
        }

        $path = rtrim($path, '/');
        $parts = explode('/', $target);
        $firstMissingPath = null;
        $followedLinks = 0;

        while ($parts !== []) {
            $part = array_shift($parts);

            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($firstMissingPath !== null) {
                    $missingPath = $firstMissingPath;

                    return false;
                }

                if (!is_dir($path . '/')) {
                    return false;
                }
                $path = substr($path, 0, (int) strrpos($path, '/'));

                continue;
            }

            $path .= '/' . $part;

            if ($firstMissingPath !== null) {
                continue;
            }

            if (is_link($path)) {
                $linkTarget = readlink($path);

                if ($linkTarget === false || ++$followedLinks > self::MAX_FOLLOWED_SYMLINKS) {
                    return false;
                }
                $path = $linkTarget[0] === '/' ? '' : substr($path, 0, (int) strrpos($path, '/'));
                $parts = array_merge(explode('/', $linkTarget), $parts);
            } elseif (!file_exists($path)) {
                $firstMissingPath = $path;
            }
        }

        return $path === $rootRealPath || strpos($path, $rootRealPath . '/') === 0;
    }

    public static function isBadCompressionFile(string $file): bool
    {
        $badCompressFileExt = [
            'dic',
            'dng',
            'f4v',
            'flipchart',
            'h264',
            'lrf',
            'mobi',
            'mts',
            'nef',
            'pspimage',
        ];

        $ext = strtolower(pathinfo($file, \PATHINFO_EXTENSION));

        if (\in_array($ext, $badCompressFileExt, true)) {
            return true;
        }

        $mimeType = self::getMimeTypeFromFile($file);

        return self::isBadCompressionMimeType($mimeType);
    }

    public static function isBadCompressionMimeType(string $mimeType): bool
    {
        static $badDeflateCompMimeTypes = [
            'application/epub+zip',
            'application/gzip',
            'application/vnd.debian.binary-package',
            'application/vnd.oasis.opendocument.graphics',
            'application/vnd.oasis.opendocument.presentation',
            'application/vnd.oasis.opendocument.text',
            'application/vnd.oasis.opendocument.text-master',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.rn-realmedia',
            'application/x-7z-compressed',
            'application/x-arj',
            'application/x-bzip2',
            'application/x-hwp',
            'application/x-lzip',
            'application/x-lzma',
            'application/x-ms-reader',
            'application/x-rar',
            'application/x-rpm',
            'application/x-stuffit',
            'application/x-tar',
            'application/x-xz',
            'application/zip',
            'application/zlib',
            'audio/flac',
            'audio/mpeg',
            'audio/ogg',
            'audio/vnd.dolby.dd-raw',
            'audio/webm',
            'audio/x-ape',
            'audio/x-hx-aac-adts',
            'audio/x-m4a',
            'audio/x-m4a',
            'audio/x-wav',
            'image/gif',
            'image/heic',
            'image/jp2',
            'image/jpeg',
            'image/png',
            'image/vnd.djvu',
            'image/webp',
            'image/x-canon-cr2',
            'video/ogg',
            'video/webm',
            'video/x-matroska',
            'video/x-ms-asf',
            'x-epoc/x-sisx-app',
        ];

        return \in_array($mimeType, $badDeflateCompMimeTypes, true);
    }

    /**
     * @noinspection PhpComposerExtensionStubsInspection
     */
    public static function getMimeTypeFromFile(string $file): string
    {
        if (\function_exists('mime_content_type')) {
            return mime_content_type($file);
        }

        return 'application/octet-stream';
    }

    /**
     * @noinspection PhpComposerExtensionStubsInspection
     */
    public static function getMimeTypeFromString(string $contents): string
    {
        $finfo = new \finfo(\FILEINFO_MIME);
        $mimeType = $finfo->buffer($contents);

        if ($mimeType === false) {
            $mimeType = 'application/octet-stream';
        }

        return explode(';', $mimeType)[0];
    }
}
