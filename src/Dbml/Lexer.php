<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml;

/**
 * Splits DBML into tokens. Comments are skipped, except block comments that start with
 * "@ddm", which become one {@see Token::DDM} token holding the text after the marker.
 *
 * @internal
 */
final class Lexer
{
    private int $offset = 0;
    private int $line;
    private int $column;
    private readonly int $length;

    public function __construct(
        private readonly string $source,
        private readonly string $file,
        int $line = 1,
        int $column = 1,
    ) {
        $this->length = strlen($source);
        $this->line   = $line;
        $this->column = $column;
    }

    /** @return list<Token> */
    public function tokenize(): array
    {
        $tokens = [];

        while (true) {
            $this->skipWhitespaceAndComments($tokens);

            if ($this->offset >= $this->length) {
                $tokens[] = new Token(Token::EOF, '', $this->line, $this->column);

                return $tokens;
            }

            $tokens[] = $this->next();
        }
    }

    /** @param list<Token> $tokens */
    private function skipWhitespaceAndComments(array &$tokens): void
    {
        while ($this->offset < $this->length) {
            $char = $this->source[$this->offset];

            if ($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") {
                $this->advance(1);

                continue;
            }

            if (substr($this->source, $this->offset, 2) === '//') {
                $end = strpos($this->source, "\n", $this->offset);
                $this->advance(($end === false ? $this->length : $end) - $this->offset);

                continue;
            }

            if (substr($this->source, $this->offset, 2) === '/*') {
                $line   = $this->line;
                $column = $this->column;
                $end    = strpos($this->source, '*/', $this->offset + 2);

                if ($end === false) {
                    throw DbmlException::at($this->file, $line, $column, 'Unterminated block comment.');
                }

                $body = substr($this->source, $this->offset + 2, $end - $this->offset - 2);

                if (preg_match('/^\s*@ddm\b/', $body, $match) === 1) {
                    // Position of the text right after "@ddm", so that errors inside point to the file.
                    $this->advance(2 + strlen($match[0]));
                    $tokens[] = new Token(Token::DDM, substr($body, strlen($match[0])), $this->line, $this->column);
                    $this->advance($end + 2 - $this->offset);

                    continue;
                }

                $this->advance($end + 2 - $this->offset);

                continue;
            }

            return;
        }
    }

    private function next(): Token
    {
        $line   = $this->line;
        $column = $this->column;
        $char   = $this->source[$this->offset];
        $rest   = substr($this->source, $this->offset);

        if (str_starts_with($rest, "'''")) {
            $end = strpos($this->source, "'''", $this->offset + 3);

            if ($end === false) {
                throw DbmlException::at($this->file, $line, $column, 'Unterminated multi-line string.');
            }

            $value = substr($this->source, $this->offset + 3, $end - $this->offset - 3);
            $this->advance($end + 3 - $this->offset);

            return new Token(Token::STRING, self::dedent(str_replace("\\'", "'", $value)), $line, $column);
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            return new Token(
                match ($char) {
                    "'"     => Token::STRING,
                    '"'     => Token::QUOTED,
                    default => Token::EXPR,
                },
                $this->quoted($char, $line, $column),
                $line,
                $column,
            );
        }

        if (preg_match('/^[\p{L}_][\p{L}\p{N}_$]*/u', $rest, $match) === 1) {
            $this->advance(strlen($match[0]));

            return new Token(Token::IDENT, $match[0], $line, $column);
        }

        if (preg_match('/^-?\d+(\.\d+)?(?![\p{L}_])/u', $rest, $match) === 1) {
            $this->advance(strlen($match[0]));

            return new Token(Token::NUMBER, $match[0], $line, $column);
        }

        if (preg_match('/^#[0-9A-Fa-f]{3,8}\b/', $rest, $match) === 1) {
            $this->advance(strlen($match[0]));

            return new Token(Token::COLOR, $match[0], $line, $column);
        }

        if (str_starts_with($rest, '<>')) {
            $this->advance(2);

            return new Token(Token::SYMBOL, '<>', $line, $column);
        }

        if (str_contains('{}[]():,.<>-~?*', $char)) {
            $this->advance(1);

            return new Token(Token::SYMBOL, $char, $line, $column);
        }

        throw DbmlException::at($this->file, $line, $column, sprintf('Unexpected character "%s".', $char));
    }

    private function quoted(string $quote, int $line, int $column): string
    {
        $value = '';
        $i     = $this->offset + 1;

        while ($i < $this->length) {
            $char = $this->source[$i];

            // Only the quote and the backslash itself are escaped, so that class names
            // (App\Schema\Backfills) need no doubling.
            if ($char === '\\' && $i + 1 < $this->length && ($this->source[$i + 1] === $quote || $this->source[$i + 1] === '\\')) {
                $value .= $this->source[$i + 1];
                $i += 2;

                continue;
            }

            if ($char === $quote) {
                $this->advance($i + 1 - $this->offset);

                return $value;
            }

            if ($char === "\n" && $quote !== '`') {
                break;
            }

            $value .= $char;
            $i++;
        }

        throw DbmlException::at($this->file, $line, $column, 'Unterminated string.');
    }

    private function advance(int $bytes): void
    {
        $chunk = substr($this->source, $this->offset, $bytes);
        $lines = substr_count($chunk, "\n");

        if ($lines > 0) {
            $this->line  += $lines;
            $this->column = mb_strlen(substr($chunk, (int) strrpos($chunk, "\n") + 1)) + 1;
        } else {
            $this->column += mb_strlen($chunk);
        }

        $this->offset += $bytes;
    }

    /** Multi-line strings lose the indentation their lines share, and the first and last empty lines. */
    private static function dedent(string $text): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));

        if ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }

        if ($lines !== [] && trim($lines[array_key_last($lines)]) === '') {
            array_pop($lines);
        }

        $indent = null;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $width  = strlen($line) - strlen(ltrim($line, " \t"));
            $indent = $indent === null ? $width : min($indent, $width);
        }

        return implode("\n", array_map(static fn (string $l): string => substr($l, $indent ?? 0), $lines));
    }
}
