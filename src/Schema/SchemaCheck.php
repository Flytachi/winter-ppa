<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Schema;

use Flytachi\Winter\Ppa\Mapping\Constants\FKAction;
use Flytachi\Winter\Ppa\Mapping\Constants\IndexMethod;
use Flytachi\Winter\Ppa\Mapping\Constants\IndexType;
use Flytachi\Winter\Ppa\Mapping\Structure\ForeignKey;
use Flytachi\Winter\Ppa\Mapping\Structure\Index;
use Flytachi\Winter\Ppa\Mapping\Structure\Table;

/**
 * What the entities declare that a server will not build as declared — said before anything
 * runs: by `call db snapshot` (an error records nothing), `call db sql` and `call db migrate`.
 * Not by the mapping itself: that runs at every start of the application, and an index
 * created long ago must not stop it.
 *
 * An error is what would fail on the server, or be built with another meaning (a partial
 * unique index without its WHERE is unique over every row). A notice is what is left out
 * and only costs speed or size: a HASH index is a B-tree on InnoDB, an operator class is
 * PostgreSQL's — the same entities stay good for every driver.
 */
final class SchemaCheck
{
    /** PostgreSQL types with no default operator class for GIN / GiST: they need an extension. */
    private const string SCALAR = '/^(SMALLINT|INT|INTEGER|BIGINT|SERIAL|BIGSERIAL|VARCHAR|CHAR|CHARACTER|TEXT|NUMERIC|'
        . 'DECIMAL|REAL|DOUBLE|FLOAT|BOOLEAN|BOOL|DATE|TIME|TIMESTAMP|TIMESTAMPTZ|UUID)\b/i';

    /** Operator classes and the extension that brings them. */
    private const array OP_CLASS_EXTENSION = [
        'gin_trgm_ops' => 'pg_trgm',
        'gist_trgm_ops' => 'pg_trgm',
    ];

    private function __construct()
    {
    }

    /**
     * @param iterable<Table> $tables
     * @param list<string> $extensions The extensions the config declares (`#[Extension]`), by name.
     * @return array{errors: list<string>, notices: list<string>}
     */
    public static function tables(iterable $tables, string $driver, array $extensions = []): array
    {
        $errors = [];
        $notices = [];
        $tables = is_array($tables) ? $tables : iterator_to_array($tables, false);
        if ($driver === 'pgsql') {
            array_push($errors, ...self::ambiguousReferences($tables));
        }
        foreach ($tables as $table) {
            $name = $table->getFullName();
            array_push($errors, ...self::reserved($table, $name, $driver));
            $types = [];
            $indexes = $table->indexes;
            foreach ($table->columns as $column) {
                $types[$column->name] = (string) $column->type;
                array_push($indexes, ...$column->indexes);
            }
            $seen = [];
            foreach ($indexes as $index) {
                if ($index->type === IndexType::PRIMARY) {
                    continue;
                }
                $indexName = $index->nameFor($name, $driver);
                if (isset($seen[$indexName])) {
                    $errors[] = "{$name}: two indexes are named {$indexName} ({$seen[$indexName]} and "
                        . self::what($index) . '): give one of them a name: `#[Index(name: …)]`.';
                    continue;
                }
                $seen[$indexName] = self::what($index);
                $named = [...array_values($index->columns), ...$index->includeColumns];
                $unknown = array_diff($named, array_keys($types));
                if ($unknown !== []) {
                    $errors[] = "{$indexName}: " . implode(', ', $unknown) . ' is no column of ' . $name
                        . ' — renamed or gone? Name a column the entity has.';
                    continue;
                }
                [$e, $n] = self::index($index, $indexName, $types, $driver, $extensions);
                array_push($errors, ...$e);
                array_push($notices, ...$n);
            }
            if ($driver === 'mysql') {
                array_push($errors, ...self::setDefault($table, $name));
            }
            if ($driver === 'sqlite') {
                array_push($errors, ...self::rowid($table, $name, $indexes));
            }
        }
        return ['errors' => $errors, 'notices' => $notices];
    }

    /** @return array{list<string>, list<string>} */
    private static function index(Index $i, string $name, array $types, string $driver, array $extensions): array
    {
        $errors = [];
        $notices = [];
        $unique = $i->type === IndexType::UNIQUE;
        if ($unique && $i->method !== IndexMethod::BTREE) {
            $errors[] = "{$name}: a unique index is a B-tree — #[Unique(method: {$i->method->name})] is not built "
                . 'by any server here. Leave the method out.';
        }
        switch ($driver) {
            case 'mysql':
                if ($unique) {
                    // its method is refused above
                } elseif ($i->method === IndexMethod::HASH) {
                    $notices[] = "{$name}: HASH is built as a B-tree on MySQL / MariaDB (InnoDB has no hash index).";
                } elseif (in_array($i->method, [IndexMethod::GIN, IndexMethod::GIST], true)) {
                    $errors[] = "{$name}: MySQL / MariaDB have no {$i->method->name} index — keep it to a PostgreSQL "
                        . 'database, or use a B-tree.';
                }
                $key = self::mysqlKey($types, array_values($i->columns));
                if ($key !== null) {
                    $notices[] = "{$name}: {$key}. MariaDB builds it; on MySQL "
                        . '`call db migrate` refuses the version, before any of it runs.';
                }
                if ($i->where !== null) {
                    $unique
                        ? $errors[] = "{$name}: MySQL / MariaDB have no partial index — without WHERE {$i->where} the "
                            . 'unique index would hold over every row. Make it unique by the columns, or check it '
                            . 'in code.'
                        : $notices[] = "{$name}: MySQL / MariaDB have no partial index — built over every row, "
                            . "without WHERE {$i->where}.";
                }
                break;
            case 'sqlite':
                if ($i->method !== IndexMethod::BTREE && !$unique) {
                    $notices[] = "{$name}: SQLite has one kind of index — {$i->method->name} is built as its B-tree.";
                }
                break;
            case 'pgsql':
                if ($i->method === IndexMethod::HASH && count($i->columns) > 1) {
                    $errors[] = "{$name}: a HASH index has one column on PostgreSQL ("
                        . implode(', ', $i->columns) . '): use a B-tree, or one column.';
                }
                if (in_array($i->method, [IndexMethod::GIN, IndexMethod::GIST], true)) {
                    array_push($errors, ...self::ginGist($i, $name, $types, $extensions));
                }
                break;
        }
        if ($i->opClass !== null && $driver !== 'pgsql') {
            $notices[] = "{$name}: the operator class {$i->opClass} is PostgreSQL's — left out on {$driver}.";
        }
        if ($i->opClass !== null && $driver === 'pgsql') {
            $ext = self::OP_CLASS_EXTENSION[strtolower($i->opClass)] ?? null;
            if ($ext !== null && !in_array($ext, $extensions, true)) {
                $errors[] = "{$name}: the operator class {$i->opClass} comes with the extension {$ext}: "
                    . "declare #[Extension('{$ext}')] on the database's config.";
            }
        }
        if ($i->includeColumns !== [] && $driver !== 'pgsql') {
            $notices[] = "{$name}: INCLUDE (" . implode(', ', $i->includeColumns) . ") is PostgreSQL's — left out on "
                . "{$driver}.";
        }
        return [$errors, $notices];
    }

    /**
     * GIN and GiST index what has an operator class for them — JSONB, arrays, full text,
     * geometry. A plain column needs one: `pg_trgm`'s for text, or `btree_gin` / `btree_gist`.
     *
     * @return list<string>
     */
    private static function ginGist(Index $i, string $name, array $types, array $extensions): array
    {
        $method = $i->method->name;
        $btreeExt = $i->method === IndexMethod::GIN ? 'btree_gin' : 'btree_gist';
        $errors = [];
        foreach (array_values($i->columns) as $k => $column) {
            if ($k === 0 && $i->opClass !== null) {
                continue;           // its operator class is given (and its extension checked)
            }
            $type = $types[$column] ?? '';
            // An array (`TEXT[]`) has its operator class: GIN is what it is for.
            $array = str_contains($type, '[]') || preg_match('/\bARRAY\b/i', $type);
            if ($type === '' || $array || !preg_match(self::SCALAR, $type) || in_array($btreeExt, $extensions, true)) {
                continue;
            }
            $hint = preg_match('/^(VARCHAR|CHAR|CHARACTER|TEXT)\b/i', $type)
                ? "for text search give it opClass: '" . strtolower($method) . "_trgm_ops' with "
                    . "#[Extension('pg_trgm')], or declare #[Extension('{$btreeExt}')]"
                : "declare #[Extension('{$btreeExt}')] on the database's config, or use a B-tree";
            $errors[] = "{$name}: PostgreSQL has no {$method} operator class for {$column} ({$type}) — {$hint}.";
        }
        return $errors;
    }

    /**
     * SQLite counts an id only as the whole primary key — `id INTEGER PRIMARY KEY
     * AUTOINCREMENT`. In a key of two columns it is a plain column, and a row inserted
     * without it breaks its NOT NULL.
     *
     * @param list<Index> $indexes Every index of the table, its primary key among them.
     * @return list<string>
     */
    private static function rowid(Table $table, string $name, array $indexes): array
    {
        $key = [];
        foreach ($indexes as $index) {
            if ($index->type === IndexType::PRIMARY) {
                array_push($key, ...array_values($index->columns));
            }
        }
        $key = array_values(array_unique($key));
        $errors = [];
        foreach ($table->columns as $column) {
            if (SchemaSql::autoincrement((string) $column->type) && $key !== [$column->name]) {
                $errors[] = "{$name}.{$column->name}: SQLite counts an id only as the whole primary key — in ("
                    . implode(', ', $key) . ') it is not counted, a row without it fails. Make it the primary '
                    . 'key alone, or give the ids yourself (`#[Integer]`).';
            }
        }
        return $errors;
    }

    /**
     * A name the server takes for its own: ppa writes names unquoted, the server refuses the
     * statement — `CREATE TABLE groups` on MySQL 8 — at migrate, after the snapshot is written.
     *
     * @return list<string>
     */
    private static function reserved(Table $table, string $name, string $driver): array
    {
        $server = match ($driver) {
            'mysql' => 'MySQL / MariaDB',
            'pgsql' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => $driver,
        };
        $errors = [];
        if (ReservedWords::is($table->name, $driver)) {
            $errors[] = "{$name}: `{$table->name}` is a word of {$server} — the server refuses it as a table name. "
                . 'Name the table otherwise (the repository\'s `$table`).';
        }
        foreach ($table->columns as $column) {
            if (ReservedWords::is($column->name, $driver)) {
                $errors[] = "{$name}.{$column->name}: `{$column->name}` is a word of {$server} — the server refuses "
                    . 'it as a column name. Name the property otherwise.';
            }
        }
        return $errors;
    }

    /**
     * InnoDB takes `SET DEFAULT` and drops it without a word: the key is made, its action is
     * not — a row whose parent changes keeps a reference to nothing the entities allow.
     *
     * @return list<string>
     */
    private static function setDefault(Table $table, string $name): array
    {
        $errors = [];
        foreach (self::foreignKeys($table) as [$column, $key]) {
            foreach (['UPDATE' => $key->onUpdate, 'DELETE' => $key->onDelete] as $on => $action) {
                if ($action === FKAction::SET_DEFAULT) {
                    $errors[] = "{$name}.{$column}: ON {$on} SET DEFAULT is not kept by MySQL / MariaDB (InnoDB "
                        . 'makes the key without it) — use SET NULL, CASCADE or RESTRICT.';
                }
            }
        }
        return $errors;
    }

    /**
     * Why MySQL will not build an index of these columns — `null` when it will. MySQL keys a
     * TEXT / BLOB only by a prefix length (error 1170), which an entity does not give; a JSON
     * column not at all (3152); and a key is at most 3072 bytes (1071) — a VARCHAR counted at 4
     * bytes a character (utf8mb4, the server's default). MariaDB builds all three, by a prefix
     * of the value — and a unique one over the whole value, by a hash.
     *
     * @param array<string, string> $types Column => its type, as the model keeps it.
     * @param list<string> $columns The index's columns.
     */
    public static function mysqlKey(array $types, array $columns): ?string
    {
        $bytes = 0;
        $counted = [];
        foreach ($columns as $column) {
            $type = strtoupper(trim($types[$column] ?? ''));
            if (preg_match('/^(TINY|MEDIUM|LONG)?(TEXT|BLOB)\b/', $type)) {
                return "{$column} is {$type}, and MySQL keys it only by a prefix length (error 1170) — make it "
                    . '#[Varchar(n)], or leave the index to the other servers';
            }
            if (preg_match('/^JSON\b/', $type)) {
                return "{$column} is JSON, and MySQL keys it only through a generated column (error 3152) — leave the "
                    . 'index to the other servers';
            }
            if (preg_match('/^(VAR)?CHAR(ACTER)?\s*\((\d+)\)/', $type, $m)) {
                $bytes += 4 * (int) $m[3];
                $counted[] = "{$column} {$type}";
            } elseif (preg_match('/^(VAR)?BINARY\s*\((\d+)\)/', $type, $m)) {
                $bytes += (int) $m[2];
                $counted[] = "{$column} {$type}";
            } else {
                $bytes += 8;
            }
        }
        if ($bytes > 3072) {
            return "its key is up to {$bytes} bytes (" . implode(', ', $counted) . ' — 4 bytes a character in '
                . 'utf8mb4), and MySQL keys at most 3072 (error 1071) — make the VARCHAR shorter';
        }
        return null;
    }

    /**
     * PostgreSQL: a foreign key that names a table without a schema, when the entities have
     * that name in two schemas — which one is meant the snapshot cannot tell
     * ({@see SchemaModel::referencedTables()} names the one there is).
     *
     * @param list<Table> $tables
     * @return list<string>
     */
    private static function ambiguousReferences(array $tables): array
    {
        $byName = [];
        foreach ($tables as $table) {
            $byName[$table->name][] = $table->getFullName();
        }
        $errors = [];
        foreach ($tables as $table) {
            foreach (self::foreignKeys($table) as [$column, $key]) {
                $found = $byName[$key->referencedTable] ?? [];
                if (!str_contains($key->referencedTable, '.') && count($found) > 1) {
                    $errors[] = "{$table->getFullName()}.{$column}: the foreign key names {$key->referencedTable}, and "
                        . 'the entities have ' . implode(' and ', $found) . ' — name the schema: '
                        . "#[ForeignKey('{$found[0]}', …)].";
                }
            }
        }
        return $errors;
    }

    /** @return list<array{string, ForeignKey}> The table's foreign keys, with their columns. */
    private static function foreignKeys(Table $table): array
    {
        $keys = array_map(fn(ForeignKey $k) => [(string) $k->columnName, $k], $table->foreignKeys);
        foreach ($table->columns as $column) {
            if ($column->foreignKey !== null) {
                $keys[] = [$column->name, $column->foreignKey];
            }
        }
        return $keys;
    }

    private static function what(Index $i): string
    {
        $kind = $i->type === IndexType::UNIQUE ? 'Unique' : 'Index';
        return "{$kind} " . $i->method->name . ' (' . implode(', ', $i->columns) . ')';
    }
}
