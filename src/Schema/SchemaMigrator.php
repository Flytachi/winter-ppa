<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Schema;

use Flytachi\Winter\Cdo\Connection\CDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Brings one database to the last version of its history (`ppa/<Config>/`).
 *
 * - **A fresh database** — none of the history's tables, no history — is created from the
 *   last version's model at once; every version is recorded `created`, no version code runs
 *   (there are no rows to change).
 * - **A database made before there was a history** — its tables, no history: the latest
 *   version it matches is recorded `baseline`, with the ones before it; the rest are applied.
 *   The tables prove the schema, not what version code did to the rows: a version of code
 *   only at the end of the match (it changes no table, so the tables match it as well as the
 *   one before it) is applied, its code run; a version with code inside the baseline is
 *   recorded without running it, and said ({@see baselineMatch()} `warnings`).
 * - **Otherwise** the versions it does not have are applied in order, each in a transaction
 *   of its own: before() → the steps → after() → the database checked against the version's
 *   model → its row in the history. A step already in the database is not run again.
 *
 * On MySQL and MariaDB a schema change commits at once: a version that fails is recorded
 * `failed` and runs again from its start the next time, its done steps skipped.
 *
 * - **A reinit** (`call db snapshot reinit`: the versions before it gone, listed in it with their
 *   checksums) on a database with a history: taken as a `checkpoint` when the database applied
 *   every version it lists, from its own first one to the last, with those files — and has the
 *   schema of its model; nothing runs. A database behind it (a version it lists not applied
 *   here) is refused: the versions it lacks are gone — it is brought to the last one with a
 *   release before the reinit first. A fresh database is created from it, one without a
 *   history matched against it, as from any version.
 *
 * Refused before anything runs: a version applied here whose files changed since, a version
 * applied here whose files are gone (but those a reinit lists), a version older than the last
 * applied one that was never applied (it arrived late — give it a newer version), a reinit the
 * database cannot take; on MySQL, a version with an index the server would refuse midway
 * ({@see SchemaCheck::mysqlKey()}) — MariaDB builds it.
 *
 * The whole run holds the schema lock ({@see SchemaHistory::lock()}).
 */
final class SchemaMigrator
{
    private readonly SchemaHistory $history;
    private readonly SchemaInspector $inspector;

    /** The connection's database, on MySQL / MariaDB: asked once, when needed. */
    private ?string $database = null;

    /** Whether the `mysql` driver's server is MariaDB: asked once, when needed. */
    private ?bool $mariaDb = null;

    public function __construct(
        private readonly CDO $db,
        private readonly string $driver,
        private readonly SchemaDirectory $directory,
        string $owner,
        ?string $schema = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly string $label = 'database',
    ) {
        $this->history = new SchemaHistory($db, $driver, $owner, $schema);
        $this->inspector = new SchemaInspector($db, $driver);
    }

    public function history(): SchemaHistory
    {
        return $this->history;
    }

    /**
     * What a run would do, without doing it or taking the lock.
     *
     * @return array{state: string, versions: list<SchemaVersionFile>, rows: array, pending: list<SchemaVersionFile>,
     *     problems: list<string>, checkpoint: ?string} `state`: `fresh` (nothing there), `unversioned` (tables,
     *     no history), `behind` (versions pending), `current`, `empty` (no versions). `checkpoint`: the
     *     reinit a run takes as one — not applied, nothing of it runs.
     */
    public function status(): array
    {
        $versions = $this->directory->versions($this->driver);
        $rows = $this->history->rows();
        $problems = $this->problems($versions, $rows) ?: $this->refusedKeys($versions, $rows);
        if ($versions === []) {
            $state = 'empty';
        } elseif ($rows === []) {
            $state = $this->anyTable($versions) ? 'unversioned' : 'fresh';
        } else {
            $state = $this->pending($versions, $rows) === [] ? 'current' : 'behind';
        }
        $reinit = $versions[0] ?? null;
        return [
            'state' => $state,
            'versions' => $versions,
            'rows' => $rows,
            'pending' => $rows === [] ? $versions : $this->pending($versions, $rows),
            'problems' => $problems,
            'checkpoint' => $rows !== [] && $reinit?->isReinit() && !isset($rows[$reinit->version])
                ? $reinit->version
                : null,
        ];
    }

    /**
     * @param int $lockTimeout Seconds to wait for another instance's run, at most; 0: as long
     *     as it runs — the start of an application, which must not fail because another
     *     instance migrates for minutes (the lock dies with its holder's connection).
     * @return list<array{version: string, action: string, ms: int}> What was done: `created`,
     *     `baseline`, `checkpoint` or `applied` per version.
     * @throws SchemaException The run was refused, or a version failed — its message names the
     *     version and why; versions before it stay applied.
     */
    public function migrate(int $lockTimeout = 300): array
    {
        $versions = $this->directory->versions($this->driver);
        if ($versions === []) {
            return [];
        }
        $this->history->ensure();
        $this->history->lock($lockTimeout, fn(int $waited) => $this->logger->info($waited === 0
            ? "{$this->label}: waiting for the schema lock — another instance is migrating"
            : "{$this->label}: still waiting for the schema lock — " . self::seconds($waited)));
        try {
            $rows = $this->history->rows();
            // The keys after: they fold the history, which must add up first.
            $problems = $this->problems($versions, $rows) ?: $this->refusedKeys($versions, $rows);
            if ($problems !== []) {
                throw new SchemaException("{$this->label}: " . implode(' ', $problems));
            }
            $done = [];
            if ($rows === []) {
                if (!$this->anyTable($versions)) {
                    return $this->createFresh($versions);
                }
                $done = $this->baseline($versions);
                $rows = $this->history->rows();
            }
            foreach ($this->pending($versions, $rows) as $v) {
                if (($rows[$v->version]['state'] ?? null) === 'running') {
                    // Only where a schema change commits at once: the run before was stopped
                    // midway (killed, a restart) — what it did is there, the rest is not.
                    $this->logger->warning(
                        "{$this->label}: {$v->label()} was stopped midway the last time — it runs again, "
                        . 'its done steps skipped and its code run again'
                    );
                }
                // A reinit pending here: the database has a history ({@see checkpoint()}).
                $done[] = $v->isReinit() ? $this->checkpoint($v) : $this->apply($v, $versions);
            }
            if ($done === []) {
                // Debug: a start with nothing to apply says nothing.
                $this->logger->debug("{$this->label}: up to date at " . end($versions)->version);
            }
            return $done;
        } finally {
            $this->history->unlock();
        }
    }

    /** @return list<array{version: string, action: string, ms: int}> */
    private function createFresh(array $versions): array
    {
        $t0 = hrtime(true);
        $model = SchemaModel::fold($versions);
        $this->transaction(function () use ($model, $versions): void {
            foreach (SchemaSql::create($model, $this->driver, $this->missingObjects($versions)) as $sql) {
                $this->run($sql);
            }
            $this->inspector->forget();
            $this->verify($model, end($versions));
            foreach ($versions as $v) {
                $this->history->record($v, 'created');
            }
        });
        $ms = self::ms($t0);
        $last = end($versions);
        $this->logger->info(
            "{$this->label}: fresh database — created at {$last->version} in {$ms} ms, "
            . count($versions) . ' version(s) recorded'
        );
        return self::actions($versions, 'created');
    }

    /**
     * The schemas and extensions of the versions that the database does not have yet. A fresh
     * database may have some: the config's schema (made with the history, or by whoever gave
     * the user it), an extension a DBA installed — not made again, as an upgrade does not.
     *
     * @return array{schemas: list<string>, extensions: array<string, string>}
     */
    private function missingObjects(array $versions): array
    {
        $objects = SchemaModel::objects($versions);
        $objects['schemas'] = array_values(array_filter(
            $objects['schemas'],
            fn(string $s) => !$this->inspector->isApplied(['op' => 'createSchema', 'name' => $s]),
        ));
        $objects['extensions'] = array_filter(
            $objects['extensions'],
            fn(string $name) => !$this->inspector->isApplied(['op' => 'createExtension', 'name' => $name]),
            ARRAY_FILTER_USE_KEY,
        );
        return $objects;
    }

    /**
     * A database with the history's tables and no history: how far it already is — the
     * latest version it matches, which `migrate` records as baseline with every one before
     * it. Reads the database, writes nothing: what `--dry` shows is what a run does.
     *
     * A version of code only changes no table: the tables match it as well as the version
     * before it, and nothing says whether its code ran. Such versions at the end of the match
     * are left out of it — applied, their code run, as on a database with a history. A
     * version with code inside the match cannot be: the schema moved on after it, and its
     * code was written for the one before — it is recorded, and said in `warnings`.
     *
     * @param list<SchemaVersionFile>|null $versions The versions of the directory when null.
     * @return array{matched: int, differences: list<string>, warnings: list<string>} `matched`:
     *     how many versions, from the first, the database already is; 0 — none, `differences`
     *     (against the last version) say why. `warnings`: the versions with code the baseline
     *     records without running it.
     */
    public function baselineMatch(?array $versions = null): array
    {
        $versions ??= $this->directory->versions($this->driver);
        $differences = [];
        for ($i = count($versions) - 1; $i >= 0; $i--) {
            $cmp = $this->inspector->compare(SchemaModel::fold(array_slice($versions, 0, $i + 1)));
            if ($cmp['differences'] === []) {
                $matched = $i + 1;
                while ($matched > 1 && $versions[$matched - 1]->hasCode() && $versions[$matched - 1]->changes === []) {
                    $matched--;
                }
                return [
                    'matched' => $matched,
                    'differences' => [],
                    'warnings' => self::unrunCode(array_slice($versions, 0, $matched)),
                ];
            }
            if ($i === count($versions) - 1) {
                $differences = $cmp['differences'];
            }
        }
        return ['matched' => 0, 'differences' => $differences, 'warnings' => []];
    }

    /**
     * @param list<SchemaVersionFile> $baseline
     * @return list<string>
     */
    private static function unrunCode(array $baseline): array
    {
        $warnings = [];
        foreach ($baseline as $v) {
            if ($v->hasCode()) {
                $warnings[] = "{$v->label()} is recorded as baseline without running its code (before() / after()): "
                    . 'the tables were there already, what the code does to the rows may not be — check it.';
            }
        }
        return $warnings;
    }

    /**
     * A database with the history's tables and no history: the latest version it matches.
     *
     * @return list<array{version: string, action: string, ms: int}>
     */
    private function baseline(array $versions): array
    {
        $match = $this->baselineMatch($versions);
        if ($match['matched'] === 0) {
            throw new SchemaException(
                "{$this->label}: the database has tables of the history but no history, and matches none of its "
                . 'versions. Against the last one: ' . implode('; ', array_slice($match['differences'], 0, 10)) . '.'
            );
        }
        $marked = array_slice($versions, 0, $match['matched']);
        foreach ($marked as $v) {
            $this->history->record($v, 'baseline');
        }
        $this->logger->info(
            "{$this->label}: a database without history matches {$versions[$match['matched'] - 1]->version} — "
            . count($marked) . ' version(s) recorded as baseline'
        );
        foreach ($match['warnings'] as $w) {
            $this->logger->warning("{$this->label}: {$w}");
        }
        return self::actions($marked, 'baseline');
    }

    /**
     * A reinit on a database with a history: it applied every version the reinit lists
     * ({@see problems()} says when it did not), so it has the reinit's schema — checked, and
     * the reinit recorded `checkpoint`. Nothing runs.
     *
     * @return array{version: string, action: string, ms: int}
     */
    private function checkpoint(SchemaVersionFile $v): array
    {
        $t0 = hrtime(true);
        $this->transaction(function () use ($v, $t0): void {
            $this->inspector->forget();
            $cmp = $this->inspector->compare(SchemaModel::fold([$v]));
            foreach ($cmp['notices'] as $n) {
                $this->logger->notice("{$this->label}: {$v->version}: {$n}");
            }
            if ($cmp['differences'] !== []) {
                throw new SchemaException(
                    "{$this->label}: {$v->label()}: the database applied every version it replaces, but differs "
                    . 'from its schema — ' . implode('; ', $cmp['differences'])
                    . '. Nothing was recorded: bring the database to its schema by hand, then migrate again.'
                );
            }
            $this->history->record($v, 'checkpoint', self::ms($t0));
        });
        $ms = self::ms($t0);
        $first = $v->replaces[0]['version'];
        $last = $v->replaces[count($v->replaces) - 1]['version'];
        $this->logger->info(
            "{$this->label}: {$v->label()} — checkpoint: the database has every version it replaces "
            . "({$first}–{$last}), nothing run"
        );
        return ['version' => $v->version, 'action' => 'checkpoint', 'ms' => $ms];
    }

    /** @return array{version: string, action: string, ms: int} */
    private function apply(SchemaVersionFile $v, array $versions): array
    {
        $after = SchemaModel::fold(array_slice($versions, 0, array_search($v, $versions, true) + 1));
        $t0 = hrtime(true);
        $run = function () use ($v, $after, $t0): void {
            $plan = SchemaSql::plan($v->changes, $this->driver);
            $rebuilt = SchemaSql::rebuilt($v->changes, $this->driver);
            $code = $v->code();
            $code?->before($this->db);
            $this->inspector->forget();
            foreach ($plan as ['change' => $change, 'sql' => $sql]) {
                if ($sql === [] || SchemaSql::byRebuild($change, $rebuilt)) {
                    continue;
                }
                if ($this->inspector->isApplied($change)) {
                    $this->logger->debug(
                        "{$this->label}: {$v->version} {$change['op']} " . ($change['table'] ?? $change['name'] ?? '')
                        . ' — already there'
                    );
                    continue;
                }
                foreach ($sql as $statement) {
                    $this->run($statement);
                }
                $this->inspector->forget();
            }
            $this->dropKeyIndexes($v, $after);
            foreach ($rebuilt as $table) {
                $have = array_keys($this->inspector->table($table)['columns'] ?? []);
                foreach (SchemaSql::rebuild($table, $after[$table], $have) as $statement) {
                    $this->run($statement);
                }
                $this->inspector->forget();
                $this->logger->debug("{$this->label}: {$v->version} {$table} rebuilt");
            }
            $code?->after($this->db);
            $this->inspector->forget();
            $this->verify($after, $v);
            if ($rebuilt !== []) {
                $this->foreignKeysHold();
            }
            $this->history->record($v, 'applied', self::ms($t0));
        };
        try {
            if (SchemaSql::rebuilt($v->changes, $this->driver) !== []) {
                $this->withoutForeignKeys(fn() => $this->transaction($run));
            } elseif ($this->transactional()) {
                $this->transaction($run);
            } else {
                $this->history->record($v, 'running');
                $run();
            }
        } catch (\Throwable $e) {
            if (!$this->transactional()) {
                $this->history->record($v, 'failed', self::ms($t0));
            }
            $this->inspector->forget();
            $how = $this->transactional()
                ? 'rolled back'
                : 'recorded as failed; it runs again from its start next time';
            throw new SchemaException(
                "{$this->label}: {$v->label()} failed and was {$how}: " . $e->getMessage(),
                previous: $e,
            );
        }
        $ms = self::ms($t0);
        $this->logger->info("{$this->label}: {$v->label()} applied in {$ms} ms");
        return ['version' => $v->version, 'action' => 'applied', 'ms' => $ms];
    }

    /** @throws SchemaException The database is not what the version says. */
    private function verify(array $model, SchemaVersionFile $v): void
    {
        $cmp = $this->inspector->compare($model);
        foreach ($cmp['notices'] as $n) {
            $this->logger->notice("{$this->label}: {$v->version}: {$n}");
        }
        if ($cmp['differences'] !== []) {
            throw new SchemaException(
                "after {$v->version} the database differs from its model — " . implode('; ', $cmp['differences'])
            );
        }
    }

    /** @return list<string> */
    private function problems(array $versions, array $rows): array
    {
        $problems = [];
        $byVersion = [];
        foreach ($versions as $v) {
            $byVersion[$v->version] = $v;
        }
        $reinit = isset($versions[0]) && $versions[0]->isReinit() ? $versions[0] : null;
        $replaced = $reinit === null ? [] : array_column($reinit->replaces, null, 'version');
        $lastApplied = null;
        foreach ($rows as $version => $r) {
            $v = $byVersion[$version] ?? null;
            if ($v === null && isset($replaced[$version])) {
                continue;               // gone with the reinit: checkpointProblems() reads them
            }
            if ($v === $reinit && $v !== null && $r['name'] !== $v->name) {
                $problems[] = "{$version}_{$r['name']} is in the database's history, and {$v->label()} — a reinit "
                    . 'of another history — has its number: it replaces none of this database\'s versions.';
                continue;
            }
            if ($v === null) {
                $problems[] = "{$version}_{$r['name']} is in the database's history, but its files are gone from "
                    . 'the project — restore them.';
                continue;
            }
            if (!in_array($r['state'], ['failed', 'running'], true)) {
                $lastApplied = $version;
                if ($r['checksum'] !== $v->checksum) {
                    $problems[] = "{$v->label()} changed after this database applied it (checksum {$r['checksum']} → "
                        . "{$v->checksum}): a version once applied is not edited — "
                        . 'record the change as a new snapshot.';
                }
            }
        }
        if ($lastApplied !== null) {
            foreach ($versions as $v) {
                $older = SchemaVersionFile::number($v->version) < SchemaVersionFile::number($lastApplied);
                if ($older && !isset($rows[$v->version])) {
                    $problems[] = "{$v->label()} is older than {$lastApplied}, the last version applied here, and was "
                        . 'never applied: it arrived late — record it again as a new snapshot.';
                }
            }
        }
        if ($reinit !== null && $rows !== [] && !isset($rows[$reinit->version])) {
            array_push($problems, ...$this->checkpointProblems($reinit, $rows));
        }
        return $problems;
    }

    /**
     * Whether a database with a history can take the reinit as a checkpoint: of the versions it
     * lists, every one from the first this database has to the last, applied here with the files
     * the reinit lists. The versions it lacks are gone with the reinit — a database behind it is
     * brought to its last version with a release before the reinit first.
     *
     * @return list<string>
     */
    private function checkpointProblems(SchemaVersionFile $reinit, array $rows): array
    {
        $listed = $reinit->replaces;
        $at = null;
        foreach ($listed as $i => $r) {
            if (isset($rows[$r['version']])) {
                $at ??= $i;
            }
        }
        if ($at === null) {
            return [];          // none of them here: problems() said what the history has instead
        }
        $problems = [];
        $missing = [];
        $have = null;
        foreach (array_slice($listed, $at) as $r) {
            $row = $rows[$r['version']] ?? null;
            $label = "{$r['version']}_{$r['name']}";
            if ($row === null) {
                $missing[] = $label;
                continue;
            }
            if (in_array($row['state'], ['failed', 'running'], true)) {
                $problems[] = "{$label} " . ($row['state'] === 'failed' ? 'failed here' : 'was stopped midway here')
                    . ", and {$reinit->label()} replaces it: finish it with a release before the reinit, then "
                    . 'migrate with this one.';
                continue;
            }
            if ($row['checksum'] !== $r['checksum']) {
                $problems[] = "{$label} was applied here with other files than {$reinit->label()} replaces "
                    . "(checksum {$row['checksum']} → {$r['checksum']}): this database went another way — another "
                    . 'branch, an edited version. It cannot take the reinit.';
                continue;
            }
            $have = $label;
        }
        if ($missing !== []) {
            $last = $listed[count($listed) - 1];
            $gone = count($missing) > 4
                ? "{$missing[0]} … " . end($missing) . ' (' . count($missing) . ')'
                : implode(', ', $missing);
            $problems[] = isset($rows[$last['version']])
                ? "{$reinit->label()} replaces {$gone}, which this database never applied — it went another way. "
                    . 'It cannot take the reinit.'
                : "{$reinit->label()} replaces the versions up to {$last['version']}_{$last['name']}, and this "
                    . 'database is at ' . ($have ?? 'none of them') . ": {$gone} "
                    . (count($missing) === 1 ? 'is' : 'are') . ' gone with the reinit. Bring it to '
                    . "{$last['version']} with a release before the reinit first, then migrate with this one.";
        }
        return $problems;
    }

    /**
     * MySQL, not MariaDB: an index the server refuses — TEXT, BLOB or JSON in its key, a key
     * over 3072 bytes. `snapshot` cannot tell the two servers apart (it has no connection) and
     * only says so; here the server is known, and the run is refused before anything of it
     * runs — not a version stopped midway with its table made and its index failed. A fresh
     * database is checked against the last model, any other after each version it lacks.
     *
     * @return list<string>
     */
    private function refusedKeys(array $versions, array $rows): array
    {
        if ($versions === [] || $this->driver !== 'mysql' || $this->isMariaDb()) {
            return [];
        }
        $checks = [];
        if ($rows === [] && !$this->anyTable($versions)) {
            $checks[] = [end($versions), SchemaModel::fold($versions)];
        } else {
            foreach ($this->pending($versions, $rows) as $v) {
                if ($v->isReinit()) {
                    continue;       // a checkpoint builds nothing
                }
                $checks[] = [$v, SchemaModel::fold(array_slice($versions, 0, array_search($v, $versions, true) + 1))];
            }
        }
        $problems = [];
        $seen = [];
        foreach ($checks as [$v, $model]) {
            foreach ($model as $table => $t) {
                $types = array_map(fn(array $c) => $c['type'], $t['columns']);
                foreach ($t['indexes'] as $index => $sql) {
                    if (isset($seen[$index]) || !preg_match('/\(([^()]*)\)\s*$/', $sql, $m)) {
                        continue;
                    }
                    $columns = array_map(fn(string $c) => preg_split('/\s+/', trim($c))[0], explode(',', $m[1]));
                    $why = SchemaCheck::mysqlKey($types, $columns);
                    if ($why !== null) {
                        $seen[$index] = true;
                        $problems[] = "{$v->label()}: {$table}: {$index}: {$why}. On MySQL the version would stop "
                            . 'midway at it, so none of it runs — change the entity and record the version again '
                            . '(remove its file while no database has applied it).';
                    }
                }
            }
        }
        return $problems;
    }

    private function isMariaDb(): bool
    {
        return $this->mariaDb ??= str_contains(
            strtolower((string) $this->db->query('SELECT VERSION()')->fetchColumn()),
            'mariadb',
        );
    }

    /** @return list<SchemaVersionFile> Versions not applied, a failed one first. */
    private function pending(array $versions, array $rows): array
    {
        return array_values(array_filter(
            $versions,
            fn(SchemaVersionFile $v) => !isset($rows[$v->version])
                || in_array($rows[$v->version]['state'], ['failed', 'running'], true),
        ));
    }

    /** Whether the database has any table the history ever had. */
    private function anyTable(array $versions): bool
    {
        $tables = [];
        foreach ($versions as $v) {
            foreach ($v->changes as $c) {
                if ($c['op'] === 'createTable') {
                    $tables[$c['table']] = true;
                }
            }
        }
        foreach (array_keys($tables) as $t) {
            if ($this->inspector->hasTable($t)) {
                return true;
            }
        }
        return false;
    }

    /**
     * MySQL / MariaDB give a foreign key an index of its name when no index has its columns —
     * and keep it when the key is dropped: an upgraded database kept `fk_users_group_id`, one
     * created fresh never had it. Dropped with its key, unless the model has an index of that
     * name. After the steps, every time: a version stopped between the two finds it here.
     */
    private function dropKeyIndexes(SchemaVersionFile $v, array $model): void
    {
        if ($this->driver !== 'mysql') {
            return;
        }
        foreach ($v->changes as $c) {
            if ($c['op'] !== 'dropConstraint' || $c['kind'] !== 'foreign') {
                continue;
            }
            $have = $this->inspector->table($c['table']);
            $left = $have !== null && in_array($c['name'], $have['indexes'], true);
            if ($left && !isset($model[$c['table']]['indexes'][$c['name']])) {
                try {
                    $this->db->exec("ALTER TABLE {$c['table']} DROP INDEX {$c['name']}");
                } catch (\PDOException $e) {
                    if (($e->errorInfo[1] ?? null) !== 1553) {
                        throw $e;
                    }
                    // 1553: another foreign key uses it — the server keeps it, and so do we.
                }
                $this->inspector->forget();
            }
        }
    }

    /**
     * One statement of a version. On MySQL / MariaDB a table name without a database is in the
     * database of the table at hand — a key from `shop.payments` to `orders` was looked for in
     * `shop` and refused (errno 150). Such a reference gets the connection's database, which
     * a snapshot cannot know; PostgreSQL finds it by its search_path.
     */
    private function run(string $statement): void
    {
        $elsewhere = '/^\s*(?:CREATE|ALTER)\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?\w+\./i';
        if ($this->driver === 'mysql' && preg_match($elsewhere, $statement)) {
            $this->database ??= (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
            $statement = (string) preg_replace(
                '/\bREFERENCES\s+(\w+)\s*\(/i',
                "REFERENCES `{$this->database}`.$1(",
                $statement,
            );
        }
        $this->db->exec($statement);
    }

    /**
     * SQLite, a table rebuilt: foreign keys off around the version's transaction — inside one
     * the pragma does nothing, and a DROP TABLE with them on deletes the rows that point at it
     * (or cascades into them). Back as they were after.
     */
    private function withoutForeignKeys(callable $work): void
    {
        $on = (bool) $this->db->query('PRAGMA foreign_keys')->fetchColumn();
        if ($on) {
            $this->db->exec('PRAGMA foreign_keys = OFF');
        }
        try {
            $work();
        } finally {
            if ($on) {
                $this->db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /**
     * After a rebuild, with foreign keys off: every row still points at a row — or the version
     * rolls back, saying where.
     *
     * @throws SchemaException
     */
    private function foreignKeysHold(): void
    {
        $broken = $this->db->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_ASSOC);
        if ($broken === []) {
            return;
        }
        $where = [];
        foreach ($broken as $row) {
            $key = "{$row['table']} → {$row['parent']}";
            $where[$key] = ($where[$key] ?? 0) + 1;
        }
        throw new SchemaException('rows point at no row after the rebuild: ' . implode(', ', array_map(
            fn(string $k, int $n) => "{$k} ({$n})",
            array_keys($where),
            $where,
        )) . ' — clear them in before().');
    }

    /** PostgreSQL and SQLite roll a schema change back; MySQL and MariaDB commit it at once. */
    private function transactional(): bool
    {
        return $this->driver !== 'mysql';
    }

    private function transaction(callable $work): void
    {
        if (!$this->transactional()) {
            $work();
            return;
        }
        $this->db->beginTransaction();
        try {
            $work();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array{version: string, action: string, ms: int}> */
    private static function actions(array $versions, string $action): array
    {
        return array_map(
            fn(SchemaVersionFile $v) => ['version' => $v->version, 'action' => $action, 'ms' => 0],
            $versions,
        );
    }

    /** 150 → "2m30s". */
    private static function seconds(int $s): string
    {
        return $s >= 60 ? intdiv($s, 60) . 'm' . ($s % 60) . 's' : "{$s}s";
    }

    private static function ms(int $t0): int
    {
        return (int) round((hrtime(true) - $t0) / 1e6);
    }
}
