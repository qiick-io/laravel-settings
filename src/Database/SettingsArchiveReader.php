<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Generator;
use InvalidArgumentException;

/**
 * @internal Splits a settings archive into the raw JSON text of its rows without holding the file in memory.
 *
 * It finds where each value ends and checks the envelope around the rows. A returned row is only
 * balanced text, so the caller must decode it before trusting it.
 */
final class SettingsArchiveReader
{
    // Line coverage never records a constant declaration, so Pest reports mutants of this value as uncovered;
    // the reader tests place every token across a buffer boundary.
    private const int BUFFER_SIZE = 65536; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const string BYTE_ORDER_MARK = "\u{FEFF}";

    private const string WHITESPACE = " \t\n\r";

    // members() starts every pass with an empty buffer, so these first values are never read.
    private string $buffer = ''; // @pest-mutate-ignore: EmptyStringToNotEmpty

    private int $offset = 0; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** @param resource $stream a seekable stream */
    public function __construct(private readonly mixed $stream) {}

    /** Reads the whole envelope, so a broken end of the file is found before any row is used. */
    public function version(): mixed
    {
        $version = null;

        foreach ($this->members() as $name => $json) {
            if ($name === 'version') {
                $version = json_decode($json);
            } elseif ($name !== 'settings' && ! json_validate($json)) {
                throw $this->invalidDocument();
            }
        }

        return $version;
    }

    /** @return Generator<int, string> the JSON text of each row, in file order */
    public function rows(): Generator
    {
        foreach ($this->members() as $name => $json) {
            if ($name === 'settings') {
                yield $json;
            }
        }
    }

    /**
     * Yields each member of the top-level object, and `settings` once per array element.
     *
     * @return Generator<string, string>
     */
    private function members(): Generator
    {
        rewind($this->stream);
        // An empty buffer makes the next read start at the beginning of the file.
        $this->buffer = '';
        $names = [];
        $this->nextCharacter();

        // Editors on Windows often prefix UTF-8 files with a BOM; JSON itself has no BOM.
        if (str_starts_with($this->buffer, self::BYTE_ORDER_MARK)) {
            $this->offset = strlen(self::BYTE_ORDER_MARK);
        }

        $this->expect('{');

        do {
            $name = json_decode($this->value());

            // A repeated member would make the two passes over the file ambiguous.
            if (! is_string($name) || isset($names[$name])) {
                throw $this->invalidDocument();
            }

            // The duplicate check uses isset(), which only sees the key, so any stored value would do.
            $names[$name] = true; // @pest-mutate-ignore: TrueToFalse
            $this->expect(':');

            if ($name === 'settings') {
                foreach ($this->elements() as $element) {
                    yield $name => $element;
                }
            } else {
                yield $name => $this->value();
            }
        } while ($this->hasNext('}'));

        if (! isset($names['settings']) || $this->nextCharacter() !== '') {
            throw $this->invalidDocument();
        }
    }

    /** @return Generator<int, string> */
    private function elements(): Generator
    {
        $this->expect('[');

        if ($this->nextCharacter() === ']') {
            $this->offset++;

            return;
        }

        do {
            yield $this->value();
        } while ($this->hasNext(']'));
    }

    /** Consumes a comma and returns true, or consumes the closing character and returns false. */
    private function hasNext(string $closing): bool
    {
        if ($this->nextCharacter() === ',') {
            $this->offset++;

            return true;
        }

        $this->expect($closing);

        return false;
    }

    /** Returns the text of the next value. Brackets are only counted; decoding the text rejects a wrong pair. */
    private function value(): string
    {
        $character = $this->nextCharacter();

        if ($character !== '"' && $character !== '{' && $character !== '[') {
            return $this->run(" \t\n\r,:]}");
        }

        $json = '';
        $depth = 0;

        do {
            // Whitespace inside a value is part of the stored text, so this does not skip it.
            $character = $this->peek();

            if ($character === '"') {
                $json .= $this->string();

                continue;
            }

            if ($character === '{' || $character === '[') {
                $depth++;
            } elseif ($character === '}' || $character === ']') {
                $depth--;
            }

            $json .= $this->takeCharacter();

            if ($depth > 0) {
                $json .= $this->run('"{}[]', canBeEmpty: true);
            }
        } while ($depth > 0);

        return $json;
    }

    private function string(): string
    {
        $json = $this->takeCharacter();

        while (true) {
            $json .= $this->run('"\\', canBeEmpty: true);

            // An escaped quote or backslash does not end the string.
            if ($this->peek() === '\\') {
                $json .= $this->takeCharacter().$this->takeCharacter();

                continue;
            }

            return $json.$this->takeCharacter();
        }
    }

    /** Takes the characters up to the first of the given ones, across buffer boundaries. */
    private function run(string $until, bool $canBeEmpty = false): string
    {
        $text = '';

        while ($this->peek() !== '') {
            $length = strcspn($this->buffer, $until, $this->offset);

            if ($length === 0) {
                break;
            }

            $text .= substr($this->buffer, $this->offset, $length);
            $this->offset += $length;
        }

        if ($text === '' && ! $canBeEmpty) {
            throw $this->invalidDocument();
        }

        return $text;
    }

    private function takeCharacter(): string
    {
        $character = $this->peek();

        if ($character === '') {
            throw $this->invalidDocument();
        }

        $this->offset++;

        return $character;
    }

    private function expect(string $character): void
    {
        if ($this->nextCharacter() !== $character) {
            throw $this->invalidDocument();
        }

        $this->offset++;
    }

    /** Skips whitespace and returns the next character without consuming it, or '' at the end of the file. */
    private function nextCharacter(): string
    {
        while ($this->peek() !== '') {
            $length = strspn($this->buffer, self::WHITESPACE, $this->offset);

            if ($length === 0) {
                break;
            }

            $this->offset += $length;
        }

        return $this->peek();
    }

    /** Returns the current character, reading more of the file when the buffer is used up. */
    private function peek(): string
    {
        if ($this->offset >= strlen($this->buffer)) {
            $this->buffer = (string) fread($this->stream, self::BUFFER_SIZE);
            $this->offset = 0;
        }

        return $this->buffer[$this->offset] ?? '';
    }

    private function invalidDocument(): InvalidArgumentException
    {
        return new InvalidArgumentException('The settings archive is not valid JSON.');
    }
}
