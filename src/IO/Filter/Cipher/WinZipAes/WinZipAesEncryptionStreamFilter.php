<?php

declare(strict_types=1);

/*
 * This file is part of the nelexa/zip package.
 * (c) Ne-Lexa <https://github.com/Ne-Lexa/php-zip>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpZip\IO\Filter\Cipher\WinZipAes;

use PhpZip\Exception\RuntimeException;
use PhpZip\Model\Extra\Fields\WinZipAesExtraField;
use PhpZip\Model\ZipEntry;

/**
 * Encrypt WinZip AES stream.
 */
class WinZipAesEncryptionStreamFilter extends \php_user_filter
{
    public const FILTER_NAME = 'phpzip.encryption.winzipaes';

    private string $buffer;

    private int $remaining = 0;

    private ZipEntry $entry;

    private int $size;

    private ?WinZipAesContext $context = null;

    public static function register(): bool
    {
        return stream_filter_register(self::FILTER_NAME, __CLASS__);
    }

    /**
     * @noinspection DuplicatedCode
     */
    public function onCreate(): bool
    {
        if (!isset($this->params['entry'])) {
            return false;
        }

        if (!($this->params['entry'] instanceof ZipEntry)) {
            throw new \RuntimeException('ZipEntry expected');
        }
        $this->entry = $this->params['entry'];

        if (
            $this->entry->getPassword() === null
            || !$this->entry->isEncrypted()
            || !$this->entry->hasExtraField(WinZipAesExtraField::HEADER_ID)
        ) {
            return false;
        }

        $this->size = (int) $this->params['size'];
        $this->context = null;
        $this->buffer = '';

        return true;
    }

    public function filter($in, $out, &$consumed, $closing): int
    {
        // Nothing is written for an entry without data, but the salt, the password
        // verifier and the authentication code are still required.
        if ($closing && $this->size === 0 && $this->context === null) {
            $this->context = $this->createContext($salt);
            $header = $salt . $this->context->getPasswordVerifier() . $this->context->getHmac();
            stream_bucket_append($out, stream_bucket_new($this->stream, $header));

            return \PSFS_PASS_ON;
        }

        while ($bucket = stream_bucket_make_writeable($in)) {
            $this->buffer .= $bucket->data;
            $this->remaining += $bucket->datalen;

            if ($this->remaining > $this->size) {
                $this->buffer = substr($this->buffer, 0, $this->size - $this->remaining);
                $this->remaining = $this->size;
            }

            $encryptionText = '';

            // write header
            if ($this->context === null) {
                $this->context = $this->createContext($salt);
                $encryptionText .= $salt . $this->context->getPasswordVerifier();
            }

            // encrypt data
            $limit = \strlen($this->buffer);
            $isLast = $this->remaining === $this->size;

            if (!$isLast) {
                // keep an incomplete block until the rest of it is received
                $limit -= $limit % WinZipAesContext::BLOCK_SIZE;
            }

            if ($limit > 0) {
                $encryptionText .= $this->context->encrypt(substr($this->buffer, 0, $limit));
                $this->buffer = (string) substr($this->buffer, $limit);
            }

            if ($isLast) {
                $encryptionText .= $this->context->getHmac();
            }

            $bucket->data = $encryptionText;
            $consumed += $bucket->datalen;

            stream_bucket_append($out, $bucket);
        }

        return \PSFS_PASS_ON;
    }

    /**
     * @param string|null $salt generated salt
     *
     * @param-out string $salt
     */
    private function createContext(?string &$salt): WinZipAesContext
    {
        /** @var WinZipAesExtraField|null $winZipExtra */
        $winZipExtra = $this->entry->getExtraField(WinZipAesExtraField::HEADER_ID);

        if ($winZipExtra === null) {
            throw new RuntimeException('$winZipExtra is null');
        }
        /** @psalm-var positive-int $saltSize */
        $saltSize = $winZipExtra->getSaltSize();

        try {
            $salt = random_bytes($saltSize);
        } catch (\Exception $e) {
            throw new \RuntimeException('Oops, our server is bust and cannot generate any random data.', 1, $e);
        }
        $password = $this->entry->getPassword();

        if ($password === null) {
            throw new RuntimeException('$password is null');
        }

        return new WinZipAesContext(
            $winZipExtra->getEncryptionStrength(),
            $password,
            $salt
        );
    }
}
