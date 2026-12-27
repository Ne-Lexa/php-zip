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
use PhpZip\Exception\ZipAuthenticationException;
use PhpZip\Util\CryptoUtil;

/**
 * WinZip Aes Encryption.
 *
 * @see https://pkware.cachefly.net/webdocs/casestudies/APPNOTE.TXT APPENDIX E
 * @see https://www.winzip.com/win/en/aes_info.html
 *
 * @internal
 */
class WinZipAesContext
{
    /** @var int AES Block size */
    public const BLOCK_SIZE = self::IV_SIZE;

    /** @var int Footer size */
    public const FOOTER_SIZE = 10;

    /** @var int The iteration count for the derived keys of the cipher, KLAC and MAC. */
    public const ITERATION_COUNT = 1000;

    /** @var int Password verifier size */
    public const PASSWORD_VERIFIER_SIZE = 2;

    /** @var int IV size */
    public const IV_SIZE = 16;

    /** @var int maximum length of the data that is encrypted at once */
    private const MAX_CRYPT_LENGTH = 8192;

    /** @var int number of the last used counter block */
    private int $counter = 0;

    private string $key;

    private \HashContext $hmacContext;

    private string $passwordVerifier;

    public function __construct(int $encryptionStrengthBits, string $password, string $salt)
    {
        if ($password === '') {
            throw new RuntimeException('$password is empty');
        }

        if (empty($salt)) {
            throw new RuntimeException('$salt is empty');
        }

        // WinZip 99-character limit https://sourceforge.net/p/p7zip/discussion/383044/thread/c859a2f0/
        $password = substr($password, 0, 99);

        $keyStrengthBytes = (int) ($encryptionStrengthBits / 8);
        $hashLength = $keyStrengthBytes * 2 + self::PASSWORD_VERIFIER_SIZE * 8;

        $hash = hash_pbkdf2(
            'sha1',
            $password,
            $salt,
            self::ITERATION_COUNT,
            $hashLength,
            true
        );

        $this->key = substr($hash, 0, $keyStrengthBytes);
        $sha1Mac = substr($hash, $keyStrengthBytes, $keyStrengthBytes);
        $this->hmacContext = hash_init('sha1', \HASH_HMAC, $sha1Mac);
        $this->passwordVerifier = substr($hash, 2 * $keyStrengthBytes, self::PASSWORD_VERIFIER_SIZE);
    }

    /**
     * @param string $header salt and password verifier stored before the encrypted data
     *
     * @throws ZipAuthenticationException if the password is wrong
     */
    public static function createFromHeader(int $encryptionStrengthBits, string $password, string $header): self
    {
        $context = new self(
            $encryptionStrengthBits,
            $password,
            substr($header, 0, -self::PASSWORD_VERIFIER_SIZE)
        );

        if (substr($header, -self::PASSWORD_VERIFIER_SIZE) !== $context->getPasswordVerifier()) {
            throw new ZipAuthenticationException('Invalid password');
        }

        return $context;
    }

    public function getPasswordVerifier(): string
    {
        return $this->passwordVerifier;
    }

    /**
     * Adds encrypted data to the authentication code without decrypting it.
     */
    public function updateHmac(string $encryptedData): void
    {
        hash_update($this->hmacContext, $encryptedData);
    }

    /**
     * Decrypts the next part of the data. The length of every part except the
     * last one must be a multiple of the block size.
     */
    public function decryption(string $data): string
    {
        hash_update($this->hmacContext, $data);

        return $this->applyKeyStream($data);
    }

    /**
     * Encrypts the next part of the data. The length of every part except the
     * last one must be a multiple of the block size.
     */
    public function encrypt(string $data): string
    {
        $encryptionData = $this->applyKeyStream($data);
        hash_update($this->hmacContext, $encryptionData);

        return $encryptionData;
    }

    /**
     * WinZip AES uses the CTR mode with a little-endian counter. OpenSSL has
     * only a big-endian one, which gives the same result just for one block.
     * So the counters of many blocks are encrypted at once in the ECB mode.
     */
    private function applyKeyStream(string $data): string
    {
        $result = '';

        foreach (str_split($data, self::MAX_CRYPT_LENGTH) as $chunk) {
            $counters = [];

            for ($i = (int) ceil(\strlen($chunk) / self::BLOCK_SIZE); $i > 0; $i--) {
                $counters[] = ++$this->counter;
                $counters[] = 0;
            }
            $result .= $chunk ^ CryptoUtil::encryptAesEcb(pack('P*', ...$counters), $this->key);
        }

        return $result;
    }

    /**
     * @throws ZipAuthenticationException
     */
    public function checkAuthCode(string $authCode): void
    {
        $hmac = $this->getHmac();

        // check authenticationCode
        if (!hash_equals($hmac, $authCode)) {
            throw new ZipAuthenticationException('Authenticated WinZip AES entry content has been tampered with.');
        }
    }

    public function getHmac(): string
    {
        return substr(
            // a finalized context cannot be used for decryption anymore
            hash_final(hash_copy($this->hmacContext), true),
            0,
            self::FOOTER_SIZE
        );
    }
}
