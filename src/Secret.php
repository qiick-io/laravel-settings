<?php

declare(strict_types=1);

namespace Qiick\Settings;

use JsonSerializable;
use LogicException;
use Qiick\Settings\Support\SecretEnvelope;
use SensitiveParameter;
use Stringable;

/** @api Holds encrypted setting data and redacts it in diagnostic output and serialization. */
final readonly class Secret implements JsonSerializable, Stringable
{
    private const string REDACTED = '[redacted]';

    private function __construct(
        #[SensitiveParameter] private string $ciphertext,
        private ?string $encryption,
        #[SensitiveParameter] private string $associatedData,
    ) {}

    /** @internal */
    public static function fromCiphertext(
        #[SensitiveParameter] string $ciphertext,
        ?string $encryption,
        #[SensitiveParameter] string $associatedData,
    ): self {
        return new self($ciphertext, $encryption, $associatedData);
    }

    public function reveal(): string
    {
        return SecretEnvelope::decrypt($this->encryption, $this->ciphertext, $this->associatedData);
    }

    public function __toString(): string
    {
        return self::REDACTED;
    }

    /** @return array{value: string} */
    public function __debugInfo(): array
    {
        return ['value' => self::REDACTED];
    }

    public function jsonSerialize(): string
    {
        return self::REDACTED;
    }

    /** @return array{value: string} */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('A serialized setting secret cannot be restored.');
    }
}
