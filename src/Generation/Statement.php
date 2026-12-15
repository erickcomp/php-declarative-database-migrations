<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

/**
 * One line of a generated definition: a chain of method calls on a variable, such as
 * $t->string('email', 190)->unique(). The same chain is rendered as PHP code and applied
 * to definition objects, so that what the generator checks is exactly what it writes.
 *
 * @internal
 */
final readonly class Statement
{
    /**
     * @param list<array{string, array<int|string, mixed>}> $calls method name and arguments; string keys are named arguments
     */
    public function __construct(
        public array $calls,
        public ?string $comment = null,
    ) {
    }

    public function render(string $variable): string
    {
        $code = $variable;

        foreach ($this->calls as [$method, $arguments]) {
            $code .= '->' . $method . '(' . self::arguments($arguments) . ')';
        }

        return $code . ';' . ($this->comment !== null ? ' // ' . $this->comment : '');
    }

    public function apply(object $target): mixed
    {
        $result = $target;

        foreach ($this->calls as [$method, $arguments]) {
            $result = $result->{$method}(...$arguments);
        }

        return $result;
    }

    /** @param array<int|string, mixed> $arguments */
    public static function arguments(array $arguments): string
    {
        $parts = [];

        foreach ($arguments as $name => $value) {
            $parts[] = (is_string($name) ? $name . ': ' : '') . self::value($value);
        }

        return implode(', ', $parts);
    }

    public static function value(mixed $value): string
    {
        return match (true) {
            $value === null  => 'null',
            is_bool($value)  => $value ? 'true' : 'false',
            is_int($value)   => (string) $value,
            is_float($value) => var_export($value, true),
            is_string($value) => "'" . addcslashes($value, "'\\") . "'",
            is_array($value) => array_is_list($value)
                ? '[' . implode(', ', array_map(self::value(...), $value)) . ']'
                : '[' . implode(', ', array_map(
                    static fn (int|string $k, mixed $v): string => self::value($k) . ' => ' . self::value($v),
                    array_keys($value),
                    $value,
                )) . ']',
            default => throw new \InvalidArgumentException(sprintf('Cannot write a %s in a definition file.', get_debug_type($value))),
        };
    }
}
