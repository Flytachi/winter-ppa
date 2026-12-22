# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.5] — 2026-12-22

### Fixed

- **A worker stopped after concurrent first queries no longer hangs until it is killed
  (`worker exit timeout, forced termination`).** The first queries of a worker found no pool
  together, and while one waited on a log record — a file write under Swoole's hooks
  yields — the others built pools of their own: one per concurrent query, only the last
  registered. The rest stayed unreachable, each with its connections (more than
  `maxConnections` to the database) and, since winter-cpool 1.1.0 made housekeeping the
  default, its 30-second housekeeping timer. `shutdown()` could not clear those timers,
  so a stopping worker waited out `max_wait_time` and was force-killed. Everything that
  may yield now happens before the pool is registered, and a coroutine that loses the race
  takes the pool already there; a config is registered once the same way.

## [2.0.4] — 2026-12-19

### Fixed

- **PostgreSQL: a CHECK or a foreign key named past 63 bytes failed its version.** The server
  cuts an identifier at 63 bytes without a word, so the constraint was made as
  `chk_transaction_refund_products_8ed2…389` while the model had `…3897`; the check after the
  version found one missing and one unknown, and the version rolled back. A generated
  `chk_<table>_<md5>` passes 63 with a table name of 27 characters, `fk_<table>_<column>` with
  long enough names. Both are now brought inside the limit as index names already were
  (`NameValidator::fit()`): the start of the name and the crc32b of the whole of it — 63 bytes on
  PostgreSQL, 64 elsewhere. Names within the limit do not change.
- ⚠️ **A database made by `call db migrate` of 4.x with such a name** has the server-cut one: the
  next snapshot does not see it, `baseline` does not match it until the constraint is renamed by
  hand to the new name (`ALTER TABLE … RENAME CONSTRAINT`).

## [2.0.3] — 2026-12-04

### Added

- **A reinit: the versions of a history become one** — `SchemaSnapshot::reinit()` plans it,
  `writeReinit()` writes it (`call db snapshot reinit` in the kernel). `V<n+1>_reinit` holds
  the whole schema, as `init` does, and lists the versions it stands for with their checksums
  (`"replaces"`; a reinit before it lends its own list); the versions and their code go. It is
  built from the history, not the entities, and checked: folded, it must give the history's
  schema back, or nothing is written. Where a database is:
  - **applied every version it lists**, from its own first to the last, with those files: the
    reinit is recorded `checkpoint` — a new state — once the database is checked against its
    schema; nothing runs, no row moves;
  - **empty**, or **tables without a history**: created from it, or matched against it, as
    from any version;
  - **behind it** (a version it lists not applied here), one that applied a listed version
    with other files, one where a listed version failed: refused before anything runs, by
    `migrate`, `migrate --dry` and `status` alike — the versions it lacks are gone; it is
    brought to the last one with a release before the reinit first.

  The rows of the replaced versions stay in the history. A folder where a reinit is not the
  first version, or whose `replaces` does not add up, is refused when it is read.
  `SchemaMigrator::status()` says which reinit a run would take as a checkpoint
  (`checkpoint`).

## [2.0.2] — 2026-12-02

### Fixed

- **A version of code only was recorded as baseline without running its code.** A database
  with the history's tables and no history (made by 4.x, restored from a dump without the
  history) is recorded `baseline` up to the latest version it matches. A version of code only
  (`call db snapshot custom <name>` with no entity change) changes no table, so the tables
  matched it as well as the version before it: it was recorded, its `after()` never run — the
  index it makes not there, the rows it moves not moved, and nothing said. Such versions at the
  end of the match are now applied, their code run, as on a database with a history. Histories
  already recorded are not touched.

### Added

- **A version with code the baseline records without running it is said** — a version with an
  entity change and code (`"by": "code"`: a column filled, a type narrowed) the tables already
  have, or a version of code only the schema moved on after: the tables prove the schema, not
  what the code did to the rows. `SchemaMigrator::baselineMatch()` returns them in `warnings`;
  `migrate` logs each as a warning.

## [2.0.1] — 2026-11-30

### Fixed

- **PostgreSQL: a fresh database could not be migrated with the config's schema**
  (`$this->schema = 'subscription'`). The history table is made first, in that schema, which
  the versions make only after it — "schema subscription does not exist"; and a schema made by
  hand failed the next step, the versions' `CREATE SCHEMA` — "already exists". The history now
  makes its schema when it is not there; a fresh database makes only the schemas and extensions
  it does not have, and a version's schema is `CREATE SCHEMA IF NOT EXISTS`.
- **PostgreSQL: a foreign key without a schema pointed at `public`.** A repository puts its
  table in the config's schema — `users` is `subscription.users` — but `#[ForeignKey('users',
  'id')]` was written `REFERENCES users(id)`, which the server looks for by its search_path: "relation
  users does not exist", the version rolled back. `snapshot` now writes the full name of the one
  table of the entities so named (`REFERENCES subscription.users(id)`); a key to a name the
  entities have in two schemas is refused — name the schema. Left as written: a name with its
  schema (`'internal_service.users'`), a table in `public` (as every key recorded before), a
  table of no entity, MySQL / MariaDB (`migrate` gives such a name the connection's database).
  Versions already recorded do not change.

- **MySQL: an index the server refuses stopped a version midway.** MySQL keys no TEXT / BLOB
  without a prefix length (error 1170), no JSON column (3152), no key over 3072 bytes (1071 — a
  `VARCHAR(1000)` in utf8mb4): the version's table was made, its index failed, and the version,
  recorded `failed`, failed the same way at every run. `SchemaMigrator` now knows the
  server and refuses such a version before any of it runs — `status()` lists it in `problems`,
  so `call db migrate --dry` says `WOULD FAIL`. MariaDB builds these indexes (by a prefix of the
  value, a unique one by a hash) and is not refused. `snapshot` has no connection and cannot tell
  the two apart: it records the version and says so in a notice. The check is
  `SchemaCheck::mysqlKey()`.

### Changed

- **The first version is named `init`** — `V001_init.json` — when no name is given: it is the
  whole schema, and a name from its changes said only the first tables of it
  (`V001_create_users_create_orders`). The next versions are named from their changes, as
  before; `--name` names any of them.
- **The 2.0.0 entry of the new HASH / GIN / GiST index names** moved from *Fixed* to *Changed*,
  marked ⚠️: a database of 4.x has them under the old name — `baseline` does not recognise it
  until the index is renamed.

## [2.0.0] — 2026-11-24

### Added

- **Schema versions — a database's schema follows the entities, version by version.** The entities
  stay the only description of the schema; `Schema\SchemaSnapshot` freezes what changed since the
  last version into `ppa/<Config>/V<nnn>_<name>.json` (`V001`, `V002`… — the next one is the last
  number + 1, so the files sort as they apply) — only that version's changes — and
  `Schema\SchemaMigrator` brings a database to the last version: a fresh database is created from
  the last version's model at once, a database made before there was a history gets a baseline
  (the latest version it matches — `SchemaMigrator::baselineMatch()` says which without writing), any other gets the versions it lacks, each in a transaction of
  its own, its steps checked against the live database first (nothing is created to find out it
  exists — no "already exists" errors in the server's log), then the database checked against the
  version's model. Columns are added, renamed, changed (a widening — a longer VARCHAR, a wider
  integer or DECIMAL — by itself), dropped; indexes and constraints follow. It never guesses: a
  rename needs `#[RenamedFrom('old')]` on the property, a dropped column or table `--drop`, a
  column gone from the entity may be kept in the database (`--keep`), a NOT NULL column without a
  default is refused for a table with rows.
- **`VersionCode` — the code of a version** (`#[SchemaVersion('V007')]`, in `custom/` of the folder — the written files apart from the generated ones —
  in the namespace of its config, so a version of the same name in two databases loads in one process): `before()`
  on the old schema, `after()` on the new one and for what the kernel does not change itself
  (`"by": "code"`: a type narrowed, a primary key, a SQLite table rebuild). A version may be code
  only — data moved, no schema change. Not run on a fresh database: it has no rows to change.
- **`winter_ppa_schema_history`** in the database itself (in the config's schema on PostgreSQL),
  one history per owner — `(owner, version)`, the owner being the config's class name — so two
  configs or an application and a package share a database without their V001s meeting:
  version, name, checksum of its files, code, state, when, how long, by which database user, and a
  copy of the JSON it applied. A version edited after it was applied, a version whose files are
  gone, a version older than the last applied one — refused before anything runs.
- **A schema lock** — PostgreSQL advisory lock, MySQL/MariaDB `GET_LOCK` — so two instances
  starting at once migrate once.
- **`Schema\SchemaInspector`** — reads tables, columns, primary keys, indexes and constraints from
  a live database (PostgreSQL, MySQL, MariaDB, SQLite), leaving out what the server adds itself
  (MySQL's index for a foreign key, MariaDB's CHECK on a JSON column).
- **`RenamedFromCleaner`** — removes a `#[RenamedFrom]` the history has recorded, token by token.
- Tested on PostgreSQL 16, MariaDB 10.11, MySQL 8.0 and SQLite 3.54: `PPA_PG`, `PPA_MARIA`,
  `PPA_MYSQL` (`host:port:database:user:password`) enable the live scenarios, SQLite always runs.

- **Schemas and extensions in the versions.** A table in a PostgreSQL schema of its own (`shop.orders`)
  and an `#[Extension]` of the config are recorded by the snapshot (`createSchema`, `createExtension`,
  first in their version) and made first on a fresh database; one already there is not made again.
  Never dropped by a snapshot: an extension no longer declared is said and stays.
- **`Schema\SchemaCheck` — what a server would not build as declared, said before anything runs**:
  `call db snapshot` records nothing with an error, `call db sql` says it, `call db migrate` of 4.x
  creates nothing for that database. Not the mapping: an index made long ago never stops a start.
  Errors: GIN / GiST on MySQL / MariaDB; a partial unique index there (without its WHERE it would be
  unique over every row); a unique index of another method than B-tree; HASH of several columns on
  PostgreSQL; GIN / GiST on a plain column without its operator class or `btree_gin` / `btree_gist`;
  an operator class without its extension (`gin_trgm_ops` → `pg_trgm`); two indexes of one name.
  Notices: what a server leaves out and only costs speed or size.
- **`#[Index(include: [...])]` / `#[Unique(include: [...])]`** — PostgreSQL's covering index
  (`INCLUDE`); left out elsewhere, with a notice.

- **A table renamed — `#[RenamedFrom('old')]` on the entity class** (`'public.orders'` moves it to
  another schema too): one `renameTable` change, first in its version, the rows kept. What is named
  after the table is renamed with it, as a fresh database names it — its indexes and constraints
  (paired by their definition; renamed where the server can: indexes on PostgreSQL and MySQL,
  constraints on PostgreSQL, the rest remade), and on PostgreSQL the primary key, the sequences of
  its identities and the NOT NULL constraints of 18. Foreign keys of other tables pointing at it
  follow it, as the server does. Without the attribute a table renamed is refused, as before — a
  `--drop` would lose its rows. A foreign key the entities still declare on the old name
  (`#[ForeignKey('clients', …)]`) is refused by the snapshot, with the new name to give it — a
  `#[ForeignRepo]` follows by itself. `snapshot clean` removes the attribute once recorded. SQLite renames, moves to
  no schema, and remakes its indexes.
  On MySQL / MariaDB the rename and its indexes are one `ALTER TABLE … RENAME TO …, RENAME INDEX …`:
  a version stopped there finds it whole, not a table renamed with its indexes of the old name.
- **`migrate(lockTimeout: 0)` waits as long as another instance migrates** — the lock dies with its
  holder's connection, so it is never left behind. The wait is said at once and every 30 s
  (`still waiting for the schema lock — 2m30s`); `SchemaHistory::lock()` takes the seconds between
  (`every:`) and tells its `waiting` callback the seconds waited. The default stays 300 s.
- **A version stopped midway on MySQL / MariaDB** (the process killed — a restart, a liveness
  probe) is said when it runs again: `V012_x was stopped midway the last time — it runs again, its
  done steps skipped and its code run again`. Its code must bear a second run there.
- **`--drop=extension:<name>`** — an extension no longer declared is dropped (`dropExtension`, last in
  its version, without CASCADE); without it, it stays and the snapshot says how to drop it.
- **`GENERATED BY DEFAULT` ↔ `ALWAYS` by the kernel** — `#[Id(always: true)]` turned on or off was
  left to a custom version's code; it changes no row, and PostgreSQL does it with `SET GENERATED`.
- **`snapshot` refuses what MySQL / MariaDB would make otherwise than declared**: `ON UPDATE` /
  `ON DELETE SET DEFAULT` (InnoDB makes the key without it, silently).
- **SQLite: a table is rebuilt for what ALTER TABLE cannot do** — a column changed, a check or a
  foreign key added or dropped, the primary key changed. A plain snapshot records it as on any
  server; at migrate the table is made anew from the version's model (the procedure SQLite
  documents: new table, rows copied, old dropped, new renamed, indexes), with foreign keys off
  around the version and `PRAGMA foreign_key_check` before it commits. Before, the snapshot asked
  for a custom version whose code rebuilt the table by hand.
- ⚠️ **SQLite: ids are `INTEGER PRIMARY KEY AUTOINCREMENT`** — the id of a deleted last row is not
  given again, as on every other server. A table made by `call db migrate` of 4.x keeps its ids
  as they were (its baseline is taken as it is). An auto-incremented id in a key of two columns is
  refused at the snapshot: SQLite counts it only as the whole key.
- **`snapshot` refuses a table or a column named by a word of the server** — ppa writes names
  unquoted, and the server refused the statement at migrate, after the version was written:
  `CREATE TABLE groups` on MySQL 8. The words are the servers' own (MySQL 8.4 / 9.7, MariaDB 11.8,
  PostgreSQL 18), `ReservedWords`; `mysql` is MySQL's and MariaDB's together.
- **`snapshot` refuses an index of a column the entity has not** — a column renamed, its index
  in another property still naming the old one: a live database renamed it along, a fresh one
  failed on `Key column … doesn't exist`.

### Changed

- ⚠️ **Requires `flytachi/winter-cdo` ^4.2** — its SQLite connection checks foreign keys
  (`PRAGMA foreign_keys = ON`): what the entities declare as a key holds on SQLite too, and the
  migrator's table rebuilds keep every row pointing at one.
- ⚠️ **An index of another method than B-tree has it in its name** — `orders_note_gin_idx`,
  `users_email_hash_idx` — so a column may have a B-tree and a GIN index side by side: both were
  `<table>_<column>_idx`, the second failed with "already exists" and the schema model kept one.
  B-tree and unique names are as they were. **An existing HASH / GIN / GiST index gets a new
  name**: the next snapshot records it dropped and made again; `call db migrate` of 4.x makes the
  new one beside the old — drop the old by hand.

### Fixed

- **MySQL / MariaDB: a foreign key from a table of another database to one of the connection's**
  (`shop.payments` → `orders`) was refused by the server (errno 150): the name without a database
  was looked for in `shop`. It gets the connection's database at migrate.
- **MySQL / MariaDB: an index the server made for a foreign key stayed when the key was dropped**
  — an upgraded database kept `fk_users_group_id`, one created fresh never had it. Dropped with its
  key, unless an entity declares an index of that name (kept, too, while another key needs it).
- **`#[RenamedFrom('audit_log')]` on a table moved into a schema** looked for `audit_log` in that
  schema only. A bare name is still the table's schema first; when that had none of it, the table
  of no schema — what MySQL has no other name for.
- **MariaDB: `YEAR` was a difference** (`year(4)` as the server says it).
- **MySQL: a default on TEXT, BLOB or JSON was refused** (error 1101 — `#[DefaultVal("''")]` on a
  `#[Text]`). It is written as an expression there, `DEFAULT ('')` (8.0.13 on; MariaDB takes both);
  the snapshot keeps it as declared.

- **`snapshot clean` left a `#[RenamedFrom]` that another attribute with arguments followed**
  (`#[RenamedFrom('x')]` above `#[Varchar(32)]`, or above `#[Check(…)]` on a class): it took the
  neighbour's `(` for the end of the search. It skips the other attributes now.
- **A `#[RenamedFrom]` written without its `use` was not seen** — PHP takes it for a class of the
  file's namespace and says nothing; a `snapshot clean` removes the `use` with the last one, so the
  next is easily written without it. The snapshot says so now, with the `use` to add.
- **SQLite: a CHECK added to a table that exists was `ALTER TABLE … ADD CONSTRAINT`** — new to
  SQLite (3.54 has it; 3.40–3.46, what PHP ships on most servers and CI runners, says "syntax
  error"). A version is recorded once and applied by any SQLite, so the table is rebuilt instead
  (see Added); a table the version creates still gets it inside its CREATE TABLE. And the check after a version now compares SQLite's
  constraints too (by name, from its CREATE TABLE): a rebuild that forgot one fails the version.
- **PostgreSQL 18: a renamed column kept its NOT NULL constraint's old name** — 18 keeps NOT NULL as
  a constraint named after the column (`orders_user_id_not_null`) and does not rename it with the
  column, so an upgraded database and a fresh one differed. The rename now renames it too, when it
  is there; on 16 and before there is none and the step does nothing.
- **A PostgreSQL array column (`#[Type('TEXT[]')]`) failed the check after its version**: the
  server names it `_text`, the model `TEXT[]` — "expected text[], found _text". One spelling now.
- **The same version code met twice in a process was a fatal "cannot redeclare class"** — a
  history in another folder (a release beside the old one), or a class an autoloader loaded
  first. The same code is the class already there; other code under a name already taken is
  said, with what to do.
- **MySQL / MariaDB: `method:` wrote invalid SQL** (`ON t USING HASH (c)`, a syntax error) — and
  with the right one InnoDB builds a B-tree all the same. The index is now a B-tree, said by a
  notice; GIN / GiST are refused. An operator class, written into the column list (a syntax error
  on MySQL, MariaDB and SQLite), is left out there.
- **MySQL / MariaDB: `where:` was dropped without a word** — a partial unique index became unique
  over every row. A plain one is built whole with a notice, a unique one refused.
- **`#[Unique(method: …)]` was turned into a B-tree without a word** — now the method reaches the
  check, which refuses anything but B-tree.
- **`#[CheckEnum(name: …)]` was ignored**: the constraint got a hashed name. It gets the name.
- **`CREATE SCHEMA public`** — the always-there schema was created again by `call db migrate` of
  4.x, an "already exists" error in the server's log at every run. Not created; any other with
  `IF NOT EXISTS`.

### Limits of schema versions

**On MySQL and MariaDB a version is not atomic.** Their schema changes commit at once: a
version that fails half-way is recorded `failed`, and runs again from its start next time — its
done steps are skipped, its code must be safe to repeat.

**On SQLite** a table ALTER TABLE cannot change is rebuilt — its triggers and views, which ppa
does not know, are not made again.

## [1.3.0] — 2026-11-21

### Added

- **`PpaConnectionPool::releaseCurrent()` — a coroutine gives its connection back when it is
  done with the database, not only when it ends.** A coroutine kept the connection of its
  first query until it finished: right for a request, wrong for one that lives on long after
  its last query. A Server-Sent Events stream whose middleware read the session held a pooled
  connection for as long as the tab stayed open, and a few open tabs emptied the pool for
  every other request of the worker. Now the connections are returned at once and the next
  query in the coroutine borrows again; the defer that would have returned them does nothing.
  A connection inside a transaction is kept, with a warning: given back, it would hand the
  transaction to the next borrower or roll back writes still meant to be committed. Outside a
  coroutine it does nothing. The kernel calls it when a stream starts (winter-kernel 4.7.1).

### Changed

- Requires **winter-cpool `^1.3`** — a liveness probe that does not answer (a socket dropped
  in silence) is no longer waited for — and **winter-cdo `^4.1`** — PostgreSQL connections
  carry `tcp_user_timeout`, so a query on such a socket fails in 10 s instead of hanging for
  minutes, and a worker's stop no longer waits for it.

## [1.2.1] — 2026-10-08

### Removed

**`#[TextArray]`.** On PostgreSQL it declared a `TEXT[]` column that ppa could not use: a PHP
array is bound as JSON (`["a","b"]`), which `TEXT[]` rejects as a malformed array literal, and
a read hands back `{a,b}` as a string an `array` property cannot take. Elsewhere it was a JSON
column under another name. It has not been used in practice; use `#[Json]` for an array.

### Fixed

**A failed query no longer stays on the repository.** The builder was reset only after a
successful execute. A read that failed — the database briefly unavailable, an SQL error — or
an exception while building (`limit(0)`, a second `from()`, joining a repository without an
alias) left the query in place, and the next call on the repository ran it: a `findAll()`
without conditions read the old `WHERE` and `OFFSET` and silently returned the wrong rows, and
a `findById()` failed on every call, because the old condition's binds were parameters the new
statement did not have. Inside a coroutine this lasted to the end of the request; outside one —
a process, a daemon, the CLI — for the life of the process, since an injected repository is a
singleton. `find()`, `findColumn()`, `findAll()`, `count()` and `exists()` now reset the query
whether they succeed or fail; a builder method that refuses resets it before throwing; and
`Paginator::repo()`, `Paginator::cursor()` and `Wrapper::paginator()` reset the repository they
were given when the page fails — a malformed cursor or `?page=0` comes from a request. Also:
`where()` called again replaced the condition but kept its binds, so `where(a)->where(b)`
failed on execute; the binds go with the condition now, as they do with `cleanCache('where')`.
`limit(10)` after `limit(10, 20)` kept the offset; it starts from the top now. A subquery passed to
`join*()`, `from()`, `with()` or `union()` had its binds taken before its SQL was built, so one
that failed to build left them on the outer repository and every later query failed on a
parameter it did not have; the subquery is built first now, and a failure resets the query.
Verified on PostgreSQL 16, MySQL 8 and SQLite, outside a coroutine and inside one: 34 ways for a
call to fail (reads, writes, building, pagination), each followed by reads and writes on the
same repository. **Behaviour
change:** code that caught a failed read and ran the same repository again, counting on the
conditions still being there, must build the query again.

**Column defaults survive an apostrophe, and an array default works on SQLite.** A string
default was wrapped in quotes as it was, so `public string $publisher = "O'Reilly"` produced
`DEFAULT 'O'Reilly'` and a syntax error — the same inside a JSON default. An apostrophe is now
doubled (`'O''Reilly'`), the standard escape on every dialect. An array default had a form for
PostgreSQL (`'…'::jsonb`) and MySQL (`('…')`) only; SQLite failed with `UnhandledMatchError`
before any DDL came out — it now gets a plain JSON string literal, and an unsupported dialect
gets an exception that names it. Generated DDL verified by execution on PostgreSQL 16,
MySQL 8 and SQLite.

**`#[UuidPk]` creates its table on MySQL and SQLite.** Every dialect but PostgreSQL got
`DEFAULT UUID()`. MySQL accepts a function as a default only in parentheses, so `CREATE TABLE`
failed with a syntax error (1064); SQLite has no UUID function at all and failed the same way.
Only MariaDB, which takes both forms, worked. MySQL and MariaDB now get `DEFAULT (UUID())`, and
SQLite an expression that builds a version 4 UUID from `randomblob()`; a dialect with no known
way to generate one gets a `LogicException` naming it instead of MySQL's syntax. Verified by
execution on PostgreSQL 16, MySQL 8, MariaDB 10.11 and SQLite.

**No CHECK constraint is lost any more — several per column, and on the entity class.** A
column kept one check: `#[CheckEnum(Status::class), Check("status <> ''")]` emitted only the
last one, so the enum check silently disappeared, and `#[Check]` could not be repeated at all.
`#[Check]` is now repeatable, and every check on a property — `#[Check]` and `#[CheckEnum]`
alike — becomes a constraint of its own. `#[Check]` on the entity class was accepted and
ignored, so a rule over several columns (`end_at > start_at`) never reached the database; it is
now a table-level check. `Column` gains `$checks`; its `checkConstraint` parameter still works
(the check is put first in `$checks`) and the property shows the first check. A second foreign
key on one property (`#[ForeignKey]` next to `#[ForeignRepo]`) replaced the first silently; it
is now refused with a `LogicException` — a column references one table, and both keys would get
the same generated name. `#[CheckEnum]` escaped an apostrophe in a value with a backslash, which
PostgreSQL and SQLite read as a literal backslash and a broken statement; it is now doubled.

**Pagination refuses a page below one and a negative offset.** `Wrapper::paginator()` turned
`page: 0` (or a negative page) into a negative offset; `array_slice()` counts that from the
END, so an in-memory list came back from its tail while the meta reported page 0 with a "next"
of 1. `Paginator::array()` did the same with a negative `offset`, and `Paginator::repo()` only
failed inside the repository's own `limit()`. All three now throw `ValueError` up front —
`Page must be a positive integer (>= 1)` / `Offset must be a non-negative integer (>= 0)` —
the same way they already refused a size below one. A page number taken from a request should
be checked in the controller (`#[RequestParam, Min(1)] int $page`), which answers `422`.

**A joined repository's query is no longer dropped — and a nameless subquery is refused.**
Whether a repository passed to `join*()` became a subquery depended on how many parts it held
(more than one), with binds counting as a part. So on a repository without an alias a WHERE
without parameters (`Qb::isNull('deleted_at')`), a `select()` or a `limit()` was a single part
and **silently dropped** — the join read the bare table, soft-deleted rows included — while a
WHERE with a parameter became a subquery with no alias, which PostgreSQL and MySQL reject. The
choice is now made on what the repository holds: no query of its own → its table; a query →
an aliased subquery with its binds. A query without an alias throws `RepositoryException`
before anything reaches the database: the `ON` condition refers to an alias only the caller
knows. **Behaviour change:** code that joined such a repository without an alias — which
either failed on PostgreSQL/MySQL or lost its condition — now gets the exception; name the
repository with `instance('o')` or `->as('o')`. Also: a bare repository without an alias no
longer renders a double space before `ON`.

**`clone` of a repository keeps its query under Swoole.** Inside a coroutine the query state
(`where()`, joins, alias, `select()`…) lives in a per-coroutine map keyed by the repository,
not in its properties — so PHP's `clone` copied nothing and the clone came out empty. `clone
$base` of a repository filtered by user read every row of the table, silently and only under
Swoole: outside a coroutine (tests, CLI) the properties were copied and the filter held. The
map is now keyed by a private per-repository key, and `__clone()` gives the clone a key of its
own and a copy of the original's state, so a clone is the same query in every runtime and
independent of its original from then on. `Paginator::repo()`'s advice to clone a repository
before reusing it is now safe. A subclass that defines `__clone()` must call
`parent::__clone()`.

**`count()` counts the rows the query matches, whatever it is built of.** It used to replace
the SELECT list with `COUNT(…)`, keep every other part and read the first row. With
`groupBy()` that was the size of the first group, not the number of groups; with
`limit(2, 2)` the single count row was skipped by the OFFSET (0); a custom `select('a, b')`
became `COUNT(a, b)` and failed; a union counted its first part only; and on PostgreSQL an
`orderBy()` next to `COUNT(*)` failed outright. Now ORDER BY, LIMIT, OFFSET and FOR never take
part — a paged query counts its total — and a plain filter keeps the same direct SQL as before
(`SELECT COUNT(*) FROM users WHERE …`). A query with its own select, GROUP BY, HAVING or a
union is counted as a subquery, `SELECT COUNT(*) FROM (…) AS tmp`, as `Paginator::repo()`
already did; without a select of its own the inner query selects a constant, so a GROUP BY
over entity columns stays valid on PostgreSQL and strict MySQL. Verified on PostgreSQL 16,
MySQL 8 and SQLite.

### Documentation

The README, the internal `docs/` and the framework's PPA pages were audited against the code
and corrected: failing examples (`upsert()`/`upsertBatch()` with a plain `updateColumns`
list, `insertBatch()` given an array of rows, `select()` given an array), signatures and
return values (`getSql()`, `binding()`, `findById()` / `mapIdentifierColumnName()`,
`*OrThrow` → `EntityException`), per-dialect column types with a SQLite column, the real
limits of migration idempotency, and the fork, pool and telemetry behaviour of 1.2.0.

## [1.2.0] — 2026-10-08

### Fixed

**A lost connection is no longer reported as an open transaction.** pdo_pgsql answers
`inTransaction()` with `true` for a connection whose last query failed because the connection
died (its status is "unknown"). The 1.1.4 return-time reset therefore logged a dead connection
as "returned to the pool with an open transaction" before its rollback failed. It now rolls back
first: a rollback that goes through was a real transaction (ERROR, as before); one that fails is
a lost connection — a WARNING, and the connection is retired. Verified on PostgreSQL 16.

### Added

**`PpaConnectionPool::closeBeforeFork()` — a fork no longer costs the parent its session.**
A forked child gets a copy of every PDO the parent holds, socket included, and cannot let go
of it quietly: when the child drops the copy — in `reset()`, or simply by exiting — the driver
tells the server to close the session (Terminate on PostgreSQL, COM_QUIT on MySQL) over the
socket it shares with the parent. The parent's next query failed with "server closed the
connection unexpectedly" / "MySQL server has gone away". Reproduced on PostgreSQL 16 and
MariaDB 11, with a child that never touched the database as much as with one that did.
`closeBeforeFork()` is called in the parent right before `pcntl_fork()`: it closes the
non-coroutine connections so the child inherits nothing, and both sides reopen lazily. A
connection inside a transaction makes it throw `PpaPoolException` instead — closing would roll
the owner's work back, and keeping it would share the session. Only a connection that still
answers counts: a dead one (which pdo_pgsql also reports as in a transaction) is just closed. The Winter kernel calls it
before every fork it makes. The `reset()` docblock no longer claims that forgetting an
inherited connection leaves the parent's session alone.

**Pool telemetry from processes and daemon workers.** A pool lives in one process, and a web
worker is not the only process that has one: a managed process and every daemon worker keep a
pool of their own. Until now only web workers published, so `call db pool` showed nothing of
them — not even when a process's pool was the one saturated. Each source now publishes under a
kind and a name:

- `PoolTelemetry::enable(int|string $source, string $kind = PoolTelemetry::KIND_WEB)` —
  `KIND_WEB` (worker id), `KIND_PROCESS` (class), `KIND_DAEMON` (daemon and slot). The old
  `enable($workerId)` call is unchanged and still means a web worker.
- Records carry `kind` and `pid`. A web worker keeps its `worker.N` key; a process or a
  daemon worker is stored as `{kind}.{source}`, flattened to one file name. A record from an
  older writer reads as a web worker.
- `snapshot()` orders web workers first, then processes, then daemon workers.
- `aggregate(string|array|null $kinds = null)` — one kind, a list, or every source; the last
  is the number of connections the whole application holds open.
- `stop()` takes no argument any more (the process knows what it published as); the old
  `stop($workerId)` call still works.

The framework enables it for processes and daemon workers and stops the publisher when their
body is done — a repeating timer left behind would keep the process from ending.

## [1.1.4] — 2026-10-07

### Fixed

**A transaction left open no longer leaks into the next request.** A request that called
`beginTransaction()` and never reached `commit()`/`rollBack()` — an exception, an early
return, a request timeout — returned its connection to the pool with the transaction still
open. Every later borrower inherited it: plain writes went into that transaction and were
discarded with it while the request answered 200, and correct code failed on
`beginTransaction()` with "There is already an active transaction". Under FPM this could not
happen — the connection died with the request and the driver rolled back on close.
Reproduced against the real pool and SQLite before the fix.

`CdoConnectionFactory` now implements `ResettableConnectionFactory`: on return it rolls back an
open transaction and logs **ERROR** naming the config and the coroutine; a connection that
cannot be rolled back is retired. Rollback, not commit — committing would publish work its
author never finished. ERROR, not CRITICAL/ALERT — the pool heals itself; what is broken is
one code path in the application. The clean case costs no round trip (`inTransaction()` is
the driver's own state).

Not covered: the non-coroutine path (`SingleConnection` in FPM/CLI/plain processes) has no
return point to reset at.

Requires `flytachi/winter-cpool` `^1.2` (the constraint is raised accordingly).

## [1.1.3] — 2026-09-22

### Changed

**Pool housekeeping is on by default.** `PpaPoolTrait` now answers `keepaliveTime` with
`120.0` (was `0.0`) and `idleTimeout` with `600.0` (was `0.0`); `minimumIdle` stays `0`, and
`poolMaxConnections` / `poolWaitTimeout` are untouched. A config that declares the property
itself is unaffected — the trait only supplies what was not set.

Why it matters here: a pool lives in one worker's memory and is only ever examined when
someone borrows from it, so an application between bursts held its sockets indefinitely and
never noticed the server (or a firewall) dropping them. The first request back paid for that
discovery — probing every dead connection and reopening — and, before the matching
`winter-cpool` fix, failed outright once four or more had died. With these defaults the
background sweep pings idle connections every two minutes and releases them after ten, so
neither the database nor the request is left holding the problem.

The numbers are HikariCP's and keep its ordering, `keepaliveTime < idleTimeout < maxLifetime`.
`minimumIdle` deliberately stays lazy: a warm floor multiplies by `worker_num` here, where
HikariCP's lives once per JVM.

Requires a `flytachi/winter-cpool` carrying the deadline-bounded `borrow()`; older versions
honour these values but still count dead connections against a fixed retry budget.

### Fixed

**Per-coroutine repository state is keyed by the repository object, not by `spl_object_id()`.**
Under Swoole, `RepositoryCore::state()` stored each repository's `sqlParts` and
`entityClassName` in the coroutine context under `'__rp_' . spl_object_id($this)`. PHP hands
that id back out the moment an object is freed, and repositories are overwhelmingly
short-lived temporaries — `Repo::instance('c')` passed straight into `joinLeft()` is dropped
as soon as the join string is built, while its state stayed behind in the context. The next
repository to land on the recycled slot inherited it: a foreign alias, SELECT, WHERE, JOIN,
LIMIT and entity class, with only `FROM` still coming from its own class. The state now lives
in a `WeakMap` held in the coroutine context and keyed by the object itself, so identity is
never recycled and each state is released as soon as its repository is collected — which also
ends the slow growth of the context over the life of a request.

Symptom this fixes, from a real application:

```
SELECT c.id, c.name, c.is_delete FROM dev2.conduct_warehouse_staffs c WHERE staff_id = :iqb0
```

— the right table, another repository's alias and columns. Affected the Swoole coroutine path
only; the FPM path stores state on the object and was never involved. Public behaviour is
unchanged: per-coroutine isolation, `cleanCache($part)` and the full `cleanCache()` reset all
work as documented.

## [1.1.0] — 2026-08-19

### Added

**Pagination** — `Pagination\Paginator` with three ways to cut a result into pages:
`repo()` and `array()` by offset, `cursor()` by a stable key. `Pagination\Wrapper`
re-shapes a page into the page-centric envelope (`current`, `pages`, `previous`, `next`)
that a numbered UI expects. Cursors travel as opaque tokens (`CursorKey`, `CursorToken`),
and a malformed one raises `InvalidCursorException` rather than silently paging from the
start.

It arrives from `flytachi/winter-kernel`, where it lived as `Kernel\Unit\*`. The move is
not administrative: a cursor becomes a `WHERE` and an `ORDER BY`, and a page count needs a
`COUNT` — pagination assembles SQL, so it belongs where the rest of the SQL is.

`Wrapper::paginator()` over an **array** opens no connection, so an in-memory list can be
paginated without a database at all.

### Migration from the kernel

| Was | Now |
| --- | --- |
| `Flytachi\Winter\Kernel\Unit\Wrapper` | `Flytachi\Winter\Ppa\Pagination\Wrapper` |
| `Flytachi\Winter\Kernel\Unit\Pagination\…` | `Flytachi\Winter\Ppa\Pagination\…` |

Requires `flytachi/winter-kernel` 5.0 or newer, which no longer ships these classes.

## [1.0.0] — 2026-08-19

First release as a standalone package. The code is not new: it was the `Ppa` layer of
`flytachi/winter-kernel`, extracted so an application that needs no database does not carry
an ORM, a connection pool and a migration engine it never loads.

### Added

**Repositories** — `RepositoryCore` assembles queries (`where`, `and/or/xorWhere`, the
five `join*`, `with`, `withRecursive`, `union*`, `select`, `from`, `groupBy`, `having`,
`orderBy`, `limit`), `RepositoryViewTrait` reads (`find*`, `count`, `exists`, `rawFetch`,
the `*OrThrow` variants), `RepositoryCrudTrait` writes (`insert`, `insertBatch`, `update`,
`delete`, `upsert`, `upsertBatch`). Four stereotypes: `Repository`, `RepositoryCrud`,
`RepositoryView`, `CteRepo`.

**Entity mapping** — 37 attributes across six contracts (type, sub-type, index, constraint,
additive, hybrid), rendered per dialect for PostgreSQL, MySQL/MariaDB and SQLite, turning
entity classes into a `Declaration` of tables.

**Connection pool** — `PpaConnectionPool` over `flytachi/winter-cpool`: one pool per config
class, a coroutine lease returned by `defer`, a `SingleConnection` path without Swoole,
`ConnectionLoss` classification with a probe for the undecided case, and `PoolTelemetry`
for per-worker statistics.

### Changed from the in-kernel version

**The package no longer reaches for a framework.** Three things it used to fetch are now
installed from outside, each defaulting to inert:

| What | Was | Now |
| --- | --- | --- |
| Logger | `LoggerFactory::getLogger('PPA')` | `PpaConnectionPool::setLogger()`, silent by default |
| Request timezone | `Timezone::current()` | `PpaConnectionPool::setTimezoneProvider()`, no `SET TIMEZONE` by default |
| Telemetry storage | `Kernel::runnable()` | `PoolTelemetry::setStoreProvider()`, nothing published by default |

The Winter kernel installs all three at boot, so applications on the framework see no
change in behaviour.

**Namespace** — `Flytachi\Winter\Kernel\Ppa\…` became `Flytachi\Winter\Ppa\…`.

**Scanning was split off.** `PPAMapping` here maps reflections to a `Declaration`
(`configsFrom()`, `declarationFrom()`); finding the project's classes stays in the kernel,
which keeps its own `PPAMapping` with the same `scanningConfigs()` / `scanningDeclaration()`
signatures. Console commands and applications calling those need no edit.

**The connection pool mechanics** moved to `flytachi/winter-cpool`, where they are shared
with `flytachi/winter-redis`.

[Unreleased]: https://github.com/flytachi/winter-ppa/compare/v2.0.5...HEAD
[2.0.5]: https://github.com/flytachi/winter-ppa/compare/v2.0.4...v2.0.5
[2.0.4]: https://github.com/flytachi/winter-ppa/compare/v2.0.3...v2.0.4
[2.0.3]: https://github.com/flytachi/winter-ppa/compare/v2.0.2...v2.0.3
[2.0.2]: https://github.com/flytachi/winter-ppa/compare/v2.0.1...v2.0.2
[2.0.1]: https://github.com/flytachi/winter-ppa/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/flytachi/winter-ppa/compare/v1.3.0...v2.0.0
[1.3.0]: https://github.com/flytachi/winter-ppa/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/flytachi/winter-ppa/releases/tag/v1.2.1
[1.2.0]: https://github.com/flytachi/winter-ppa/releases/tag/v1.2.0
[1.1.4]: https://github.com/flytachi/winter-ppa/releases/tag/v1.1.4
[1.1.3]: https://github.com/flytachi/winter-ppa/releases/tag/v1.1.3
[1.1.0]: https://github.com/flytachi/winter-ppa/releases/tag/v1.1.0
[1.0.0]: https://github.com/flytachi/winter-ppa/releases/tag/v1.0.0
