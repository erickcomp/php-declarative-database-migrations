<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * One line of a life story in an @ddm block: created as, renamed to, type changed from, dropped.
 *
 * @internal
 */
final readonly class Event
{
    public const string CREATED      = 'created';
    public const string RENAMED      = 'renamed';
    public const string TYPE_CHANGED = 'type changed';
    public const string DROPPED      = 'dropped';

    public function __construct(
        public string $kind,
        public ?string $name,
        public ?string $type,
        public Settings $settings,
        public int $line,
        public int $column,
    ) {
    }
}
