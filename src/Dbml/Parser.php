<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml;

use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\ColumnLife;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\ColumnNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\DdmTable;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Document;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Endpoint;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\EnumNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Event;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\IndexColumn;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\IndexNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Ref;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Setting;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Settings;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\TableNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\TypeRef;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Value;

/**
 * Reads a DBML file, including the @ddm blocks in its comments.
 *
 * Supported: Table (schema, alias, settings, columns, indexes, Note, ~partials), TablePartial,
 * Ref (short, long, inline, composite), Enum. Project, TableGroup and sticky notes are skipped.
 * records blocks are kept only as a flag, so that the mapper can refuse data.
 *
 * @internal
 */
final class Parser
{
    /** @var list<Token> */
    private array $tokens = [];
    private int $pos = 0;
    private Document $document;

    public function __construct(private readonly string $file)
    {
    }

    public function parse(string $source): Document
    {
        $this->document = new Document();
        $this->tokens   = (new Lexer($source, $this->file))->tokenize();
        $this->pos      = 0;

        while (! $this->peek()->is(Token::EOF)) {
            $token = $this->peek();

            match (true) {
                $token->is(Token::DDM)          => $this->ddmBlock($this->take()),
                $token->isWord('Table')         => $this->document->tables[] = $this->table(),
                $token->isWord('TablePartial')  => $this->partial(),
                $token->isWord('Ref')           => $this->refs(),
                $token->isWord('Enum')          => $this->document->enums[] = $this->enum(),
                $token->isWord('records')       => $this->records(),
                $token->isWord('Project'), $token->isWord('TableGroup'), $token->isWord('Note') => $this->skipNamedBlock(),
                default => throw $this->error($token, sprintf('Unexpected %s; expected Table, Ref, Enum, TablePartial, Project, TableGroup or Note.', $token->describe())),
            };
        }

        return $this->document;
    }

    // ------------------------------------------------------------------ diagram

    private function table(): TableNode
    {
        $this->take(); // Table
        $start = $this->peek();
        [$schema, $name] = $this->qualifiedName();
        $alias = null;

        if ($this->peek()->isWord('as')) {
            $this->take();
            $alias = $this->name();
        }

        $table = new TableNode($schema, $name, $alias, $this->optionalSettings(), $start->line, $start->column);
        $this->tableBody($table, false);

        return $table;
    }

    private function partial(): void
    {
        $this->take(); // TablePartial
        $start = $this->peek();
        $name  = $this->name();
        $table = new TableNode(null, $name, null, $this->optionalSettings(), $start->line, $start->column);
        $this->tableBody($table, false);

        $this->document->partials[strtolower($name)] = $table;
    }

    /** @param bool $history accept the "history" and "column x { }" sections of an @ddm dropped table */
    private function tableBody(TableNode $table, bool $history): void
    {
        $this->expect('{');

        while (! $this->peek()->isSymbol('}')) {
            $token = $this->peek();

            if ($token->is(Token::EOF)) {
                throw $this->error($token, sprintf('Table %s is not closed.', $table->name));
            }

            if ($token->is(Token::DDM)) {
                throw $this->error($token, '@ddm blocks go outside tables, at the top level of the file.');
            }

            if ($token->isWord('indexes') && $this->peek(1)->isSymbol('{')) {
                $this->take();
                array_push($table->indexes, ...$this->indexes());

                continue;
            }

            if ($token->isWord('Note') && ($this->peek(1)->isSymbol(':') || $this->peek(1)->isSymbol('{'))) {
                $this->take();
                $table->note = $this->note();

                continue;
            }

            if ($token->isSymbol('~')) {
                $this->take();
                $table->partials[] = [$this->name(), count($table->columns)];

                continue;
            }

            if ($token->isWord('checks') && $this->peek(1)->isSymbol('{')) {
                throw $this->error($token, 'checks blocks are not supported yet (they come with check constraints).');
            }

            if ($token->isWord('records')) {
                $this->records();

                continue;
            }

            if ($history && $token->isWord('history') && $this->peek(1)->isSymbol('{')) {
                $this->take();
                array_push($table->history, ...$this->events());

                continue;
            }

            if ($history && $token->isWord('column') && $this->peek(1)->isName() && $this->peek(2)->isSymbol('{')) {
                $table->lives[] = $this->columnLife();

                continue;
            }

            $table->columns[] = $this->columnDefinition();
        }

        $this->take(); // }
    }

    private function columnDefinition(): ColumnNode
    {
        $start = $this->peek();
        $name  = $this->name();

        if ($this->peek()->line !== $start->line || ! $this->peek()->isName()) {
            throw $this->error($this->peek(), sprintf('Column %s needs a type on the same line.', $name));
        }

        $type     = $this->type();
        $settings = $this->peek()->isSymbol('[') && $this->peek()->line === $start->line ? $this->settings() : new Settings();

        return new ColumnNode($name, $type, $settings, $start->line, $start->column);
    }

    private function type(): TypeRef
    {
        $first = $this->peek();

        if ($first->is(Token::STRING)) {
            // Only in @ddm history lines: type changed from 'varchar(100)'.
            $this->take();

            return self::typeFromText($first->value);
        }

        $name = $this->name();

        while ($this->peek()->isSymbol('.') && $this->peek(1)->isName() && $this->peek()->line === $first->line) {
            $this->take();
            $name .= '.' . $this->name();
        }

        $args = [];

        if ($this->peek()->isSymbol('(') && $this->peek()->line === $first->line) {
            $this->take();
            $current = '';

            while (! $this->peek()->isSymbol(')')) {
                $token = $this->take();

                if ($token->is(Token::EOF)) {
                    throw $this->error($token, 'Unclosed type arguments.');
                }

                if ($token->isSymbol(',')) {
                    $args[]  = trim($current);
                    $current = '';

                    continue;
                }

                $current .= ($current === '' ? '' : ' ') . $token->value;
            }

            $this->take();

            if (trim($current) !== '') {
                $args[] = trim($current);
            }
        }

        $array = false;

        if ($this->peek()->isSymbol('[') && $this->peek(1)->isSymbol(']')) {
            $this->take();
            $this->take();
            $array = true;
        }

        return new TypeRef($name, $args, $array);
    }

    private static function typeFromText(string $text): TypeRef
    {
        if (preg_match('/^\s*([^()]+?)\s*(?:\((.*)\))?\s*$/', $text, $match) !== 1) {
            return new TypeRef(trim($text));
        }

        $args = isset($match[2]) && trim($match[2]) !== '' ? array_map(trim(...), explode(',', $match[2])) : [];

        return new TypeRef($match[1], $args);
    }

    /** @return list<IndexNode> */
    private function indexes(): array
    {
        $this->expect('{');
        $indexes = [];

        while (! $this->peek()->isSymbol('}')) {
            $start = $this->peek();

            if ($start->is(Token::EOF)) {
                throw $this->error($start, 'Unclosed indexes block.');
            }

            $columns = [];

            if ($start->isSymbol('(')) {
                $this->take();

                while (true) {
                    $columns[] = $this->indexColumn();

                    if ($this->peek()->isSymbol(',')) {
                        $this->take();

                        continue;
                    }

                    $this->expect(')');

                    break;
                }
            } else {
                $columns[] = $this->indexColumn();
            }

            $settings  = $this->peek()->isSymbol('[') && $this->peek()->line === $start->line ? $this->settings() : new Settings();
            $indexes[] = new IndexNode($columns, $settings, $start->line, $start->column);
        }

        $this->take();

        return $indexes;
    }

    private function indexColumn(): IndexColumn
    {
        $token = $this->peek();

        if ($token->is(Token::EXPR)) {
            $this->take();
            $sorted = $this->peek()->isSymbol('[') ? $this->settings()->items !== [] : false;

            return new IndexColumn($token->value, true, $sorted);
        }

        $name   = $this->name();
        $sorted = false;

        if ($this->peek()->isSymbol('[') && $this->peek()->line === $token->line && ($this->peek(1)->isWord('asc') || $this->peek(1)->isWord('desc'))) {
            $this->settings();
            $sorted = true;
        }

        return new IndexColumn($name, false, $sorted);
    }

    private function note(): string
    {
        if ($this->peek()->isSymbol(':')) {
            $this->take();

            return $this->string();
        }

        $this->expect('{');
        $text = $this->string();
        $this->expect('}');

        return $text;
    }

    private function refs(): void
    {
        $start = $this->take(); // Ref
        $name  = null;

        if (! $this->peek()->isSymbol(':') && ! $this->peek()->isSymbol('{')) {
            $name = $this->name();
        }

        if ($this->peek()->isSymbol(':')) {
            $this->take();
            $this->document->refs[] = $this->relationship($name, $start);

            return;
        }

        $this->expect('{');

        while (! $this->peek()->isSymbol('}')) {
            if ($this->peek()->is(Token::EOF)) {
                throw $this->error($this->peek(), 'Unclosed Ref block.');
            }

            $this->document->refs[] = $this->relationship($name, $this->peek());
        }

        $this->take();
    }

    private function relationship(?string $name, Token $start): Ref
    {
        $left     = $this->endpoint();
        $operator = $this->operator();
        $right    = $this->endpoint();
        $settings = $this->optionalSettings();

        return new Ref($name, $left, $operator, $right, $settings, $start->line, $start->column);
    }

    private function operator(): string
    {
        while ($this->peek()->isSymbol('?')) {
            $this->take();
        }

        $token = $this->take();

        if (! in_array($token->value, ['<', '>', '-', '<>'], true) || ! $token->is(Token::SYMBOL)) {
            throw $this->error($token, sprintf('Expected a relationship (<, >, - or <>), found %s.', $token->describe()));
        }

        while ($this->peek()->isSymbol('?')) {
            $this->take();
        }

        return $token->value;
    }

    private function endpoint(): Endpoint
    {
        $parts = [$this->name()];

        while ($this->peek()->isSymbol('.')) {
            $this->take();

            if ($this->peek()->isSymbol('(')) {
                $this->take();
                $columns = [];

                while (true) {
                    $columns[] = $this->name();

                    if ($this->peek()->isSymbol(',')) {
                        $this->take();

                        continue;
                    }

                    $this->expect(')');

                    break;
                }

                return self::toEndpoint($parts, $columns, $this->peek());
            }

            $parts[] = $this->name();
        }

        $column = array_pop($parts);

        return self::toEndpoint($parts, [$column], $this->peek());
    }

    /**
     * @param list<string>           $parts   schema and table
     * @param non-empty-list<string> $columns
     */
    private function toEndpoint(array $parts, array $columns, Token $at): Endpoint
    {
        return match (count($parts)) {
            1       => new Endpoint(null, $parts[0], $columns),
            2       => new Endpoint($parts[0], $parts[1], $columns),
            default => throw $this->error($at, 'A relationship side is written table.column or schema.table.column.'),
        };
    }

    private function enum(): EnumNode
    {
        $this->take(); // Enum
        $start = $this->peek();
        [$schema, $name] = $this->qualifiedName();
        $alias = null;

        if ($this->peek()->isWord('as')) {
            $this->take();
            $alias = $this->name();
        }

        $this->expect('{');
        $values = [];

        while (! $this->peek()->isSymbol('}')) {
            $token = $this->peek();

            if ($token->is(Token::EOF)) {
                throw $this->error($token, sprintf('Enum %s is not closed.', $name));
            }

            $values[] = $this->name();

            if ($this->peek()->isSymbol('[') && $this->peek()->line === $token->line) {
                $this->settings();
            }
        }

        $this->take();

        return new EnumNode($schema, $name, $alias, $values, $start->line, $start->column);
    }

    /** records blocks hold data: allowed only as examples ([example]), which are skipped. */
    private function records(): void
    {
        $start = $this->take(); // records

        while (! $this->peek()->isSymbol('{') && ! $this->peek()->isSymbol('[')) {
            if ($this->peek()->is(Token::EOF)) {
                throw $this->error($start, 'Unclosed records block.');
            }

            $this->take();
        }

        $example = $this->peek()->isSymbol('[') && $this->settings()->has('example');

        if (! $example) {
            throw $this->error($start, 'records blocks are not supported (data comes with data patches); mark sample data with [example].');
        }

        $this->skipBalanced();
    }

    private function skipNamedBlock(): void
    {
        $this->take();

        while (! $this->peek()->isSymbol('{')) {
            if ($this->peek()->is(Token::EOF)) {
                throw $this->error($this->peek(), 'Expected a block.');
            }

            $this->take();
        }

        $this->skipBalanced();
    }

    private function skipBalanced(): void
    {
        $this->expect('{');
        $depth = 1;

        while ($depth > 0) {
            $token = $this->take();

            if ($token->is(Token::EOF)) {
                throw $this->error($token, 'Unclosed block.');
            }

            if ($token->isSymbol('{')) {
                $depth++;
            } elseif ($token->isSymbol('}')) {
                $depth--;
            }
        }
    }

    // --------------------------------------------------------------------- @ddm

    private function ddmBlock(Token $block): void
    {
        $outerTokens = $this->tokens;
        $outerPos    = $this->pos;

        $this->tokens = (new Lexer($block->value, $this->file, $block->line, $block->column))->tokenize();
        $this->pos    = 0;

        try {
            while (! $this->peek()->is(Token::EOF)) {
                $token = $this->peek();

                if ($token->isWord('Table')) {
                    $this->document->ddmTables[] = $this->ddmTable();
                } elseif ($token->isWord('SplitTable')) {
                    $this->take();
                    $name = $this->name();
                    $this->document->splitTables[] = [$name, $this->optionalSettings(), $token->line, $token->column];
                } elseif ($token->isWord('dropped') && $this->peek(1)->isWord('Table')) {
                    $this->take();
                    $this->take();
                    $start = $this->peek();
                    [$schema, $name] = $this->qualifiedName();
                    $table = new TableNode($schema, $name, null, $this->optionalSettings(), $start->line, $start->column);

                    if ($this->peek()->isSymbol('{')) {
                        $this->tableBody($table, true);
                    }

                    $this->document->droppedTables[] = $table;
                } else {
                    throw $this->error($token, sprintf('Unexpected %s in @ddm block; expected Table, SplitTable or dropped Table.', $token->describe()));
                }
            }
        } finally {
            $this->tokens = $outerTokens;
            $this->pos    = $outerPos;
        }
    }

    private function ddmTable(): DdmTable
    {
        $this->take(); // Table
        $start = $this->peek();
        [, $name] = $this->qualifiedName();
        $table = new DdmTable($name, $this->optionalSettings(), $start->line, $start->column);
        $this->expect('{');

        while (! $this->peek()->isSymbol('}')) {
            $token = $this->peek();

            if ($token->isWord('history') && $this->peek(1)->isSymbol('{')) {
                $this->take();
                array_push($table->history, ...$this->events());
            } elseif ($token->isWord('column')) {
                $table->lives[] = $this->columnLife();
            } elseif ($token->isWord('options') && $this->peek(1)->isSymbol('{')) {
                $this->take();
                $this->expect('{');

                while (! $this->peek()->isSymbol('}')) {
                    $line = $this->peek();

                    if ($line->is(Token::EOF)) {
                        throw $this->error($line, 'Unclosed options block.');
                    }

                    $table->options[] = [$this->name(), $this->settings(), $line->line, $line->column];
                }

                $this->take();
            } elseif ($token->isWord('indexes') && $this->peek(1)->isSymbol('{')) {
                $this->take();
                array_push($table->indexes, ...$this->indexes());
            } elseif ($token->isWord('platform')) {
                $this->take();
                $table->platforms[] = [$this->name(), $this->optionalSettings(), $token->line, $token->column];
            } elseif ($token->isWord('dropped') && $this->peek(1)->isSymbol('{')) {
                $this->take();
                $this->expect('{');

                while (! $this->peek()->isSymbol('}')) {
                    $line = $this->peek();

                    if (! $line->isWord('column')) {
                        throw $this->error($line, sprintf('Expected "column" in a dropped block, found %s.', $line->describe()));
                    }

                    $this->take();
                    $name = $this->name();
                    $type = $this->peek()->isName() && $this->peek()->line === $line->line ? $this->type() : null;
                    $settings = $this->peek()->isSymbol('[') ? $this->settings() : new Settings();
                    $events = $this->peek()->isSymbol('{') ? $this->events() : [];

                    $table->droppedColumns[] = [$name, $type, $settings, $events, $line->line, $line->column];
                }

                $this->take();
            } else {
                throw $this->error($token, sprintf(
                    'Unexpected %s in @ddm Table %s; expected history, column, options, indexes, platform or dropped.',
                    $token->describe(),
                    $name,
                ));
            }
        }

        $this->take();

        return $table;
    }

    private function columnLife(): ColumnLife
    {
        $start = $this->take(); // column
        $name  = $this->name();

        return new ColumnLife($name, $this->events(), $start->line, $start->column);
    }

    /** @return list<Event> */
    private function events(): array
    {
        $this->expect('{');
        $events = [];

        while (! $this->peek()->isSymbol('}')) {
            $start = $this->peek();

            if ($start->isWord('created') && $this->peek(1)->isWord('as')) {
                $this->take();
                $this->take();
                $name = $this->name();
                $type = $this->peek()->isName() || $this->peek()->is(Token::STRING) ? ($this->peek()->line === $start->line ? $this->type()->text() : null) : null;
                $events[] = new Event(Event::CREATED, $name, $type, $this->optionalSettings(), $start->line, $start->column);
            } elseif ($start->isWord('renamed') && $this->peek(1)->isWord('to')) {
                $this->take();
                $this->take();
                $events[] = new Event(Event::RENAMED, $this->name(), null, $this->optionalSettings(), $start->line, $start->column);
            } elseif ($start->isWord('type') && $this->peek(1)->isWord('changed') && $this->peek(2)->isWord('from')) {
                $this->take();
                $this->take();
                $this->take();
                $events[] = new Event(Event::TYPE_CHANGED, null, $this->type()->text(), $this->optionalSettings(), $start->line, $start->column);
            } elseif ($start->isWord('dropped')) {
                $this->take();
                $events[] = new Event(Event::DROPPED, null, null, $this->optionalSettings(), $start->line, $start->column);
            } else {
                throw $this->error($start, sprintf(
                    'Unexpected %s; expected "created as", "renamed to", "type changed from" or "dropped".',
                    $start->describe(),
                ));
            }
        }

        $this->take();

        return $events;
    }

    // ------------------------------------------------------------------ helpers

    private function optionalSettings(): Settings
    {
        return $this->peek()->isSymbol('[') ? $this->settings() : new Settings();
    }

    private function settings(): Settings
    {
        $this->expect('[');
        $items = [];

        if ($this->peek()->isSymbol(']')) {
            $this->take();

            return new Settings();
        }

        while (true) {
            $start = $this->peek();
            $words = [];

            while ($this->peek()->is(Token::IDENT)) {
                $words[] = strtolower($this->take()->value);
            }

            if ($words === []) {
                throw $this->error($start, sprintf('Expected a setting, found %s.', $start->describe()));
            }

            $name  = implode(' ', $words);
            $value = null;
            $ref   = null;

            if ($this->peek()->isSymbol(':')) {
                $this->take();

                if ($name === 'ref') {
                    $operator = $this->operator();
                    $ref      = new Ref(null, null, $operator, $this->endpoint(), new Settings(), $start->line, $start->column);
                } else {
                    $value = $this->value();
                }
            }

            $items[] = new Setting($name, $value, $start->line, $start->column, $ref);

            if ($this->peek()->isSymbol(',')) {
                $this->take();

                continue;
            }

            $this->expect(']');

            return new Settings($items);
        }
    }

    private function value(): Value
    {
        $token = $this->peek();

        if (in_array($token->type, [Token::STRING, Token::QUOTED, Token::NUMBER, Token::EXPR, Token::COLOR], true)) {
            $this->take();

            return new Value($token->type, $token->value);
        }

        $words = [];

        while ($this->peek()->is(Token::IDENT)) {
            $words[] = $this->take()->value;
        }

        if ($words === []) {
            throw $this->error($token, sprintf('Expected a value, found %s.', $token->describe()));
        }

        return new Value(Value::WORDS, implode(' ', $words));
    }

    /** @return array{?string, string} schema (null when absent) and name */
    private function qualifiedName(): array
    {
        $first = $this->name();

        if ($this->peek()->isSymbol('.')) {
            $this->take();

            return [$first, $this->name()];
        }

        return [null, $first];
    }

    private function name(): string
    {
        $token = $this->take();

        if (! $token->isName()) {
            throw $this->error($token, sprintf('Expected a name, found %s.', $token->describe()));
        }

        return $token->value;
    }

    private function string(): string
    {
        $token = $this->take();

        if (! $token->is(Token::STRING) && ! $token->is(Token::QUOTED)) {
            throw $this->error($token, sprintf('Expected a string, found %s.', $token->describe()));
        }

        return $token->value;
    }

    private function expect(string $symbol): Token
    {
        $token = $this->take();

        if (! $token->isSymbol($symbol)) {
            throw $this->error($token, sprintf('Expected "%s", found %s.', $symbol, $token->describe()));
        }

        return $token;
    }

    private function peek(int $ahead = 0): Token
    {
        return $this->tokens[min($this->pos + $ahead, count($this->tokens) - 1)];
    }

    private function take(): Token
    {
        $token = $this->peek();

        if ($this->pos < count($this->tokens) - 1) {
            $this->pos++;
        }

        return $token;
    }

    private function error(Token $at, string $message): DbmlException
    {
        return DbmlException::at($this->file, $at->line, $at->column, $message);
    }
}
