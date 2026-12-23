# ORM API and Architecture

The SymPress ORM package provides Doctrine-inspired persistence primitives for WordPress projects while keeping `wpdb` as the database runtime. It is intentionally small: mapping, metadata, repositories, query building, schema SQL, unit of work, lifecycle events, and cache hooks live in this package; WordPress connection behavior stays delegated to `wpdb`.

## Design Goals

- Use PHP attributes for entity mapping.
- Generate WordPress-compatible SQL with table prefixes, `wpdb::prepare()` placeholders, and MySQL-oriented schema statements.
- Keep writes explicit and transactional through `EntityManager::flush()`.
- Avoid raw column and identifier fragments in repository and query-builder APIs where mapped field names can be used.
- Keep schema updates non-destructive by default.
- Require SymPress Kernel for the package bundle and expose an optional SymPress Migration bridge.

## Main Components

### EntityManager

`SymPress\Orm\EntityManager` is the primary application API. It owns the unit of work, metadata access, repositories, query creation, events, and optional second-level cache. Database connection normalization is delegated to `Dbal\ConnectionProvider`, while custom DQL functions and SQL output walkers are kept in `Query\DqlExtensionRegistry`.

Typical usage:

```php
$metadataFactory = new MetadataFactory();
$registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
$entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), $wpdb);

$log = new EmailLog('log-1', new DateTimeImmutable(), 'queued');
$entityManager->persist($log);
$entityManager->flush();
```

When no `wpdb` instance is passed, the ORM resolves the global `$wpdb` lazily through `ConnectionProvider` and `WpdbConnection`.

`SymPress\Orm\EntityManagerInterface` is the type for consumers, decorators and test doubles; `EntityManager` implements it, and the container aliases the interface to the public `EntityManager` service. The interface holds the application API: metadata, repositories, `find()`, `persist()`, `remove()`, `flush()`, the identity-map and state methods, `refresh()`, `getReference()`, `lock()`, `transactional()`, the unit of work and event manager, query creation, DQL functions, output walkers and second-level cache eviction. Plumbing that only the ORM's own classes call stays on `EntityManager`: `registerManaged()`, `tablePrefix()`, `tableName()`, `quoteIdentifier()`, `parameterPlaceholder()`, `compileDqlFunctions()`, `applyOutputWalkers()`, `getIdentifierValue()`, `loadAssociationCollection()`, `countAssociationCollection()` and `getConnection()`. The ORM classes that call this plumbing (`Repository`, `QueryBuilder`, `Query`, `EntityHydrator`, `DqlCompiler`, `UnitOfWork`, collections) therefore take the concrete type. The plumbing methods are marked `@internal`. Event args declare the interface in `getEntityManager()`; the object is the `EntityManager`.

### UnitOfWork

`UnitOfWork` tracks entity state, identity-map entries, original data, scheduled insertions, explicit updates, removals, and collection snapshots. `flush()` is the only point where scheduled writes are pushed to the database.

`persist()` of an unmanaged object reads the row of its identifier. Without a row the object is scheduled for insertion. With a row, `EntityHydrator::rowData()` turns it into the original data that `find()` would record for it (each value through `fromDatabase()` and back through `toDatabase()`, a foreign key through the referenced column of its target), except that a version column keeps the version the object carries, so a stale object fails the optimistic lock check. `flush()` then updates the columns that differ, with the usual update events; `prePersist` is reserved for new rows. Under `DEFERRED_EXPLICIT` change tracking this `persist()` is the explicit request when the object differs from its row. A row whose discriminator belongs to another class of the hierarchy is rejected with a `LogicException`. Before the object is attached, each mapped column, to-one or embeddable property it never initialized takes the row's value (`EntityHydrator::fillUninitialized()`), so it neither overwrites the row with `NULL` nor stays unreadable; uninitialized to-many collections are left alone. `persist()` of an object whose identity is already managed by another instance, including an unloaded reference, throws a `LogicException` before any row is read. When any part of a `persist()` throws, the outermost call detaches every entity that it and its cascade registered, so nothing it scheduled remains.

Flush lifecycle:

1. Start a transaction when no transaction is active.
2. Dispatch `preFlush` and `onFlush`.
3. Compute scheduled updates from dirty managed entities.
4. Insert new entities and mark them managed.
5. Update changed entities.
6. Synchronize owning many-to-many join tables from collection snapshots.
7. Delete removed entities and their owning join rows.
8. Dispatch post events and commit.
9. Roll back and close the entity manager if an exception escapes.

### MetadataFactory and EntityClassRegistry

With `OrmBundle`, the container compiler discovers configured and bundle entity classes, keeps their manager groups, and constructs immutable `ClassMetadata` graphs. The compiled container injects a `CompiledEntityCatalog` into `EntityClassRegistry` and `MetadataFactory`. Warm mapping queries require neither entity-directory discovery/tokenization nor mapping-attribute reflection, and can return metadata without autoloading entity classes. Association targets and inheritance discriminator classes are compiled even when they are outside the root manager class list. Embeddables, mapped superclasses and mapping traits contribute source resources.

Configured path, class and manager parameter aliases (including `%kernel.project_dir%/entities`) are resolved before discovery.

The compiler exports only explicit immutable ORM DTO types plus scalar/array values as ordinary DI definitions. The private Kernel PHP container constructs them with typed constructors; no serialized application objects or `unserialize()` input is used. This is mapping metadata, not cached database rows.

Direct standalone construction without a catalog retains filesystem/attribute discovery. `register()` adds dynamic classes to this registry instance; uncatalogued metadata reflects once on demand. `refreshDiscovery()` explicitly returns an instance to standalone filesystem discovery, preserving manual registrations. `MetadataFactory::refresh($className)` invalidates one cached/compiled mapping for that instance; `refresh()` invalidates all. Already loaded PHP classes cannot acquire new attributes by editing their files: deploy/rebuild in a fresh process for source changes.

Compiler resources include recursive entity directories (additions/removals), entity/parent/embeddable files (mapping contents), missing configured roots (creation), and the normal Kernel configuration resources. Mutable/debug Kernel freshness checks still inspect/hash these resources; eliminating those checks requires explicit immutable deployments. `SYMPRESS_KERNEL_IMMUTABLE_CACHE=1` with a changed-per-release `SYMPRESS_KERNEL_BUILD_ID` allows warm lookup without an entity filesystem walk. Mutating a release without changing that ID violates this policy. No automatic global cache of WordPress activation state is introduced.

### EntityHydrator

`EntityHydrator` converts database rows into entity instances and extracts entity state back into database arrays. It supports constructor hydration, property assignment, embeddeds, enums, date/time values, booleans, JSON-like arrays, and association placeholders.

### Repository

`Repository` provides `find()`, `findAll()`, `findBy()`, `findOneBy()`, `matching()`, `save()`, and `remove()`. Criteria and ordering field names are validated against metadata before they reach SQL generation.

`RepositoryInterface` holds the read methods `find()`, `findAll()`, `findBy()`, `findOneBy()` and `matching()`, and `Repository` implements it. `EntityManagerInterface::getRepository()` returns the interface, typed by entity class for static analysis (`RepositoryInterface<EmailLog>`); `EntityManager::getRepository()` keeps returning `Repository`, so custom repositories extend it as before.

```php
$queued = $entityManager
    ->getRepository(EmailLog::class)
    ->findBy(['status' => 'queued'], ['createdAt' => 'DESC'], limit: 25);
```

### QueryBuilder and DQL Compiler

`QueryBuilder` compiles mapped entity paths into SQL. Parameters are converted into `wpdb` placeholders and are prepared only at execution time, including parameters in `select()` expressions. A literal `%` in an expression is written as is; the compiler escapes it as `%%` for `wpdb::prepare()`. A parameter directly after a `%` or between two string literals is set off by a space, because `prepare()` would leave its placeholder unquoted there.

```php
$query = $entityManager
    ->createQueryBuilder()
    ->select('l')
    ->from(EmailLog::class, 'l')
    ->where('l.status = :status')
    ->orderBy('l.createdAt', 'DESC')
    ->setParameter('status', 'queued')
    ->getQuery();

$logs = $query->getResult();
```

Supported DQL is a focused subset:

- `SELECT ... FROM ...`
- `UPDATE ... SET ... WHERE ...`
- `DELETE FROM ... WHERE ...`
- joins through mapped associations
- `WHERE`, `GROUP BY`, `HAVING`, `ORDER BY`
- named and positional parameters
- array parameters for `IN (...)`
- object parameters: entities bind their identifier, `BackedEnum` its value, `DateTimeInterface` `Y-m-d H:i:s` (format date-only comparisons yourself); other objects throw `InvalidArgumentException`
- integers and booleans that are compared with a mapped field through `=`, `<>`, `!=`, `<=>`, `IN` or `NOT IN` (`e.token = :token`) bind as strings, so `0` never matches arbitrary text in a string column; in any other position, such as `:token = e.token`, `<`, `>` or a function argument, they stay numbers
- `null` parameters bind SQL `NULL`, so `= :value` with `null` matches no row; use `IS NULL`
- custom DQL functions through `EntityManager::registerDqlFunction()`
- output walkers through `EntityManager::addOutputWalker()`

`ORDER BY` accepts mapped field paths only, for example `l.createdAt`. Raw SQL fragments are rejected.

`select()`, `where()`, `having()`, `groupBy()`, join conditions, `Criteria` expressions and DQL strings are SQL expression fragments, not a Doctrine grammar. The internal `Query\LiteralMask` scanner separates code from quoted literals (`'...'`, `"..."`, `` `...` ``, with doubled quotes and backslash escapes); field paths, parameters and DQL functions are rewritten and DQL clauses are split in code only, and literals reach SQL byte for byte (apart from the `%%` escape). Outside literals a `;`, `SELECT` and `TABLE` (subselects), `UNION`, `INTERSECT`, `EXCEPT`, `/*`, `#`, `--` before whitespace, an unterminated literal and unbalanced parentheses throw `InvalidArgumentException`, because they would end the fragment, cut off what the builder appends after it, or close the parentheses the builder wraps it in.

Do not interpolate request values into `where()`, `having()`, join conditions, or DQL strings. Those APIs accept expression snippets so mapped fields can be compiled, but dynamic values are only safe when bound through named or positional parameters. User-controlled sort choices should be mapped through an allow-list before calling `orderBy()` or `addOrderBy()`.

### SchemaTool

`SchemaTool` produces deterministic SQL for create, update, drop, validation, and schema hashes. It is used directly by console commands and by the migration bridge.

```php
$tool = new SchemaTool($metadataFactory, $registry, new SchemaSqlGenerator(), $wpdb);

$createSql = $tool->getCreateSchemaSql();
$updateSql = $tool->getUpdateSchemaSql();
$destructiveUpdateSql = $tool->getUpdateSchemaSql(allowDestructiveUpdates: true);
```

Update SQL creates missing tables, adds missing columns, modifies changed columns, and adds missing indexes. Dropping unknown columns and indexes is opt-in through `allowDestructiveUpdates`.

Join tables use the referenced column metadata from the source and target entities, so numeric identifiers produce numeric join columns instead of generic strings.

## Mapping API

Common mapping attributes live in `SymPress\Orm\Mapping`.

```php
#[Entity(table: 'sympress_mailer_logs')]
#[Index(name: 'status_created', columns: ['status', 'createdAt'])]
final readonly class EmailLog
{
    public function __construct(
        #[Id]
        #[Column(type: 'string', length: 32)]
        public string $id,
        #[Column(type: 'datetime')]
        public DateTimeImmutable $createdAt,
        #[Column(type: 'string', length: 20)]
        public string $status,
        #[Column(type: 'json', nullable: true)]
        public array $payload = [],
    ) {
    }
}
```

Important attributes:

- `#[Entity]`, `#[Table]`, `#[MappedSuperclass]`, `#[Embeddable]`
- `#[Id]`, `#[Column]`, `#[GeneratedValue]`, `#[Version]`
- `#[Index]`, `#[UniqueConstraint]`
- `#[ManyToOne]`, `#[OneToOne]`, `#[OneToMany]`, `#[ManyToMany]`
- `#[JoinColumn]`, `#[InverseJoinColumn]`, `#[JoinTable]`
- lifecycle attributes such as `#[PrePersist]`, `#[PostLoad]`, and `#[PreUpdate]`
- inheritance attributes such as `#[InheritanceType]`, `#[DiscriminatorColumn]`, and `#[DiscriminatorMap]`
- `#[Cache]` for entity or association cache regions

A query on a single-table subclass sees only rows whose discriminator is the value of that class or of one of its mapped subclasses (a mapped class without a value of its own, such as an abstract intermediate class, sees those of its mapped subclasses, or no row): query builder and DQL `SELECT` (the root entity and joined entities), DQL `UPDATE` and `DELETE`, `find()`, lazy references and to-many collections. The discriminator values are bound as parameters. A query on the hierarchy root sees every row.

## Associations and Collections

Type to-many association properties as `Collection`. Loaded entities hold the internal `PersistentCollection` subclass, which loads lazily through the entity manager and can count rows without full initialization when only a count is needed.

Owning many-to-many collections are synchronized during `flush()`. The ORM compares identifier snapshots and skips unchanged collections, which avoids delete-and-reinsert work on repeated flushes.

### References and lazy loading

`getReference()` returns the managed instance if there is one of the requested class; a managed entity of another class of its inheritance hierarchy with that identifier does not count, so the reference fails on first access whatever was loaded before. Otherwise it creates a native lazy ghost (`ReflectionClass::newLazyGhost()`), sets the identifier properties without initializing it and registers it in the unit of work as an uninitialized reference. To-one associations are hydrated as such references. The first access to any other property runs the `find()` loader (second-level cache, then one `SELECT`), which hydrates the ghost in place, records its original data and dispatches `postLoad`. A missing row throws `EntityNotFoundException`; the ghost stays unloaded. When another query loads the row first, `registerManaged()` fills the ghost from that row without a second query.

ORM internals read only the identifier of an unloaded reference: `flush()` change detection and many-to-many synchronization, foreign-key extraction, pessimistic locks, `contains()`, `detach()` and `clear()` neither load it nor query, and `flush()` skips its `preFlush` and `postFlush` callbacks, listeners and events, because it has no state to flush. `remove()` and an optimistic `lock()` load it first (one `SELECT`): cascades, orphan removal and the remove events then see the whole entity, the version is compared with the row, and a missing row throws `EntityNotFoundException`. A cascaded remove skips an associated reference whose row is already gone, such as a dangling foreign key, and the outermost `remove()` schedules its cascade only once all of it succeeded, so a `remove()` that throws schedules nothing. Use DQL `DELETE` to delete rows without loading them.

A reference to an inheritance root whose discriminator map lists subclasses is loaded eagerly, because the row may belong to a subclass (or the root may be abstract) and a lazy object cannot change its class. If that load (or a `fetch: EAGER` association) reaches a row that is still being hydrated, as in rows referencing each other or themselves, it gets a lazy reference of that row's concrete class, which is filled when the row is complete, so every row is selected once. A reference detached by `clear()`, `detach()` or `close()` keeps its identifier and throws a `LogicException` on first access to another property instead of loading; load the entity again with `find()`.

## Events

`EventManager` dispatches lifecycle and unit-of-work events. Subscribers implement `EventSubscriberInterface`.

Available event names are defined in `SymPress\Orm\Event\Events`, including:

- `prePersist`, `postPersist`
- `preUpdate`, `postUpdate`
- `preRemove`, `postRemove`
- `preFlush`, `onFlush`, `postFlush`
- `postLoad`
- `onClear`

## Caching

The cache layer is intentionally small and uses `CacheInterface`. The package includes `ArrayCache` for request/process usage. Metadata compiled into the container persists safely between requests as mapping definitions; ArrayCache does not become a shared persistent entity/result cache. EntityManager region versions remain local to the manager instance. Do not substitute a shared data cache and claim coherent cross-process invalidation: that requires separately implemented durable region versions and write coordination. The default entity/query cache therefore provides no cross-request data hit promise.

Two cache paths exist:

- Query result cache with `Query::useResultCache()`
- Second-level entity and association cache via `EntityManager` and `#[Cache]`

ORM DML operations evict or bump affected regions so stale results are not reused after writes.

## WordPress and wpdb Compatibility

The ORM keeps these invariants:

- All SQL uses the WordPress table prefix from `wpdb`.
- Dynamic values go through `wpdb::prepare()` placeholders.
- Mapped identifiers are validated when metadata is built and quoted by `WordPressSqlPlatform` in DML and DDL.
- Repository fields and `ORDER BY` paths are validated against metadata.
- Schema SQL uses WordPress/MySQL table syntax and `wpdb::get_charset_collate()`.
- Transactions are emitted as SQL statements through `wpdb::query()`.

## Security Notes

Do not pass user input into field names, DQL snippets, join conditions, or raw native SQL. Use mapped repository criteria, mapped query-builder paths, and parameters for dynamic values.

Safe:

```php
$builder
    ->where('l.status = :status')
    ->setParameter('status', $requestStatus);
```

Unsafe:

```php
$builder->where($rawRequestExpression);
```

For schema updates, destructive drops are disabled by default to protect existing WordPress data from accidental removal.

## Performance Notes

- With OrmBundle, discovery and immutable mapping are compiled into the private Kernel container; standalone instances cache their first discovery/reflection result.
- Mutable Kernel freshness still checks source resources; immutable deployment identities avoid those checks explicitly.
- Standalone discovery prefilters PHP files before tokenization and skips symlink files/directories.
- The identity map returns already managed entities without re-querying.
- `flush()` writes only scheduled or dirty entities.
- Owning many-to-many synchronization uses collection snapshots and skips unchanged collections.
- `Query::toIterable()` iterates over the in-memory result set returned by `wpdb`; it is not a streaming cursor.

## Console and Migration Integration

The package provides console commands for schema SQL and migration diffs. The
command names, arguments and options are the contract; the command classes are
internal:

- `orm:schema:sql`
- `orm:migrations:diff`
- `orm:mapping:info`

`--destructive` enables column modifications, replacement indexes and drop SQL for schema diffs when explicitly requested. Existing column/index definitions are preserved by default.

The service parameter `orm.allow_destructive_updates` defaults to false and
controls automatic bridge schema updates. Enable it only after reviewing data
compatibility. The CLI still requires its own `--destructive` option when the
service default is true. `requiresDestructiveUpdates($manager, false)` explicitly
checks the safe policy independently of that default.
Generated concrete migrations bind their leading table identifiers to the
executing WordPress connection's validated prefix; column names and SQL literal
values remain unchanged. A migration generated with `wp_` can therefore execute
on `tenant42_` without copying the generation site's table names.

Migration integration is implemented by:

- `Bridge\Migration\OrmMigrationRegistrar`
- `Bridge\Migration\SchemaMigrationFactory`

## Quality Gates

Run these commands from the package root:

```bash
composer cs
composer static-analysis
composer tests
composer qa
```

`composer cs` uses PHPCS with the SymPress WordPress ruleset. `composer static-analysis` runs PHPStan at level 8 against `src`. `composer tests` runs the unit and integration suites.

## Reviewed schema and transaction behavior

Automatically generated schema migrations are irreversible: `down()` raises an
explicit exception in both the runtime bridge and generated migration classes.
It never generates a blanket table drop. Write and review a separate inverse
migration when a rollback is required. Migration namespaces are validated before
creating any generated file.

Schema versions hash the intended CREATE schema, independent of the remaining
live diff. Applying a migration therefore does not change its version when the
diff becomes empty; changing entity metadata does produce a pending version.
The bridge publishes an explicit stable `orm-schema:<manager>` migration key.
It computes only intended-schema identity at creation. Its forward SQL and
destructive-policy check refresh live schema state during execution. Use the
Migration 1.0.8 or later WordPress executor with the deferred operation contract so this
inspection runs after the advisory lock is acquired; older/custom executors
without that contract retain their existing operation semantics.

For a deployment with applied anonymous records from the old bridge, provide
their exact stored identities in `SchemaMigrationFactory`'s optional
`$legacyMigrationKeys` constructor argument, keyed by manager name, or the bundle
parameter `orm.legacy_migration_keys` (default `[]`). The generated migration
exposes those through `getLegacyMigrationKeys()`. Do not derive aliases
from a basename, line number or schema hash. SymPress Migration refuses unmapped
old anonymous state before execution; inspect the state with backups in place
and configure the explicit mapping before deploying this identity transition.
Versions and append-only history remain independent of that mapping.
Different versions from multiple old releases require explicit review through
Migration's adoption and `--retire-superseded` workflow; retain the reviewed
canonical state and retire each superseded identity individually.

Entity discovery is cached for the registry lifetime. Schema inspection results
are cached separately by manager and destructive policy; call
`SchemaTool::refreshSchemaState()` after external schema changes or newly
registered entity classes. `flush()` does not scan entity directories or inspect
schema. It retains the existing scheduled-write and lifecycle contract.

Repository criteria use `IS NULL` for null and parameterized `IN (...)` for
arrays. Empty arrays compile to `IN (NULL)` and match no rows. The query-builder
`andWhereLike(field, value)` validates the mapped field and binds an escaped
contains pattern; literal percent and underscore characters cannot broaden it.
Table lookups escape SQL LIKE wildcards through `wpdb::esc_like()`.

On multisite the manager keeps one unit of work per table prefix. After
`switch_to_blog()` it neither returns nor flushes entities of the previous site,
so call `flush()` before you switch or after you switch back. `clear()` forgets
the entities of every site. Loading a reference or a collection of an entity
that belongs to another site throws a `LogicException`.

A failed read throws a `RuntimeException` with the database error instead of
returning an empty result, and `lock()` throws a `PessimisticLockException` when
the database does not grant a pessimistic lock.

Nested transactions use savepoints. Inner rollback preserves the outer
transaction; committing the outer transaction cannot accidentally commit rolled
back inner work. Failed transaction control statements raise an error.
The nesting depth is counted per connection instance (`WpdbConnection`), so a
transaction opened directly through `$wpdb->query('START TRANSACTION')` is
invisible to it: `flush()` then sends its own `START TRANSACTION`, which makes
MySQL commit the open one.
`composer tests:database` verifies these contracts with real WordPress `wpdb`
and a disposable MariaDB database configured through `WORDPRESS_DB_*`.
The database matrix also runs MySQL 8.4. Its upgrade fixture executes the immutable
ORM 0.2.0 sources (`4ef5ec98a971e27c1180084ada76befbb8bf0b5a`) in a separate
process to create the old schema, persist data and record the anonymous identity.
It then adopts the exact recorded identity with Migration 1.0.8, applies the
current additive schema and verifies identical rows, stable current identity,
retained legacy history and repeat-run idempotence. Set
`SYMPRESS_ORM_LEGACY_SOURCE` to that source checkout for local database tests.
Only disposable `sympress_review_*` databases are accepted. The runtime conflict
with Migration below 1.0.8 ensures the optional bridge uses verified advisory
lock/session ownership, explicit additional-legacy retirement and typed
`MigrationOperationException` failures. Development upgrade tests require the
same version. Keep Migration at 1.0.8 or later when updating the ORM.
The bootstrap requires an explicit `WORDPRESS_DB_NAME=sympress_review_*` value;
it refuses general application databases. Required database CI fails skipped or
incomplete tests and runs on pull requests, main and the weekly schedule.

The generated migration bridge refuses incompatible existing-column/index changes
unless the SchemaTool caller explicitly enables destructive updates. The changed
intended-schema hash remains pending after that refusal; neither empty safe diffs
nor a failed operation mark it applied. The CLI likewise requires --destructive
before generating those changes. Review data compatibility before granting that
intent. Ordinary additive diffs remain safe by default.

The WordPress PHPStan profile is enabled. The DBAL adapter has three narrow
`sympress.preparedSql` suppressions at its public generated/raw SQL boundary;
callers remain responsible for vetted identifiers and bound values. No package
or receiver-wide SQL policy exclusion is used.
