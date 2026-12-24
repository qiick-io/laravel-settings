<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use InvalidArgumentException;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\UndecryptableSettingException;
use SensitiveParameter;

/**
 * The one place that turns a secret's `encryption` marker and ciphertext into
 * plaintext, and the current marker into new ciphertext.
 *
 * Markers:
 *
 * - `v3:<cipher>:<key id>` (current): the cipher and key fingerprint as in v2,
 *   with a per-row key derived from the authenticated row identity.
 * - `v2:<cipher>:<key id>` (legacy): the Laravel cipher the row was written
 *   with and a one-way fingerprint of the `APP_KEY` that wrote it. Reads pick
 *   that key from `APP_KEY` / `APP_PREVIOUS_KEYS` and that cipher, so a key
 *   rotation or a change between AES-256 ciphers keeps those rows readable
 *   without a table migration.
 * - `laravel-v1` (legacy): a bare Laravel payload that names neither, read
 *   with the host encrypter (`app.cipher`, `APP_KEY`, `APP_PREVIOUS_KEYS`).
 *
 * The legacy payloads authenticate under the plain `APP_KEY`, exactly like every other value the
 * application encrypts, so nothing proves that a payload was written as a settings secret. They are
 * read only while `settings.encryption.accept_legacy` is on.
 *
 * Any other marker, an unsupported cipher or a key id no configured key
 * matches fails closed with {@see UndecryptableSettingException}.
 *
 * @internal
 */
final class SecretEnvelope
{
    public const string LEGACY_MARKER = 'laravel-v1';

    private const string CURRENT_VERSION = 'v3';

    /** Encode the natural key unambiguously, including a null organisation. */
    public static function associatedData(#[SensitiveParameter] ScopeRef $scope, string $group, string $key): string
    {
        return serialize([$scope->scope, $scope->id, $scope->organisationId, $group, $key]);
    }

    /**
     * Encrypt with the current `APP_KEY` and `app.cipher`.
     *
     * @return array{encryption: string, ciphertext: string}
     */
    public static function encrypt(#[SensitiveParameter] string $plaintext, #[SensitiveParameter] string $associatedData): array
    {
        $cipher = self::cipherForWrites();
        $key = self::hostEncrypter()->getKey();

        return [
            'encryption' => self::marker($cipher, $key),
            'ciphertext' => self::boundEncrypter($key, $cipher, $associatedData)->encryptString($plaintext),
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
    public static function decrypt(
        ?string $encryption,
        #[SensitiveParameter] string $ciphertext,
        #[SensitiveParameter] string $associatedData,
        bool $mustUseCurrentKey = false,
    ): string {
        try {
            return self::encrypterFor($encryption, $associatedData, $mustUseCurrentKey)->decryptString($ciphertext);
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

    /** Whether the marker names a known format that does not authenticate the row identity. */
    public static function isLegacyMarker(?string $encryption): bool
    {
        return $encryption === self::LEGACY_MARKER || (self::parsedMarker($encryption)['version'] ?? self::CURRENT_VERSION) !== self::CURRENT_VERSION;
    }

    /** @throws UndecryptableSettingException */
    private static function encrypterFor(?string $encryption, #[SensitiveParameter] string $associatedData, bool $mustUseCurrentKey): Encrypter
    {
        if (self::isLegacyMarker($encryption) && ! app(SettingsConfig::class)->shouldAcceptLegacySecrets()) {
            throw new UndecryptableSettingException('The settings secret uses a legacy encryption format, which settings.encryption.accept_legacy does not allow.');
        }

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

            return $parsed['version'] === self::CURRENT_VERSION
                ? self::boundEncrypter($candidateKey, $parsed['cipher'], $associatedData)
                : new Encrypter($candidateKey, $parsed['cipher']);
        }

        throw new UndecryptableSettingException('No configured APP_KEY or APP_PREVIOUS_KEYS entry matches the settings secret.');
    }

    /** @return array{version: string, cipher: string, keyId: string}|null */
    private static function parsedMarker(?string $encryption): ?array
    {
        $parts = explode(':', (string) $encryption);

        if (count($parts) !== 3 || ! in_array($parts[0], ['v2', self::CURRENT_VERSION], true) || preg_match('/^[0-9a-f]{16}$/', $parts[2]) !== 1) {
            return null;
        }

        return ['version' => $parts[0], 'cipher' => $parts[1], 'keyId' => $parts[2]];
    }

    /**
     * Laravel's encrypter has no AAD argument. Derive its key with the row identity
     * as HKDF context so both CBC and GCM authenticate that identity. Domain and
     * cipher separation also prevent relabelling a v3 payload as a legacy secret.
     */
    private static function boundEncrypter(
        #[SensitiveParameter] string $key,
        string $cipher,
        #[SensitiveParameter] string $associatedData,
    ): Encrypter {
        return new Encrypter(hash_hkdf('sha256', $key, strlen($key), 'qiick-settings-v3:'.$cipher.':'.$associatedData), $cipher);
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
