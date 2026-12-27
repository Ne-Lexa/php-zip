<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\Util;

use PhpZip\Exception\RuntimeException;

/**
 * Crypto Utils.
 *
 * @internal
 */
final class CryptoUtil
{
    /**
     * Encrypts whole blocks in the ECB mode without padding. It must be used
     * only to get the key stream for other modes.
     *
     * @param string $data Data, its length must be a multiple of the block size
     * @param string $key  Aes key
     */
    public static function encryptAesEcb(string $data, string $key): string
    {
        if (!\extension_loaded('openssl')) {
            throw new RuntimeException('Openssl extension not loaded');
        }

        /** @noinspection PhpComposerExtensionStubsInspection */
        $result = openssl_encrypt(
            $data,
            'AES-' . (\strlen($key) * 8) . '-ECB',
            $key,
            \OPENSSL_RAW_DATA | \OPENSSL_ZERO_PADDING
        );

        if ($result === false) {
            throw new RuntimeException('Cannot encrypt data with AES');
        }

        return $result;
    }
}
