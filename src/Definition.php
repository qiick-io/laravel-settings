<?php

declare(strict_types=1);

namespace Qiick\Settings;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use Qiick\Settings\Support\StorageIdentifier;
use SensitiveParameter;
use Throwable;
use TypeError;

/**
 * Declares one setting's type and ownership. The group is `app` and the only
 * allowed scope is `instance` unless the application chooses other values.
 *
 * JSON definitions accept lists and associative arrays. Enum definitions
 * accept instances of their declared backed enum. Persistence uses the
 * backing value. Invalid stored values use the default and report SettingTypeMismatchException.
 * Secret definitions are strings with a null default and no config fallback.
 *
 * A non-secret definition whose value shape changes declares a new
 * {@see withValueVersion()} with an upcaster, so older rows are converted on read
 * without a data migration. {@see inherits()} opts a
 * setting into read inheritance: user in organisation, then organisation, then
 * instance, then the declared default.
 *
 * @api
 *
 * @phpstan-type SettingType 'bool'|'int'|'float'|'string'|'json'|'enum'
 */
final class Definition
{
    private string $group = 'app';

    /** @var list<string> */
    private array $scopeNames;

    private bool $isSecret;

    private mixed $defaultValue = null;

    private int $valueVersion;

    /** @var (Closure(mixed, int): mixed)|null */
    private ?Closure $upcaster = null;

    private bool $shouldInherit;

    /**
     * @param  SettingType  $type
     * @param  class-string<BackedEnum>|null  $enumClass
     */
    private function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly ?string $enumClass = null,
    ) {
        if (! StorageIdentifier::isValid($this->key, StorageIdentifier::MAX_KEY_LENGTH)) {
            throw new InvalidArgumentException('A settings key must fit in the key column.');
        }

        $this->scopeNames = ['instance'];
        $this->isSecret = false;
        $this->valueVersion = 1;
        $this->shouldInherit = false;
    }

    public static function bool(string $key): self
    {
        return new self($key, 'bool');
    }

    public static function int(string $key): self
    {
        return new self($key, 'int');
    }

    public static function float(string $key): self
    {
        return new self($key, 'float');
    }

    public static function string(string $key): self
    {
        return new self($key, 'string');
    }

    /** Declares a PHP list or associative array stored as JSON. */
    public static function json(string $key): self
    {
        return new self($key, 'json');
    }

    /**
     * Declares a setting whose PHP values are cases of the specified enum.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function enum(string $key, string $enum): self
    {
        if (! is_subclass_of($enum, BackedEnum::class)) {
            throw new InvalidArgumentException('A settings enum must be a backed enum.');
        }

        return new self($key, 'enum', $enum);
    }

    public function in(string $group): self
    {
        if (! StorageIdentifier::isValid($group, StorageIdentifier::MAX_GROUP_LENGTH)) {
            throw new InvalidArgumentException('A settings group must fit in the group column.');
        }

        $definition = clone $this;
        $definition->group = $group;

        return $definition;
    }

    public function scopes(string ...$scopes): self
    {
        if ($scopes === []) {
            throw new InvalidArgumentException('A settings definition needs at least one scope.');
        }

        foreach ($scopes as $scope) {
            if (! StorageIdentifier::isValid($scope, StorageIdentifier::MAX_SCOPE_NAME_LENGTH)) {
                throw new InvalidArgumentException('A settings scope name must fit in the scope column.');
            }
        }

        $definition = clone $this;
        $definition->scopeNames = array_values($scopes);

        return $definition;
    }

    /** Marks a string setting as encrypted, with null as its only default. */
    public function secret(): self
    {
        if ($this->type !== 'string' || $this->defaultValue !== null || $this->valueVersion !== 1) {
            throw new InvalidArgumentException('A secret setting must be a string with a null default.');
        }

        $definition = clone $this;
        $definition->isSecret = true;

        return $definition;
    }

    /** Supplies a literal default or a closure evaluated on demand. */
    public function default(#[SensitiveParameter] mixed $value): self
    {
        if ($this->isSecret && $value !== null) {
            throw new InvalidArgumentException('A secret setting only accepts a null default.');
        }

        if (! $value instanceof Closure) {
            $this->validateDefault($value);
        }

        $definition = clone $this;
        $definition->defaultValue = $value;

        return $definition;
    }

    /**
     * @api Returns a new definition whose writes use this version and whose reads upcast older values.
     * The upcaster receives the decoded stored value and its version and returns the current value.
     *
     * @param  Closure(mixed $storedValue, int $storedVersion): mixed  $upcaster
     *
     * @throws InvalidArgumentException for a secret or a version outside 2..32767
     */
    public function withValueVersion(int $version, Closure $upcaster): self
    {
        return $this->version($version, $upcaster);
    }

    /**
     * @internal Declares the current shape version of the value and how to upcast an older one.
     *
     * @param  int  $version  the version new writes store, 2 or more, at most 32767
     * @param  Closure(mixed $storedValue, int $storedVersion): mixed  $upcaster  returns the value in the
     *                                                                            current shape; it receives
     *                                                                            the decoded JSON value
     *
     * @throws InvalidArgumentException for a secret or a version outside 2..32767
     */
    public function version(int $version, Closure $upcaster): self
    {
        if ($this->isSecret || $version < 2 || $version > StorageIdentifier::MAX_VALUE_VERSION) {
            throw new InvalidArgumentException('A settings value version must be 2 to 32767 on a setting that is not secret.');
        }

        $definition = clone $this;
        $definition->valueVersion = $version;
        $definition->upcaster = $upcaster;

        return $definition;
    }

    /**
     * @internal Reads fall back to the enclosing scopes when this scope stores no value: a user in an
     * organisation, then the organisation, then the instance, then the declared default.
     * Only scopes the definition declares take part; edit reads (`forEdit()`)
     * still show the scope's own values.
     */
    public function inherits(): self
    {
        $definition = clone $this;
        $definition->shouldInherit = true;

        return $definition;
    }

    /** @internal Tells the reader whether to consult enclosing scopes. */
    public function shouldInherit(): bool
    {
        return $this->shouldInherit;
    }

    /** @internal Gives the writer the shape version to store with the value. */
    public function valueVersion(): int
    {
        return $this->valueVersion;
    }

    /**
     * @internal Brings a stored value to the current shape.
     *
     * @throws SettingTypeMismatchException when the stored version is newer than the definition or
     *                                      the upcaster throws
     */
    public function upcast(#[SensitiveParameter] mixed $value, int $storedVersion): mixed
    {
        if ($storedVersion > $this->valueVersion || $storedVersion < 1) {
            throw new SettingTypeMismatchException("Stored setting {$this->key} has an unknown value version.");
        }

        if ($storedVersion === $this->valueVersion || $this->upcaster === null) {
            return $value;
        }

        try {
            return ($this->upcaster)($value, $storedVersion);
        } catch (Throwable $exception) {
            // The message or trace of the product's exception can hold the stored value.
            throw new SettingTypeMismatchException("The upcaster of setting {$this->key} failed with ".$exception::class.'.');
        }
    }

    public function group(): string
    {
        return $this->group;
    }

    /** @return list<string> */
    public function scopeNames(): array
    {
        return $this->scopeNames;
    }

    public function isSecret(): bool
    {
        return $this->isSecret;
    }

    /** @internal */
    public function defaultValue(): mixed
    {
        $value = $this->defaultValue;

        if ($value instanceof Closure) {
            $value = $value();
            $this->validateDefault($value);
        }

        return $value;
    }

    /** @internal */
    public function accepts(#[SensitiveParameter] mixed $value): bool
    {
        return match ($this->type) {
            'bool' => is_bool($value),
            'int' => is_int($value),
            'float' => is_float($value) && is_finite($value),
            'string' => is_string($value),
            // JSON numbers outside the finite float range decode as INF, which cannot be written back.
            'json' => is_array($value) && json_encode($value) !== false,
            'enum' => $value instanceof BackedEnum && $value::class === $this->enumClass,
        };
    }

    /** @internal Resolves the backing value used for enum storage. */
    public function fromStoredValue(#[SensitiveParameter] mixed $value): mixed
    {
        $enum = $this->enumClass;

        if ($enum === null || (! is_int($value) && ! is_string($value))) {
            return $value;
        }

        try {
            return $enum::tryFrom($value);
        } catch (TypeError) {
            return null;
        }
    }

    private function validateDefault(#[SensitiveParameter] mixed $value): void
    {
        if ($value !== null && ! $this->accepts($value)) {
            throw new InvalidArgumentException('The settings default does not match the declared type.');
        }
    }
}
