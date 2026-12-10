<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/** @internal */
final readonly class Settings
{
    /** @param list<Setting> $items */
    public function __construct(public array $items = [])
    {
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== null;
    }

    public function get(string $name): ?Setting
    {
        foreach ($this->items as $item) {
            if ($item->name === $name) {
                return $item;
            }
        }

        return null;
    }

    /** @return list<Setting> */
    public function all(string $name): array
    {
        return array_values(array_filter($this->items, static fn (Setting $s): bool => $s->name === $name));
    }
}
