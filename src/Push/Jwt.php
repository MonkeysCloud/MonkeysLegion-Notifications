<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Push;

use OpenSSLAsymmetricKey;

/**
 * Signs the short-lived tokens with which a server proves who it is.
 *
 * @internal
 */
final readonly class Jwt
{
    private OpenSSLAsymmetricKey $key;

    /**
     * @param 'RS256'|'ES256' $algorithm
     */
    public function __construct(#[\SensitiveParameter] string $privateKey, private string $algorithm)
    {
        $key = openssl_pkey_get_private($privateKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $fits = $algorithm === 'RS256'
            ? ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA
            : ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC && ($details['bits'] ?? null) === 256;
        if ($key === false || !$fits) {
            throw new \InvalidArgumentException("The private key cannot be read, or it is not an {$algorithm} key.");
        }
        $this->key = $key;
    }

    /**
     * @param array<string, int|string> $claims
     * @param array<string, string>     $header
     */
    public function sign(array $claims, array $header = []): string
    {
        $input = self::encode(json_encode(['alg' => $this->algorithm, ...$header], JSON_THROW_ON_ERROR))
            . '.' . self::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $signature = '';
        if (!openssl_sign($input, $signature, $this->key, OPENSSL_ALGO_SHA256) || !is_string($signature)) {
            throw new \RuntimeException('The token could not be signed.');
        }

        return $input . '.' . self::encode($this->algorithm === 'ES256' ? self::rawSignature($signature) : $signature);
    }

    /** OpenSSL wraps the two numbers of an ES256 signature in DER. A JWT needs 32 bytes for each. */
    private static function rawSignature(string $der): string
    {
        $offset = 2; // SEQUENCE and its length, which is below 128 for this key size.
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $number = ltrim(substr($der, $offset + 2, $length), "\0");
            $raw .= str_pad($number, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $raw;
    }

    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
