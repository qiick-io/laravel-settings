<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use InvalidArgumentException;
use Qiick\Settings\UndecryptableSettingException;
use SensitiveParameter;

/**
 * The one place that turns a secret's `encryption` marker and ciphertext into
 * plaintext, and the current marker into new ciphertext.
 *
 * Markers:
 *
 * - `v2:<cipher>:<key id>` (current): the Laravel cipher the row was written
 *   with and a one-way fingerprint of the `APP_KEY` that wrote it. Reads pick
 *   that key from `APP_KEY` / `APP_PREVIOUS_KEYS` and that cipher, so a key
 *   rotation or a change between AES-256 ciphers keeps those rows readable
 *   without a table migration.
 * - `laravel-v1` (legacy): a bare Laravel payload that names neither, read
 *   with the host encrypter (`app.cipher`, `APP_KEY`, `APP_PREVIOUS_KEYS`).
 *
 * Any other marker, an unsupported cipher or a key id no configured key
 * matches fails closed with {@see UndecryptableSettingException}.
 *
 * @internal
 */
final class SecretEnvelope
{
    public const string LEGACY_MARKER = 'laravel-v1';

    private const string CURRENT_VERSION = 'v2';

    /**
     * Encrypt with the current `APP_KEY` and `app.cipher`.
     *
     * @return array{encryption: string, ciphertext: string}
     */
    public static function encrypt(#[SensitiveParameter] string $plaintext): array
    {
        $cipher = self::cipherForWrites();
        $key = self::hostEncrypter()->getKey();

        return [
            'encryption' => self::marker($cipher, $key),
            'ciphertext' => (new Encrypter($key, $cipher))->encryptString($plaintext),
        ];
    }

    /**
     * @param  bool  $mustUseCurrentKey  accept only ciphertext the current `APP_KEY`
     *                                   reads, as an archive bound to it requires
     *
     * @throws UndecryptableSettingException on an unknown marker, an unsupported
     *                                       cipher, a missing key or a payload that
     *                                       does not authenticate; never quotes a value
     */
    public static function decrypt(?string $encryption, #[SensitiveParameter] string $ciphertext, bool $mustUseCurrentKey = false): string
    {
        try {
            return self::encrypterFor($encryption, $mustUseCurrentKey)->decryptString($ciphertext);
        } catch (DecryptException) {
            throw new UndecryptableSettingException('The settings secret could not be decrypted.');
        }
    }

    /** The marker new writes carry, so rotation can skip rows already on it. */
    public static function currentMarker(): string
    {
        return self::marker(self::cipherForWrites(), self::hostEncrypter()->getKey());
    }

    /** New secrets use AES-256. Existing envelopes remain readable for rotation. */
    public static function cipherForWrites(): string
    {
        $cipher = config('app.cipher');
        $cipher = is_string($cipher) ? strtolower($cipher) : null;

        if (! in_array($cipher, ['aes-256-cbc', 'aes-256-gcm'], true)) {
            throw new InvalidArgumentException('app.cipher must be AES-256-CBC or AES-256-GCM for settings encryption.');
        }

        return $cipher;
    }

    /** Whether the marker names a format this version can read. */
    public static function isKnownMarker(?string $encryption): bool
    {
        return $encryption === self::LEGACY_MARKER || self::parsedMarker($encryption) !== null;
    }

    /** @throws UndecryptableSettingException */
    private static function encrypterFor(?string $encryption, bool $mustUseCurrentKey): Encrypter
    {
        $currentKey = self::hostEncrypter()->getKey();

        if ($encryption === self::LEGACY_MARKER) {
            return $mustUseCurrentKey ? new Encrypter($currentKey, self::configuredCipher()) : self::hostEncrypter();
        }

        $parsed = self::parsedMarker($encryption);

        if ($parsed === null) {
            throw new UndecryptableSettingException('The settings secret has an unknown encryption format.');
        }

        $candidateKeys = $mustUseCurrentKey ? [$currentKey] : self::hostEncrypter()->getAllKeys();

        foreach ($candidateKeys as $candidateKey) {
            if (! is_string($candidateKey) || ! hash_equals(self::keyId($candidateKey), $parsed['keyId'])) {
                continue;
            }

            if (! Encrypter::supported($candidateKey, $parsed['cipher'])) {
                throw new UndecryptableSettingException('The settings secret names an unsupported cipher.');
            }

            return new Encrypter($candidateKey, $parsed['cipher']);
        }

        throw new UndecryptableSettingException('No configured APP_KEY or APP_PREVIOUS_KEYS entry matches the settings secret.');
    }

    /** @return array{cipher: string, keyId: string}|null */
    private static function parsedMarker(?string $encryption): ?array
    {
        $parts = explode(':', (string) $encryption);

        if (count($parts) !== 3 || $parts[0] !== self::CURRENT_VERSION || preg_match('/^[0-9a-f]{16}$/', $parts[2]) !== 1) {
            return null;
        }

        return ['cipher' => $parts[1], 'keyId' => $parts[2]];
    }

    private static function marker(string $cipher, #[SensitiveParameter] string $key): string
    {
        return self::CURRENT_VERSION.':'.$cipher.':'.self::keyId($key);
    }

    /** A short one-way fingerprint that names a key without revealing it. */
    private static function keyId(#[SensitiveParameter] string $key): string
    {
        return substr(hash_hmac('sha256', 'qiick-settings-key-id', $key), 0, 16);
    }

    private static function configuredCipher(): string
    {
        $cipher = config('app.cipher');

        if (! is_string($cipher)) {
            throw new UndecryptableSettingException('app.cipher must name the Laravel cipher.');
        }

        return strtolower($cipher);
    }

    private static function hostEncrypter(): Encrypter
    {
        /** @var Encrypter */
        return app(Encrypter::class);
    }
}
