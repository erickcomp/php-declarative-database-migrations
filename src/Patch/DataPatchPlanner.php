<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;

/**
 * Turns the data patches that were not applied yet into plan steps, in phase order, with
 * dependencies first and then by id. Each step runs the patch and records it in the data
 * patches table in the same transaction.
 *
 * @internal
 */
final readonly class DataPatchPlanner
{
    public function __construct(private DataPatchTable $table)
    {
    }

    /**
     * @param array<string, DeclaredPatch> $declared
     *
     * @return array{steps: list<Step>, notices: list<string>, problems: list<string>}
     */
    public function plan(array $declared): array
    {
        $applied  = $this->table->applied();
        $notices  = [];
        $problems = [];
        /** @var array<string, DeclaredPatch> $pending */
        $pending = [];

        foreach ($declared as $id => $patch) {
            $done = $applied[$id] ?? null;

            if ($done === null) {
                $pending[$id] = $patch;
            } elseif ($done->hash !== $patch->hash) {
                $notices[] = sprintf(
                    'Data patch %s changed after it was %s on %s; it does not run again. To run a new version, give it a new file name.',
                    $id,
                    $done->how === AppliedPatch::HOW_MARKED ? 'marked as applied' : 'applied',
                    $done->appliedAt->format('Y-m-d H:i:s'),
                );
            }
        }

        foreach ($pending as $id => $patch) {
            $phase = $patch->patch->phase();

            foreach ($patch->patch->dependencies() as $dependency) {
                if (isset($applied[$dependency])) {
                    continue;
                }

                if (! isset($declared[$dependency])) {
                    $problems[] = sprintf('Data patch %s depends on %s, which is neither applied nor declared.', $id, $dependency);
                } elseif ($pending[$dependency]->patch->phase()->planPhase()->value > $phase->planPhase()->value) {
                    $problems[] = sprintf(
                        'Data patch %s (%s) depends on %s, which runs later (%s).',
                        $id,
                        $phase->describe(),
                        $dependency,
                        $pending[$dependency]->patch->phase()->describe(),
                    );
                }
            }
        }

        if ($problems !== []) {
            return ['steps' => [], 'notices' => $notices, 'problems' => $problems];
        }

        $ordered = $this->order($pending, $problems);
        $steps   = [];

        foreach ($ordered as $patch) {
            $after = array_values(array_filter(
                $patch->patch->dependencies(),
                static fn (string $d): bool => isset($pending[$d]),
            ));

            $steps[] = new Step(
                $patch->patch->phase()->planPhase(),
                '',
                'data patch ' . $patch->id . ($after === [] ? '' : ' (after ' . implode(', ', $after) . ')'),
                [sprintf('-- data patch %s, sha256 %s', $patch->id, $patch->hash)],
                action: $this->action($patch),
            );
        }

        return ['steps' => $steps, 'notices' => $notices, 'problems' => $problems];
    }

    /**
     * Phase by phase; inside a phase, a patch comes after its pending dependencies, ties by id.
     *
     * @param array<string, DeclaredPatch> $pending
     * @param list<string>                 $problems
     *
     * @return list<DeclaredPatch>
     */
    private function order(array $pending, array &$problems): array
    {
        $ids = array_keys($pending);
        usort($ids, static fn (string $a, string $b): int => [$pending[$a]->patch->phase()->planPhase()->value, $a]
            <=> [$pending[$b]->patch->phase()->planPhase()->value, $b]);

        $ordered = [];
        /** @var array<string, int> $state 1 visiting, 2 done */
        $state = [];

        $visit = static function (string $id, array $path) use (&$visit, &$ordered, &$state, &$problems, $pending): void {
            if (($state[$id] ?? 0) === 2) {
                return;
            }

            if (($state[$id] ?? 0) === 1) {
                $problems[] = sprintf('Data patches depend on each other in a cycle: %s.', implode(' -> ', [...$path, $id]));

                return;
            }

            $state[$id] = 1;
            $deps       = array_values(array_filter($pending[$id]->patch->dependencies(), static fn (string $d): bool => isset($pending[$d])));
            sort($deps, SORT_STRING);

            foreach ($deps as $dependency) {
                $visit($dependency, [...$path, $id]);
            }

            $state[$id] = 2;
            $ordered[]  = $pending[$id];
        };

        foreach ($ids as $id) {
            $visit($id, []);
        }

        return $ordered;
    }

    private function action(DeclaredPatch $patch): \Closure
    {
        $table = $this->table;

        return static function (Connection $connection, ?int $runId = null) use ($patch, $table): void {
            // Created outside the transaction where DDL commits it (MySQL, MariaDB).
            $table->ensureExists();

            $run = static function () use ($patch, $table, $connection, $runId): void {
                $started = hrtime(true);
                $patch->patch->apply($connection);
                $table->record($patch->id, $patch->hash, AppliedPatch::HOW_APPLIED, $runId, (int) round((hrtime(true) - $started) / 1e6));
            };

            if ($connection->isTransactionActive()) {
                $run();
            } else {
                $connection->transactional($run);
            }
        };
    }
}
