<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Tests\Internal;

/**
 * Read-only stream wrapper that returns fewer bytes than requested,
 * as network based wrappers do.
 */
final class ShortReadStream
{
    private const PROTOCOL = 'phpzip-short-read';

    private const MAX_READ = 1000;

    /** @var resource|null */
    public $context;

    private static string $contents = '';

    private int $position = 0;

    /**
     * @return resource
     */
    public static function open(string $contents)
    {
        if (!\in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }
        self::$contents = $contents;

        return fopen(self::PROTOCOL . '://archive', 'rb');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $data = (string) substr(self::$contents, $this->position, min($count, self::MAX_READ));
        $this->position += \strlen($data);

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->position >= \strlen(self::$contents);
    }

    public function stream_seek(int $offset, int $whence = \SEEK_SET): bool
    {
        if ($whence === \SEEK_CUR) {
            $offset += $this->position;
        } elseif ($whence === \SEEK_END) {
            $offset += \strlen(self::$contents);
        }
        $this->position = $offset;

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_stat(): array
    {
        return ['size' => \strlen(self::$contents)];
    }
}
