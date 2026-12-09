<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

final class ForeignKey
{
    public private(set) ?string $referencedTable = null;
    /** @var list<string> */
    public private(set) array $referencedColumns = ['id'];
    public private(set) string $onDelete = 'NO ACTION';
    public private(set) string $onUpdate = 'NO ACTION';

    /** @param non-empty-list<string> $columns */
    public function __construct(
        public readonly array $columns,
        public private(set) ?string $name = null,
    ) {
    }

    /** @param list<string>|string $columns */
    public function references(array|string $columns): self
    {
        $this->referencedColumns = (array) $columns;

        return $this;
    }

    public function on(string $table): self
    {
        $this->referencedTable = $table;

        return $this;
    }

    public function name(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function onDelete(string $action): self
    {
        $this->onDelete = self::normalizeAction($action);

        return $this;
    }

    public function onUpdate(string $action): self
    {
        $this->onUpdate = self::normalizeAction($action);

        return $this;
    }

    public function cascadeOnDelete(): self
    {
        return $this->onDelete('cascade');
    }

    public function nullOnDelete(): self
    {
        return $this->onDelete('set null');
    }

    public function restrictOnDelete(): self
    {
        return $this->onDelete('restrict');
    }

    private static function normalizeAction(string $action): string
    {
        $normalized = strtoupper(trim(preg_replace('/\s+/', ' ', $action) ?? $action));

        if (! in_array($normalized, ['CASCADE', 'SET NULL', 'SET DEFAULT', 'RESTRICT', 'NO ACTION'], true)) {
            throw new DefinitionException(sprintf('Unknown referential action "%s".', $action));
        }

        return $normalized;
    }
}
