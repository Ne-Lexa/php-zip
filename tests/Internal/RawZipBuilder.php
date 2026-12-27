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
 * Builds ZIP archives byte by byte, including deliberately malformed ones
 * that the library itself would never write.
 */
final class RawZipBuilder
{
    /**
     * Supported entry keys:
     *  - name (string, required);
     *  - data (string) raw entry data;
     *  - unixMode (int) the unix mode with the file type bits;
     *  - size (int) the declared uncompressed size, stored as ZIP64.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function build(array $entries): string
    {
        $local = '';
        $central = '';

        foreach ($entries as $entry) {
            $name = $entry['name'];
            $data = $entry['data'] ?? '';
            $size = \strlen($data);
            $extra = '';

            if (isset($entry['size'])) {
                $size = 0xFFFFFFFF;
                $extra = pack('vvP', 0x0001, 8, $entry['size']);
            }

            $crc = crc32($data);
            $madeBy = isset($entry['unixMode']) ? 0x0314 : 20;
            $externalAttributes = ($entry['unixMode'] ?? 0) << 16;
            $offset = \strlen($local);

            $local .= pack(
                'VvvvVVVVvv',
                0x04034B50,
                20,
                0,
                0,
                0x210000,
                $crc,
                \strlen($data),
                $size,
                \strlen($name),
                0
            ) . $name . $data;
            $central .= pack(
                'VvvvvVVVVvvvvvVV',
                0x02014B50,
                $madeBy,
                20,
                0,
                0,
                0x210000,
                $crc,
                \strlen($data),
                $size,
                \strlen($name),
                \strlen($extra),
                0,
                0,
                0,
                $externalAttributes,
                $offset
            ) . $name . $extra;
        }

        $count = \count($entries);

        return $local . $central
            . pack('VvvvvVVv', 0x06054B50, 0, 0, $count, $count, \strlen($central), \strlen($local), 0);
    }
}
