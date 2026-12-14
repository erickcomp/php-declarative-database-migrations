<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

/**
 * Reads the arguments of dropTable() and dropColumn(): names, then the optional named
 * argument requireEmpty (PHP collects it into the variadic list under its name).
 *
 * @internal
 */
final class DropArguments
{
    /**
     * @param array<int|string, string|bool> $arguments
     *
     * @return array{list<string>, bool} the names, and whether the object must be empty
     */
    public static function read(array $arguments, string $method): array
    {
        $requireEmpty = false;
        $names        = [];

        foreach ($arguments as $key => $value) {
            if ($key === 'requireEmpty') {
                if (! is_bool($value)) {
                    throw new DefinitionException(sprintf('%s(): requireEmpty must be true or false.', $method));
                }

                $requireEmpty = $value;

                continue;
            }

            if (is_string($key)) {
                throw new DefinitionException(sprintf('%s(): unknown named argument "%s"; the only one is requireEmpty.', $method, $key));
            }

            if (! is_string($value) || $value === '') {
                throw new DefinitionException(sprintf('%s() takes names; pass requireEmpty as a named argument (requireEmpty: true).', $method));
            }

            $names[] = $value;
        }

        if ($names === []) {
            throw new DefinitionException(sprintf('%s() needs at least one name.', $method));
        }

        return [$names, $requireEmpty];
    }
}
