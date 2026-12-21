<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use InvalidArgumentException;

/**
 * @internal Copies JSON values as stored text so a backup never rewrites a number
 * PHP cannot hold. `json_decode()` rounds integers beyond `PHP_INT_MAX`, and
 * `JSON_BIGINT_AS_STRING` would re-encode those numbers as JSON strings.
 */
final class JsonText
{
    // Line coverage never records a constant declaration, so Pest reports mutants of this value as uncovered;
    // the parser tests pin the accepted nest of 512 and the rejection at 513.
    private const int MAX_DEPTH = 512; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private int $offset;

    private function __construct(private readonly string $json)
    {
        $this->offset = 0;
    }

    /**
     * Returns the raw JSON of each element of a JSON array.
     *
     * @return list<string>
     */
    public static function arrayElements(string $json): array
    {
        $parser = new self($json);
        $parser->skipWhitespace();
        $parser->expect('[');
        $parser->skipWhitespace();
        $elements = [];

        if ($parser->peek() === ']') {
            $parser->offset++;
            $parser->expectEnd();

            return $elements;
        }

        while (true) {
            $elements[] = $parser->rawValue(1);
            $parser->skipWhitespace();
            $next = $parser->peek();

            if ($next === ',') {
                $parser->offset++;

                continue;
            }

            if ($next === ']') {
                $parser->offset++;
                $parser->expectEnd();

                return $elements;
            }

            throw new InvalidArgumentException('The JSON array is invalid.');
        }
    }

    /**
     * Returns the raw JSON of an object member, or null when the member is absent.
     */
    public static function objectMember(string $json, string $name): ?string
    {
        $parser = new self($json);
        $parser->skipWhitespace();
        $parser->expect('{');
        $parser->skipWhitespace();
        $found = null;

        if ($parser->peek() === '}') {
            $parser->offset++;
            $parser->expectEnd();

            return null;
        }

        while (true) {
            $parser->skipWhitespace();
            $key = $parser->decodedString();
            $parser->skipWhitespace();
            $parser->expect(':');
            $raw = $parser->rawValue(1);
            $parser->skipWhitespace();

            if ($key === $name) {
                $found = $raw;
            }

            $next = $parser->peek();

            if ($next === ',') {
                $parser->offset++;

                continue;
            }

            if ($next === '}') {
                $parser->offset++;
                $parser->expectEnd();

                return $found;
            }

            throw new InvalidArgumentException('The JSON object is invalid.');
        }
    }

    private function rawValue(int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('The JSON document is nested too deeply.');
        }

        $this->skipWhitespace();
        $start = $this->offset;
        $character = $this->peek();

        if ($character === '"') {
            $this->skipString();
        } elseif ($character === '{') {
            $this->skipObject($depth);
        } elseif ($character === '[') {
            $this->skipArray($depth);
        } elseif ($character === 't') {
            $this->skipLiteral('true');
        } elseif ($character === 'f') {
            $this->skipLiteral('false');
        } elseif ($character === 'n') {
            $this->skipLiteral('null');
        } elseif ($character === '-' || ctype_digit($character)) {
            $this->skipNumber();
        } else {
            throw new InvalidArgumentException('The JSON value is invalid.');
        }

        return substr($this->json, $start, $this->offset - $start);
    }

    private function skipObject(int $depth): void
    {
        $this->expect('{');
        $this->skipWhitespace();

        if ($this->peek() === '}') {
            $this->offset++;

            return;
        }

        while (true) {
            $this->skipWhitespace();
            $this->skipString();
            $this->skipWhitespace();
            $this->expect(':');
            $this->rawValue($depth + 1);
            $this->skipWhitespace();
            $next = $this->peek();

            if ($next === ',') {
                $this->offset++;

                continue;
            }

            if ($next === '}') {
                $this->offset++;

                return;
            }

            throw new InvalidArgumentException('The JSON object is invalid.');
        }
    }

    private function skipArray(int $depth): void
    {
        $this->expect('[');
        $this->skipWhitespace();

        if ($this->peek() === ']') {
            $this->offset++;

            return;
        }

        while (true) {
            $this->rawValue($depth + 1);
            $this->skipWhitespace();
            $next = $this->peek();

            if ($next === ',') {
                $this->offset++;

                continue;
            }

            if ($next === ']') {
                $this->offset++;

                return;
            }

            throw new InvalidArgumentException('The JSON array is invalid.');
        }
    }

    private function skipString(): void
    {
        $this->decodedString();
    }

    private function decodedString(): string
    {
        $this->expect('"');
        $start = $this->offset - 1;

        while ($this->offset < strlen($this->json)) {
            $character = $this->json[$this->offset];
            $this->offset++;

            if ($character === '"') {
                $decoded = json_decode(substr($this->json, $start, $this->offset - $start));

                if (! is_string($decoded)) {
                    throw new InvalidArgumentException('The JSON string is invalid.');
                }

                return $decoded;
            }

            if ($character === '\\') {
                // A trailing backslash leaves offset equal to the length; `>` would skip this check and still
                // throw the same unterminated-string error on the next loop test, so the comparison is equivalent.
                if ($this->offset >= strlen($this->json)) { // @pest-mutate-ignore: GreaterOrEqualToGreater
                    throw new InvalidArgumentException('The JSON string is invalid.');
                }

                $this->offset++;
            }
        }

        throw new InvalidArgumentException('The JSON string is invalid.');
    }

    private function skipNumber(): void
    {
        if ($this->peek() === '-') {
            $this->offset++;
        }

        if (! ctype_digit($this->peek())) {
            throw new InvalidArgumentException('The JSON number is invalid.');
        }

        $this->skipDigits();

        if ($this->peek() === '.') {
            $this->offset++;

            if (! ctype_digit($this->peek())) {
                throw new InvalidArgumentException('The JSON number is invalid.');
            }

            $this->skipDigits();
        }

        $exponent = $this->peek();

        if ($exponent === 'e' || $exponent === 'E') {
            $this->offset++;

            if ($this->peek() === '+' || $this->peek() === '-') {
                $this->offset++;
            }

            if (! ctype_digit($this->peek())) {
                throw new InvalidArgumentException('The JSON number is invalid.');
            }

            $this->skipDigits();
        }
    }

    private function skipDigits(): void
    {
        while (ctype_digit($this->peek())) {
            $this->offset++;
        }
    }

    private function skipLiteral(string $literal): void
    {
        if (substr($this->json, $this->offset, strlen($literal)) !== $literal) {
            throw new InvalidArgumentException('The JSON literal is invalid.');
        }

        $this->offset += strlen($literal);
    }

    private function skipWhitespace(): void
    {
        while ($this->offset < strlen($this->json) && str_contains(" \t\n\r", $this->json[$this->offset])) {
            $this->offset++;
        }
    }

    private function expect(string $character): void
    {
        if ($this->peek() !== $character) {
            throw new InvalidArgumentException('The JSON document is invalid.');
        }

        $this->offset++;
    }

    private function expectEnd(): void
    {
        $this->skipWhitespace();

        if ($this->offset !== strlen($this->json)) {
            throw new InvalidArgumentException('The JSON document is invalid.');
        }
    }

    private function peek(): string
    {
        // Past the end every caller treats a missing character as "not the expected token", so a non-empty
        // fallback is observationally the same as the empty string.
        return $this->json[$this->offset] ?? ''; // @pest-mutate-ignore: EmptyStringToNotEmpty
    }
}
