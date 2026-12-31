<?php

namespace App\Services;

use RuntimeException;

final class TelegramBotTokenService
{
    public function decrypt(string $encryptedToken): string
    {
        $key = trim((string) (getenv('APP_ENCRYPTION_KEY')
            ?: ($_ENV['APP_ENCRYPTION_KEY'] ?? $_SERVER['APP_ENCRYPTION_KEY'] ?? '')));
        if ($key === '') {
            throw new RuntimeException('APP_ENCRYPTION_KEY is not configured.');
        }

        $packed = base64_decode($encryptedToken, true);
        if ($packed === false || strlen($packed) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Invalid encrypted Telegram Bot token.');
        }

        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, hash('sha256', $key, true));
        if ($plain === false || $plain === '') {
            throw new RuntimeException('Unable to decrypt Telegram Bot token.');
        }

        return $plain;
    }
}
