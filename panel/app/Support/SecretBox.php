<?php

namespace App\Support;

use RuntimeException;

/** Enkripsi XChaCha20-Poly1305 dengan kunci master dari luar database. */
class SecretBox
{
    private static function key(): string
    {
        $key = base64_decode((string) config('ssl.master_key'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('MASTER_KEY belum diatur atau bukan 32 byte base64');
        }

        return $key;
    }

    /** $context mengikat ciphertext ke kolomnya, sehingga tidak bisa dipindah ke kolom lain. */
    public static function seal(string $plain, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return 'v1:'.base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, self::key()));
    }

    public static function open(string $sealed, string $context): string
    {
        $raw = base64_decode(substr($sealed, 3), true) ?: '';
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plain = strlen($raw) > $n
            ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $n), $context, substr($raw, 0, $n), self::key())
            : false;
        if ($plain === false) {
            throw new RuntimeException('Data rahasia tidak bisa dibuka. Periksa MASTER_KEY');
        }

        return $plain;
    }
}
