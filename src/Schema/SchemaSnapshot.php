<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Schema;

use Flytachi\Winter\Ppa\Mapping\Structure\Extension;
use Flytachi\Winter\Ppa\Mapping\Structure\Table;

/**
 * A new version from the entities: the difference between what they declare and what the
 * history folds to, written as `<version>_<name>.json` — and, for a custom version, the
 * skeleton of its code beside it.
 */
final class SchemaSnapshot
{
    private function __construct()
    {
    }

    /**
     * The difference a snapshot would record.
     *
     * @param iterable<Table> $tables The entities' tables for this database.
     * @param list<string> $drop
     * @param list<string> $keep
     * @param iterable<Extension> $extensions The config's `#[Extension]`s.
     */
    public static function diff(
        SchemaDirectory $dir,
        iterable $tables,
        string $driver,
        array $drop = [],
        array $keep = [],
        bool $custom = false,
        iterable $extensions = [],
    ): SchemaDiff {
        $tables = is_array($tables) ? $tables : iterator_to_array($tables, false);
        $extensions = is_array($extensions) ? $extensions : iterator_to_array($extensions, false);
        $versions = $dir->versions($driver);
        $diff = SchemaDiff::compute(
            SchemaModel::fold($versions),
            SchemaModel::declared($tables, $driver, $extensions),
            $versions,
            $drop,
            $keep,
            $custom,
            SchemaModel::objects($versions),
            $driver,
        );
        // What the server would not build as declared: refused here, before it is recorded.
        $check = SchemaCheck::tables($tables, $driver, array_map(fn(Extension $e) => $e->name, $extensions));
        array_push($diff->errors, ...$check['errors']);
        array_push($diff->notices, ...$check['notices']);
        // What the driver cannot do by itself (SQLite: change a column, add a foreign key to a
        // table that exists) is said now, not when a database applies the version: in a custom
        // version it is left to the code, in a plain one it is an error.
        $created = array_column(array_filter($diff->changes, fn(array $c) => $c['op'] === 'createTable'), 'table');
        foreach ($diff->changes as $i => $c) {
            $insideCreate = $c['op'] === 'addConstraint' && in_array($c['table'], $created, true);
            if (($c['by'] ?? null) === 'code' || $insideCreate) {
                continue;
            }
            try {
                SchemaSql::change($c, $driver);
            } catch (SchemaException $e) {
                if ($custom) {
                    $diff->changes[$i]['by'] = 'code';
                } else {
                    $diff->errors[] = $e->getMessage() . ' Record it with `call db snapshot custom <name>`.';
                }
            }
        }
        return $diff;
    }

    /**
     * Writes the version.
     *
     * @return array{version: string, files: list<string>}
     * @throws SchemaException Nothing to record, or something that may not be recorded.
     */
    public static function write(
        SchemaDirectory $dir,
        SchemaDiff $diff,
        string $driver,
        ?string $name = null,
        bool $custom = false,
        ?string $namespace = null,
    ): array {
        if ($diff->errors !== []) {
            throw new SchemaException(implode(' ', $diff->errors));
        }
        if ($diff->isEmpty() && !$custom) {
            // A custom version may change data only: no schema change, its code all of it.
            throw new SchemaException('The entities match the last version: there is nothing to record.');
        }
        if ($diff->needsCode() && !$custom) {
            throw new SchemaException(
                'Some changes are left to code: record them with `call db snapshot custom <name>`.'
            );
        }
        $version = $dir->nextVersion();
        // The first version is the whole schema — `init`, not its first three tables.
        $name ??= $version === SchemaVersionFile::versionOf(1) ? 'init' : self::defaultName($diff->changes);
        $code = $custom ? self::skeleton($version, $name, $diff->changes, $namespace) : null;
        return ['version' => $version, 'files' => $dir->write($version, $name, $driver, $diff->changes, $code)];
    }

    /**
     * What `call db snapshot reinit` would do: the versions of the folder become one, the next
     * number — the whole schema in its changes, as `init` has it, and the versions it stands for
     * listed with their checksums (a reinit before it lends its own list: the chain goes on). The
     * entities are not read: the schema is the history's; the caller checks they match it.
     *
     * @return array{version: string, name: string, changes: list<array>,
     *     replaces: list<array{version: string, name: string, checksum: string}>, remove: list<string>,
     *     code: list<string>} `remove`: the files that go; `code`: the versions with code among them.
     * @throws SchemaException Fewer than two versions, a name that cannot be one — or changes that
     *     do not give the history's schema back (a bug: nothing is written).
     */
    public static function reinit(SchemaDirectory $dir, string $driver, ?string $name = null): array
    {
        $name ??= 'reinit';
        if (!preg_match(SchemaVersionFile::NAME_PATTERN, $name)) {
            throw new SchemaException("'{$name}' cannot name a version: lower-case letters, digits and _ only.");
        }
        $versions = $dir->versions($driver);
        if (count($versions) < 2) {
            throw new SchemaException(
                $versions === []
                    ? 'There are no versions: nothing to reinit.'
                    : "{$versions[0]->label()} is the only version: nothing to reinit."
            );
        }
        $model = SchemaModel::fold($versions);
        $objects = SchemaModel::objects($versions);
        $changes = SchemaModel::changesOf($model, $objects);
        $again = [];
        foreach ($changes as $c) {
            $again = SchemaModel::apply($again, $c);
        }
        $version = new SchemaVersionFile('V000', $name, $driver, $changes, '', null, '', '');
        if ($again !== $model || SchemaModel::objects([$version]) !== $objects) {
            throw new SchemaException(
                'The reinit would not give the schema of the history back — nothing written. Please report it.'
            );
        }
        $replaces = [];
        $remove = [];
        $code = [];
        foreach ($versions as $v) {
            array_push($replaces, ...$v->replaces);
            $replaces[] = ['version' => $v->version, 'name' => $v->name, 'checksum' => $v->checksum];
            $remove[] = $v->jsonPath;
            if ($v->phpPath !== null) {
                $remove[] = $v->phpPath;
                $code[] = $v->label();
            }
        }
        return [
            'version' => $dir->nextVersion(),
            'name' => $name,
            'changes' => $changes,
            'replaces' => $replaces,
            'remove' => $remove,
            'code' => $code,
        ];
    }

    /**
     * Writes a reinit {@see reinit()} planned: its file first, then the versions it replaces go.
     *
     * @return array{version: string, files: list<string>, removed: list<string>}
     */
    public static function writeReinit(SchemaDirectory $dir, array $plan, string $driver): array
    {
        $files = $dir->write($plan['version'], $plan['name'], $driver, $plan['changes'], replaces: $plan['replaces']);
        $removed = [];
        foreach ($plan['remove'] as $file) {
            if (is_file($file) && !unlink($file)) {
                throw new SchemaException(
                    "Cannot remove {$file}: remove it, and the other versions {$plan['version']} replaces, by hand."
                );
            }
            $removed[] = $file;
        }
        $codeDir = $dir->path . '/' . SchemaVersionFile::CODE_DIR;
        if (is_dir($codeDir) && (glob($codeDir . '/*') ?: []) === []) {
            rmdir($codeDir);
        }
        return ['version' => $plan['version'], 'files' => $files, 'removed' => $removed];
    }

    /** A name from the changes: `add_status`, `create_orders`, `rename_note`… — or `update`. */
    public static function defaultName(array $changes): string
    {
        $words = [];
        foreach ($changes as $c) {
            $w = match ($c['op']) {
                'createTable'    => 'create_' . self::short($c['table']),
                'dropTable'      => 'drop_' . self::short($c['table']),
                'addColumn'      => 'add_' . $c['column']['name'],
                'dropColumn'     => 'drop_' . $c['column'],
                'detachColumn'   => 'keep_' . $c['column'],
                'renameColumn'   => 'rename_' . $c['from'],
                'alterColumn'    => 'change_' . $c['column'],
                'setPrimaryKey'  => 'change_' . self::short($c['table']) . '_key',
                'renameTable'    => 'rename_' . self::short($c['from']),
                'createSchema'   => 'create_schema_' . $c['name'],
                'createExtension' => 'add_' . $c['name'],
                'dropExtension'  => 'drop_' . $c['name'],
                default          => null,
            };
            if ($w !== null && !in_array($w, $words, true)) {
                $words[] = $w;
            }
        }
        if ($words === []) {
            $indexes = array_filter($changes, fn($c) => str_contains($c['op'], 'Index'));
            $words[] = $indexes !== [] ? 'indexes' : 'constraints';
        }
        $name = strtolower(implode('_', array_slice($words, 0, 3)));
        $name = preg_replace('/[^a-z0-9_]+/', '_', $name);
        return strlen($name) > 60 ? 'update' : $name;
    }

    /**
     * The code of a custom version, to fill in: what is left to it, named.
     *
     * @param string|null $namespace Of the class — the config's class name, so that two databases,
     *     or an application and a package, may each have a V003_FillStock in one process.
     */
    public static function skeleton(string $version, string $name, array $changes, ?string $namespace = null): string
    {
        $ns = $namespace !== null && $namespace !== '' ? "\nnamespace " . trim($namespace, '\\') . ";\n" : '';
        // The version in the name: two versions may share a name, a class name may not.
        $class = $version . '_' . str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
        $left = array_filter($changes, fn(array $c) => ($c['by'] ?? null) === 'code');
        $todo = $changes === []
            ? "    // No schema change: this version is its code — change the data in after().\n"
            : ($left === []
            ? "    // The kernel makes every schema change of this version; the code moves the data.\n"
            : "    // Left to this code (\"by\": \"code\") — after() makes them:\n"
                . implode('', array_map(fn(array $c) => '    //   ' . self::describe($c) . "\n", $left)));
        return <<<PHP
            <?php

            declare(strict_types=1);
            {$ns}
            use Flytachi\\Winter\\Cdo\\Connection\\CDO;
            use Flytachi\\Winter\\Ppa\\Schema\\SchemaVersion;
            use Flytachi\\Winter\\Ppa\\Schema\\VersionCode;

            /**
             * {$version} {$name}
             *
             * before(): the schema is still the previous version's.
             * after():  the version's own changes are made; the database is checked against its model next.
             * On MySQL / MariaDB a failed version runs again from its start: keep the code safe to repeat.
             */
            #[SchemaVersion('{$version}')]
            final class {$class} extends VersionCode
            {
            {$todo}
                public function before(CDO \$db): void
                {
                }

                public function after(CDO \$db): void
                {
                }
            }

            PHP;
    }

    /** One line about a change, for a person. */
    public static function describe(array $c): string
    {
        $t = $c['table'] ?? '';
        $col = fn(array $x) => SchemaSql::columnDef($x);
        $by = ($c['by'] ?? null) === 'code' ? '   [by code]' : '';
        return match ($c['op']) {
            'createTable'    => "+ table      {$t} (" . implode(', ', array_column($c['columns'], 'name')) . ')',
            'dropTable'      => "- table      {$t}",
            'addColumn'      => "+ column     {$t}." . $col($c['column']),
            'dropColumn'     => "- column     {$t}.{$c['column']}",
            'detachColumn'   => "~ column     {$t}.{$c['column']} leaves the entity, stays in the database (--keep)",
            'renameColumn'   => "~ column     {$t}.{$c['from']} → {$c['to']}   (#[RenamedFrom])",
            'alterColumn'    => "~ column     {$t}.{$c['column']}: " . $col($c['from']) . ' → ' . $col($c['to']) . $by,
            'setPrimaryKey'  => "~ key        {$t} PRIMARY KEY (" . implode(', ', $c['columns']) . "){$by}",
            'addIndex'       => "+ index      {$c['name']}",
            'dropIndex'      => "- index      {$c['name']}",
            'renameTable'    => "~ table      {$c['from']} → {$c['to']}   (#[RenamedFrom])",
            'createSchema'   => "+ schema     {$c['name']}",
            'createExtension' => "+ extension  {$c['name']}",
            'dropExtension'  => "- extension  {$c['name']}",
            'addConstraint'  => "+ {$c['kind']}" . str_repeat(' ', max(1, 11 - strlen($c['kind']))) . $c['name'],
            'dropConstraint' => "- {$c['kind']}" . str_repeat(' ', max(1, 11 - strlen($c['kind']))) . $c['name'],
            default          => $c['op'],
        };
    }

    private static function short(string $table): string
    {
        $dot = strrpos($table, '.');
        return $dot === false ? $table : substr($table, $dot + 1);
    }
}
