<?php

declare(strict_types=1);

namespace SymPress\Orm;

use SymPress\Orm\Collection\Collection;
use SymPress\Orm\Collection\PersistentCollection;
use SymPress\Orm\Cache\CacheInterface;
use SymPress\Orm\Dbal\ConnectionProvider;
use SymPress\Orm\Dbal\ConnectionInterface;
use SymPress\Orm\Exception\EntityManagerClosedException;
use SymPress\Orm\Exception\EntityNotFoundException;
use SymPress\Orm\Exception\OptimisticLockException;
use SymPress\Orm\Exception\PessimisticLockException;
use SymPress\Orm\Event\EventManager;
use SymPress\Orm\Event\Events;
use SymPress\Orm\Event\LifecycleEventArgs;
use SymPress\Orm\Event\OnClearEventArgs;
use SymPress\Orm\Event\OnFlushEventArgs;
use SymPress\Orm\Event\PreUpdateEventArgs;
use SymPress\Orm\Metadata\AssociationMetadata;
use SymPress\Orm\Metadata\ClassMetadata;
use SymPress\Orm\Metadata\ColumnMetadata;
use SymPress\Orm\Metadata\EntityClassRegistry;
use SymPress\Orm\Metadata\JoinColumnMetadata;
use SymPress\Orm\Metadata\JoinTableMetadata;
use SymPress\Orm\Metadata\MetadataFactory;
use SymPress\Orm\Query\CompiledQuery;
use SymPress\Orm\Query\DqlCompiler;
use SymPress\Orm\Query\DqlExtensionRegistry;
use SymPress\Orm\Query\Query;
use SymPress\Orm\Query\QueryBuilder;

final class EntityManager implements EntityManagerInterface
{
    /** @var array<class-string, Repository> */
    private array $repositories = [];

    /** @var array<string, UnitOfWork> by table prefix, because every multisite site has rows with the same identifiers */
    private array $unitsOfWork = [];

    private ConnectionProvider $connections;

    private EventManager $events;

    private ?CacheInterface $secondLevelCache;

    /** @var array<string, true> */
    private array $cascadeStack = [];

    /** @var list<object>|null */
    private ?array $pendingRemovals = null;

    /** @var list<object>|null */
    private ?array $pendingPersists = null;

    /** @var array<class-string, object> */
    private array $entityListenerInstances = [];

    private DqlExtensionRegistry $dqlExtensions;

    /** @var array<string, int> */
    private array $cacheRegionVersions = [];

    private bool $closed = false;

    public function __construct(
        private readonly MetadataFactory $metadataFactory,
        private readonly EntityClassRegistry $entities,
        private readonly EntityHydrator $hydrator,
        ConnectionInterface|\wpdb|null $database = null,
        private ?UnitOfWork $unitOfWork = null,
        ?EventManager $events = null,
        ?CacheInterface $secondLevelCache = null,
        ?ConnectionProvider $connectionProvider = null,
        ?DqlExtensionRegistry $dqlExtensions = null,
    ) {

        $this->connections = $connectionProvider ?? ConnectionProvider::fromDatabase($database);
        $this->events = $events ?? new EventManager();
        $this->secondLevelCache = $secondLevelCache;
        $this->dqlExtensions = $dqlExtensions ?? new DqlExtensionRegistry();
    }

    /** @param class-string $entityClass */
    public function getClassMetadata(string $entityClass): ClassMetadata
    {
        $this->assertOpen();

        return $this->metadataFactory->getMetadataFor($entityClass);
    }

    /** @param class-string $entityClass */
    public function getRepository(string $entityClass): Repository
    {
        $this->assertOpen();

        if (isset($this->repositories[$entityClass])) {
            return $this->repositories[$entityClass];
        }

        $metadata = $this->getClassMetadata($entityClass);
        $repositoryClass = $metadata->repositoryClass ?? Repository::class;
        $repository = new $repositoryClass($this, $metadata);

        if (!$repository instanceof Repository) {
            throw new \RuntimeException(sprintf(
                'Repository "%s" for "%s" must extend %s.',
                $repositoryClass,
                $entityClass,
                Repository::class,
            ));
        }

        return $this->repositories[$entityClass] = $repository;
    }

    /** @param class-string $entityClass */
    public function find(string $entityClass, mixed $id): ?object
    {
        $this->assertOpen();

        $metadata = $this->getClassMetadata($entityClass);
        $identifierData = $this->normalizeIdentifierData($metadata, $id);
        $managed = $this->getUnitOfWork()->tryGetById($metadata, $identifierData);

        if ($managed !== null) {
            // A managed row of another class of the hierarchy is no row of this class.
            return $managed instanceof $entityClass ? $managed : null;
        }

        $hydrating = $this->getUnitOfWork()->hydratingMetadata($entityClass, $identifierData);

        // Loading a row again while it is hydrated would never end; registerManaged() fills this reference from it.
        if ($hydrating !== null) {
            return $this->newReference($hydrating, $id, $identifierData);
        }

        return $this->load($metadata, $id);
    }

    /** Loads a row past the identity map; registerManaged() fills an unloaded reference with it. */
    private function load(ClassMetadata $metadata, mixed $id): ?object
    {
        $cached = $this->secondLevelCache?->get($this->entityCacheKey($metadata, $id));

        if (is_array($cached)) {
            return $this->registerManaged($this->hydrator->hydrate($metadata, $cached, $this), $metadata, $cached);
        }

        return $this->getRepository($metadata->className)->find($id);
    }

    public function persist(object $entity): void
    {
        $this->assertOpen();
        // The outermost persist() undoes what it and its cascade registered when any part of it fails.
        $outermost = $this->pendingPersists === null;
        $this->pendingPersists ??= [];

        try {
            $this->persistEntity($entity);
        } catch (\Throwable $throwable) {
            if ($outermost) {
                foreach ($this->pendingPersists as $registered) {
                    $this->getUnitOfWork()->detach($registered);
                }
            }

            throw $throwable;
        } finally {
            if ($outermost) {
                $this->pendingPersists = null;
            }
        }
    }

    private function persistEntity(object $entity): void
    {
        $metadata = $this->getClassMetadata($entity::class);

        if ($metadata->readOnly) {
            throw new \LogicException(sprintf('Entity "%s" is read-only.', $metadata->className));
        }

        if ($this->getUnitOfWork()->contains($entity)) {
            $this->getUnitOfWork()->scheduleExplicitUpdate($entity);
            $this->cascade($entity, $metadata, 'persist');
            return;
        }

        $data = $this->hydrator->extract($entity, $metadata, $this);
        $id = $this->identifierFromData($metadata, $data);
        $managed = $id === null ? null : $this->getUnitOfWork()->tryGetById($metadata, $id);

        // Two instances for one row would both be flushed, and the later update would silently overwrite the other.
        if ($managed !== null && $managed !== $entity && $this->getUnitOfWork()->contains($managed)) {
            throw new \LogicException(sprintf(
                'Cannot persist "%s" with identifier %s: another instance with this identifier is already managed, possibly an unloaded reference that a loaded association points at; find() the entity and change it instead.',
                $metadata->className,
                (string) json_encode($id),
            ));
        }

        $row = $id === null ? null : $this->fetchRowByIdentifier($metadata, $id);

        // The row is the original data, so flush() writes what differs between the object and the row.
        if ($row !== null) {
            $this->assertRowClass($metadata, $row, $data);
            // An uninitialized property is no value: it takes the row's value instead of overwriting it with NULL.
            $this->hydrator->fillUninitialized($entity, $metadata, $row, $this);
            $data = $this->hydrator->extract($entity, $metadata, $this);
            $original = $this->existingRowData($metadata, $row, $data);
            $this->trackPending($entity);
            $this->getUnitOfWork()->persistExisting($entity, $metadata, $original);

            // persist() is the explicit request that DEFERRED_EXPLICIT change tracking waits for, if anything differs.
            if (array_any($data, static fn (mixed $value, string $column): bool => !array_key_exists($column, $original) || $original[$column] !== $value)) {
                $this->getUnitOfWork()->scheduleExplicitUpdate($entity);
            }

            $this->cascade($entity, $metadata, 'persist');
            return;
        }

        $this->dispatchLifecycleEvent(Events::PRE_PERSIST, $entity, $metadata);
        $this->trackPending($entity);
        $this->getUnitOfWork()->persistNew($entity, $metadata, $this->hydrator->extract($entity, $metadata, $this));
        $this->cascade($entity, $metadata, 'persist');
    }

    private function trackPending(object $entity): void
    {
        // Only entities the unit of work did not know before are undone; a removed one keeps its state.
        if ($this->pendingPersists !== null && $this->getUnitOfWork()->entityState($entity, null) === null) {
            $this->pendingPersists[] = $entity;
        }
    }

    /**
     * The original data of an object persisted for an existing row: the row as find() records it, except that the
     * version is the one the object carries, so a stale object fails the optimistic lock check in flush().
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function existingRowData(ClassMetadata $metadata, array $row, array $data): array
    {
        $original = $this->hydrator->rowData($metadata, $row, $this);
        $version = $metadata->versionColumn();

        if ($version instanceof ColumnMetadata) {
            $original[$version->columnName] = $data[$version->columnName] ?? null;
        }

        return $original;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $data
     */
    private function assertRowClass(ClassMetadata $metadata, array $row, array $data): void
    {
        if ($metadata->discriminatorColumn === null) {
            return;
        }

        $rowClass = $metadata->discriminatorMap[(string) ($row[$metadata->discriminatorColumn] ?? '')] ?? null;

        if ($rowClass !== $metadata->className) {
            throw new \LogicException(sprintf(
                'Cannot persist "%s" with identifier %s: the row belongs to "%s".',
                $metadata->className,
                (string) json_encode($this->identifierFromData($metadata, $data)),
                $rowClass ?? 'an unmapped discriminator value',
            ));
        }
    }

    public function remove(object $entity): void
    {
        $this->assertOpen();
        // Cascades, orphan removal and the remove events need the whole entity, and a missing row must fail here.
        self::initialize($entity);

        // The outermost remove() schedules its whole cascade only once every part of it succeeded.
        $outermost = $this->pendingRemovals === null;
        $this->pendingRemovals ??= [];

        try {
            $metadata = $this->getClassMetadata($entity::class);
            $this->dispatchLifecycleEvent(Events::PRE_REMOVE, $entity, $metadata);
            $this->cascade($entity, $metadata, 'remove');
            $this->pendingRemovals[] = $entity;

            if ($outermost) {
                foreach ($this->pendingRemovals as $removal) {
                    $this->getUnitOfWork()->remove($removal);
                }
            }
        } finally {
            if ($outermost) {
                $this->pendingRemovals = null;
            }
        }
    }

    /** Removes an associated entity; a reference whose row is already gone, such as a dangling key, has nothing left to delete. */
    private function cascadeRemove(object $entity): void
    {
        try {
            self::initialize($entity);
        } catch (EntityNotFoundException $exception) {
            $metadata = $this->getClassMetadata($entity::class);

            // A row missing further down the reference's own load does not mean the reference itself is gone.
            if ($this->exists($metadata, $this->identifierWhere($entity, $metadata))) {
                throw $exception;
            }

            return;
        }

        $this->remove($entity);
    }

    public function flush(): void
    {
        $this->assertOpen();

        $startedTransaction = !$this->connection()->isTransactionActive();

        if ($startedTransaction) {
            $this->connection()->beginTransaction();
        }

        try {
            foreach ($this->getUnitOfWork()->managedEntities() as $entity) {
                // An unloaded reference has no state to flush; a callback touching it would load it.
                if (!self::isUnloaded($entity)) {
                    $this->dispatchLifecycleEvent(Events::PRE_FLUSH, $entity, $this->getClassMetadata($entity::class));
                }
            }

            $this->events->dispatch(Events::ON_FLUSH, new OnFlushEventArgs($this));
            $this->scheduleOrphanRemovals();
            $scheduledUpdates = $this->getUnitOfWork()->scheduledUpdates($this->hydrator, $this);
            $newEntityIds = [];
            /** @var list<array{ClassMetadata, array<string, mixed>, bool}> $cacheChanges entity data and whether to store it */
            $cacheChanges = [];

            foreach ($this->getUnitOfWork()->scheduledInsertions() as $entity) {
                $newEntityIds[spl_object_id($entity)] = true;
            }

            foreach ($this->getUnitOfWork()->scheduledInsertions() as $entity) {
                $metadata = $this->getClassMetadata($entity::class);
                $data = $this->insertEntity($entity, $metadata);
                $this->getUnitOfWork()->markFlushed($entity, $metadata, $data);
                $cacheChanges[] = [$metadata, $data, true];
                $this->bumpAssociationRegionsFor($metadata);
                $this->dispatchLifecycleEvent(Events::POST_PERSIST, $entity, $metadata);
            }

            foreach ($scheduledUpdates as $update) {
                $this->dispatchLifecycleEvent(Events::PRE_UPDATE, $update['entity'], $update['metadata'], $update['changes']);
                $this->updateEntity($update['entity'], $update['metadata'], $update['changes'], $update['original']);
                $this->getUnitOfWork()->markFlushed(
                    $update['entity'],
                    $update['metadata'],
                    $this->hydrator->extract($update['entity'], $update['metadata'], $this),
                );
                $cacheChanges[] = [$update['metadata'], $this->hydrator->extract($update['entity'], $update['metadata'], $this), true];
                $this->bumpAssociationRegionsFor($update['metadata']);
                $this->dispatchLifecycleEvent(Events::POST_UPDATE, $update['entity'], $update['metadata'], $update['changes']);
            }

            $scheduledDeletions = $this->getUnitOfWork()->scheduledDeletions();
            $deletions = [];

            foreach ($scheduledDeletions as $entity) {
                $deletions[spl_object_id($entity)] = true;
            }

            foreach ($this->getUnitOfWork()->managedEntities() as $entity) {
                if (isset($deletions[spl_object_id($entity)])) {
                    continue;
                }

                $this->synchronizeOwningManyToMany(
                    $entity,
                    $this->getClassMetadata($entity::class),
                    isset($newEntityIds[spl_object_id($entity)]),
                );
            }

            foreach ($scheduledDeletions as $entity) {
                $metadata = $this->getClassMetadata($entity::class);
                $this->deleteOwningManyToManyRows($entity, $metadata);
                $cacheChanges[] = [$metadata, $this->identifierWhere($entity, $metadata), false];
                $this->deleteEntity($entity, $metadata);
                $this->bumpAssociationRegionsFor($metadata);
                $this->getUnitOfWork()->markRemoved($entity);
                $this->dispatchLifecycleEvent(Events::POST_REMOVE, $entity, $metadata);
            }

            foreach ($this->getUnitOfWork()->managedEntities() as $entity) {
                if (!self::isUnloaded($entity)) {
                    $this->dispatchLifecycleEvent(Events::POST_FLUSH, $entity, $this->getClassMetadata($entity::class));
                }
            }

            if ($startedTransaction) {
                $this->connection()->commit();
            }
        } catch (\Throwable $throwable) {
            if ($startedTransaction) {
                $this->connection()->rollBack();
            }

            $this->closed = true;

            throw $throwable;
        }

        $this->applyCacheChanges($cacheChanges, $startedTransaction);
    }

    /**
     * Runs only after a successful flush so a rollback never leaves uncommitted rows in the cache.
     *
     * @param list<array{ClassMetadata, array<string, mixed>, bool}> $changes
     */
    private function applyCacheChanges(array $changes, bool $committed): void
    {
        foreach ($changes as [$metadata, $data, $store]) {
            // shortcut: inside a caller's transaction entries are only evicted, since it may still roll back;
            // track transaction depth if a persistent cache must also be warmed after that commit.
            if ($store && $committed) {
                $this->cacheEntity($metadata, $data);
                continue;
            }

            $identifier = $this->identifierFromData($metadata, $data);
            if ($identifier !== null) {
                $this->evictEntity($metadata, $identifier);
            }
        }
    }

    /** @param class-string|null $entityClass */
    public function clear(?string $entityClass = null): void
    {
        foreach ($this->unitsOfWork as $unitOfWork) {
            $unitOfWork->clear($entityClass);
        }

        $this->events->dispatch(Events::ON_CLEAR, new OnClearEventArgs($this, $entityClass));
    }

    public function detach(object $entity): void
    {
        $this->getUnitOfWork()->detach($entity);
    }

    public function contains(object $entity): bool
    {
        return $this->getUnitOfWork()->contains($entity);
    }

    public function getEntityState(object $entity, EntityState $default = EntityState::DETACHED): EntityState
    {
        $state = $this->getUnitOfWork()->entityState($entity, null);

        if ($state instanceof EntityState) {
            return $state;
        }

        try {
            $metadata = $this->getClassMetadata($entity::class);
            $identifier = $this->identifierFromData($metadata, $this->hydrator->extract($entity, $metadata, $this));

            if ($identifier === null) {
                return EntityState::NEW;
            }

            return $this->exists($metadata, $identifier) ? EntityState::DETACHED : EntityState::NEW;
        } catch (\Throwable) {
            return $default;
        }
    }

    public function close(): void
    {
        $this->clear();
        $this->closed = true;
    }

    public function isOpen(): bool
    {
        return !$this->closed;
    }

    public function refresh(object $entity): void
    {
        $this->assertOpen();

        if (!$this->contains($entity)) {
            throw new \InvalidArgumentException(sprintf('Entity "%s" is not managed.', $entity::class));
        }

        $metadata = $this->getClassMetadata($entity::class);
        $row = $this->fetchRowByIdentifier($metadata, $this->identifierWhere($entity, $metadata));

        if ($row === null) {
            throw new \RuntimeException(sprintf('Cannot refresh "%s": row no longer exists.', $metadata->className));
        }

        $fresh = $this->hydrator->hydrate($metadata, $row, $this);
        $this->copyEntityState($fresh, $entity);
        $this->getUnitOfWork()->markFlushed($entity, $metadata, $this->hydrator->extract($entity, $metadata, $this));
        $this->dispatchLifecycleEvent(Events::POST_LOAD, $entity, $metadata);
    }

    /** @param class-string $entityClass */
    public function getReference(string $entityClass, mixed $id): object
    {
        $this->assertOpen();

        $metadata = $this->getClassMetadata($entityClass);
        $identifierData = $this->normalizeIdentifierData($metadata, $id);
        $managed = $this->getUnitOfWork()->tryGetById($metadata, $identifierData);

        // A managed row of another class is no reason to fail here: the reference fails when accessed, as it does
        // when nothing is managed, so the result does not depend on what was loaded before.
        if ($managed instanceof $entityClass) {
            return $managed;
        }

        // A row of an inheritance root may be a subclass, and a lazy object cannot change its class once created.
        if (array_any($metadata->discriminatorMap, static fn (string $class): bool => is_subclass_of($class, $entityClass))) {
            return $this->find($entityClass, $id) ?? throw EntityNotFoundException::fromClassAndIdentifier($entityClass, $identifierData);
        }

        return $this->newReference($metadata, $id, $identifierData);
    }

    /** @param array<string, mixed> $identifierData */
    private function newReference(ClassMetadata $metadata, mixed $id, array $identifierData): object
    {
        $reflection = new \ReflectionClass($metadata->className);
        $entity = $reflection->newLazyGhost(function (object $reference) use ($metadata, $id, $identifierData): void {
            if (!$this->getUnitOfWork()->isUninitializedReference($reference)) {
                throw new \LogicException(sprintf(
                    'Cannot load the reference to "%s" %s: it is detached from its entity manager by clear(), detach() or close(). Load it again with find().',
                    $metadata->className,
                    (string) json_encode($identifierData),
                ));
            }

            $this->assertOpen();

            if ($this->load($metadata, $id) !== $reference) {
                throw EntityNotFoundException::fromClassAndIdentifier($metadata->className, $identifierData);
            }
        });

        foreach ($metadata->columns() as $column) {
            if (array_key_exists($column->columnName, $identifierData)) {
                $reflection->getProperty($column->propertyName)->setRawValueWithoutLazyInitialization($entity, $identifierData[$column->columnName]);
            }
        }

        $data = $this->hydrator->extract($entity, $metadata, $this);

        return $this->getUnitOfWork()->registerReference($entity, $metadata, $data);
    }

    public function lock(object $entity, LockMode $lockMode, mixed $lockVersion = null): void
    {
        $this->assertOpen();

        $metadata = $this->getClassMetadata($entity::class);

        if ($lockMode === LockMode::OPTIMISTIC) {
            $version = $metadata->versionColumn();

            if (!$version instanceof ColumnMetadata) {
                throw OptimisticLockException::notVersioned($entity);
            }

            // The version is not loaded yet; a pessimistic lock needs only the identifier and stays lazy.
            self::initialize($entity);
            $data = $this->hydrator->extract($entity, $metadata, $this);
            $actual = $data[$version->columnName] ?? null;

            if ($lockVersion !== null && (string) $actual !== (string) $lockVersion) {
                throw OptimisticLockException::versionMismatch($entity, $lockVersion, $actual);
            }

            return;
        }

        if (in_array($lockMode, [LockMode::PESSIMISTIC_READ, LockMode::PESSIMISTIC_WRITE], true)) {
            if (!$this->connection()->isTransactionActive()) {
                throw PessimisticLockException::transactionRequired();
            }

            $this->executePessimisticLock($entity, $metadata, $lockMode);
        }
    }

    /**
     * @internal
     * @param array<string, mixed> $row
     */
    public function registerManaged(object $entity, ClassMetadata $metadata, array $row): object
    {
        $metadata = $this->getClassMetadata($entity::class);
        $managed = $this->getUnitOfWork()->registerManaged(
            $entity,
            $metadata,
            $this->hydrator->extract($entity, $metadata, $this),
        );

        if ($managed !== $entity) {
            // A loaded row must not overwrite unflushed changes; only refresh() may do that.
            if (!$this->getUnitOfWork()->isUninitializedReference($managed)) {
                return $managed;
            }

            $this->copyEntityState($entity, $managed);
            $this->getUnitOfWork()->markFlushed($managed, $metadata, $this->hydrator->extract($managed, $metadata, $this));
        }

        $managedMetadata = $this->getClassMetadata($managed::class);
        $this->dispatchLifecycleEvent(Events::POST_LOAD, $managed, $managedMetadata);

        // A row read inside an open transaction may still be rolled back.
        if ($this->secondLevelCache instanceof CacheInterface && !$this->connection()->isTransactionActive()) {
            $this->cacheEntity($managedMetadata, $this->hydrator->extract($managed, $managedMetadata, $this));
        }

        return $managed;
    }

    public function transactional(callable $callback): mixed
    {
        $this->assertOpen();

        $this->connection()->beginTransaction();

        try {
            $result = $callback($this);
            $this->flush();
            $this->connection()->commit();

            return $result;
        } catch (\Throwable $throwable) {
            try {
                $this->connection()->rollBack();
            } finally {
                // Entities flushed in the callback count as stored although their rows are gone.
                $this->close();
            }

            throw $throwable;
        }
    }

    public function getUnitOfWork(): UnitOfWork
    {
        $prefix = $this->tablePrefix();

        if (!isset($this->unitsOfWork[$prefix])) {
            // An injected unit serves the first site used; the prefix is unknown until $wpdb exists.
            $this->unitsOfWork[$prefix] = $this->unitOfWork ?? new UnitOfWork();
            $this->unitOfWork = null;
        }

        return $this->unitsOfWork[$prefix];
    }

    public function getEventManager(): EventManager
    {
        return $this->events;
    }

    public function createQueryBuilder(): QueryBuilder
    {
        return new QueryBuilder($this);
    }

    public function createNativeQuery(CompiledQuery $query): Query
    {
        if ($this->dqlExtensions->hasOutputWalkers()) {
            $query = new CompiledQuery(
                $this->dqlExtensions->applyOutputWalkers($query->sql),
                $query->parameters,
                $query->resultMetadata,
            );
        }

        return new Query($this->connection(), $this->hydrator, $query, $this);
    }

    /** @param array<string|int, mixed> $parameters */
    public function createQuery(string $dql, array $parameters = []): Query
    {
        $compiled = $this->compileDql($dql, $parameters);

        if ($compiled instanceof QueryBuilder) {
            return $compiled->getQuery();
        }

        return $this->createNativeQuery($compiled);
    }

    /** @internal */
    public function tablePrefix(): string
    {
        return $this->connection()->tablePrefix();
    }

    /** @internal */
    public function tableName(string $tableName): string
    {
        $prefix = $this->tablePrefix();

        if ($prefix === '' || str_starts_with($tableName, $prefix)) {
            return $tableName;
        }

        return $prefix . $tableName;
    }

    /** @internal */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->connection()->platform()->quoteIdentifier($identifier);
    }

    /** @internal */
    public function parameterPlaceholder(mixed $value): string
    {
        return $this->connection()->platform()->parameterPlaceholder($value);
    }

    /**
     * The condition that restricts a query on a single-table subclass to rows of the mapped classes that are it or
     * extend it, with the discriminator values bound, or to no row if there are none; null for a hierarchy root or a
     * class without inheritance.
     *
     * @internal
     * @param list<mixed> $parameters
     */
    public function discriminatorCondition(ClassMetadata $metadata, ?string $alias, array &$parameters): ?string
    {
        if ($metadata->discriminatorColumn === null || $metadata->rootClassName === null || $metadata->rootClassName === $metadata->className) {
            return null;
        }

        $placeholders = [];

        foreach ($metadata->discriminatorMap as $value => $className) {
            if (is_a($className, $metadata->className, true)) {
                $placeholders[] = DqlCompiler::bindParameter($value, $this, $parameters, true);
            }
        }

        if ($placeholders === []) {
            return '1 = 0';
        }

        $column = $this->quoteIdentifier($metadata->discriminatorColumn);

        return sprintf('%s IN (%s)', $alias === null ? $column : $this->quoteIdentifier($alias) . '.' . $column, implode(', ', $placeholders));
    }

    /** @internal */
    public function getConnection(): ConnectionInterface
    {
        return $this->connection();
    }

    public function registerDqlFunction(string $name, callable $compiler): void
    {
        $this->dqlExtensions->registerFunction($name, $compiler);
    }

    public function addOutputWalker(callable $walker): void
    {
        $this->dqlExtensions->addOutputWalker($walker);
    }

    /** @internal */
    public function compileDqlFunctions(string $expression): string
    {
        return $this->dqlExtensions->compileFunctions($expression);
    }

    /** @internal */
    public function applyOutputWalkers(string $sql): string
    {
        return $this->dqlExtensions->applyOutputWalkers($sql);
    }

    /** @param class-string|null $className */
    public function evictSecondLevelCache(?string $className = null): void
    {
        if (!$this->secondLevelCache instanceof CacheInterface) {
            return;
        }

        if ($className === null) {
            $this->secondLevelCache->clear();
            $this->cacheRegionVersions = [];
            return;
        }

        $metadata = $this->getClassMetadata($className);
        $this->bumpEntityRegion($metadata);
        $this->bumpAssociationRegionsFor($metadata);
    }

    /** @internal */
    public function getIdentifierValue(object $entity): mixed
    {
        return $this->identifierValue($entity, $this->getClassMetadata($entity::class));
    }

    /**
     * @internal
     * @return list<object>
     */
    public function loadAssociationCollection(object $owner, AssociationMetadata $association): array
    {
        $ownerMetadata = $this->getClassMetadata($owner::class);
        $cached = $this->cachedAssociationCollection($owner, $ownerMetadata, $association);

        if ($cached !== null) {
            return $cached;
        }

        $results = match ($association->type) {
            AssociationMetadata::ONE_TO_MANY => $this->loadOneToMany($owner, $association),
            AssociationMetadata::MANY_TO_MANY => $this->loadManyToMany($owner, $association),
            default => [],
        };

        $this->cacheAssociationCollection($owner, $ownerMetadata, $association, $results);

        return $results;
    }

    /** @internal */
    public function countAssociationCollection(object $owner, AssociationMetadata $association): int
    {
        return match ($association->type) {
            AssociationMetadata::ONE_TO_MANY => $this->countOneToMany($owner, $association),
            AssociationMetadata::MANY_TO_MANY => $this->countManyToMany($owner, $association),
            default => 0,
        };
    }

    /** @param array<string, mixed> $identifier */
    private function exists(ClassMetadata $metadata, array $identifier): bool
    {
        if ($identifier === []) {
            return false;
        }

        $predicates = [];
        $parameters = [];

        foreach ($identifier as $column => $value) {
            $predicates[] = sprintf('%s = %s', $this->quoteIdentifier($column), $this->parameterPlaceholder($value));
            $parameters[] = $value;
        }

        $sql = sprintf(
            'SELECT COUNT(*) FROM %s WHERE %s',
            $this->quoteIdentifier($metadata->tableName($this->tablePrefix())),
            implode(' AND ', $predicates),
        );

        return (int) $this->connection()->fetchOne($sql, ...$parameters) > 0;
    }

    /** @return array<string, mixed> */
    private function insertEntity(object $entity, ClassMetadata $metadata): array
    {
        $data = $this->hydrator->extract($entity, $metadata, $this);
        $identifier = $metadata->identifierColumn();
        $version = $metadata->versionColumn();

        if (
            $identifier !== null
            && $identifier->generated
            && in_array($data[$identifier->columnName] ?? null, [null, '', 0, '0'], true)
        ) {
            unset($data[$identifier->columnName]);
        }

        if ($version instanceof ColumnMetadata && in_array($data[$version->columnName] ?? null, [null, '', 0, '0'], true)) {
            $this->hydrator->assign($entity, $version->propertyName, 1);
            $data[$version->columnName] = 1;
        }

        $result = $this->connection()->insert($metadata->tableName($this->tablePrefix()), $data);

        if ($result === false) {
            throw new \RuntimeException(sprintf('Failed to insert "%s".', $metadata->className));
        }

        if ($identifier !== null && $identifier->generated) {
            $insertId = $this->connection()->lastInsertId();

            if ($insertId !== null && $insertId !== 0 && $insertId !== '0') {
                $this->hydrator->assign($entity, $identifier->propertyName, (int) $insertId);
            }
        }

        return $this->hydrator->extract($entity, $metadata, $this);
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $original
     */
    private function updateEntity(object $entity, ClassMetadata $metadata, array $changes, array $original): void
    {
        $identifiers = $metadata->identifierColumns();

        if ($identifiers === []) {
            throw new \LogicException(sprintf('Entity "%s" has no identifier column.', $metadata->className));
        }

        foreach ($identifiers as $identifier) {
            unset($changes[$identifier->columnName]);
        }

        $where = $this->identifierWhere($entity, $metadata);
        $version = $metadata->versionColumn();

        if ($version instanceof ColumnMetadata) {
            $where[$version->columnName] = $original[$version->columnName] ?? null;
            $nextVersion = (int) ($original[$version->columnName] ?? 0) + 1;
            $changes[$version->columnName] = $nextVersion;
        }

        if ($changes === []) {
            return;
        }

        $result = $this->connection()->update(
            $metadata->tableName($this->tablePrefix()),
            $changes,
            $where,
        );

        if ($result === false) {
            throw new \RuntimeException(sprintf('Failed to update "%s".', $metadata->className));
        }

        if ($version instanceof ColumnMetadata && $result === 0) {
            throw OptimisticLockException::lockFailed($entity);
        }

        if ($version instanceof ColumnMetadata) {
            $this->hydrator->assign($entity, $version->propertyName, $nextVersion);
        }
    }

    private function deleteEntity(object $entity, ClassMetadata $metadata): void
    {
        $where = $this->identifierWhere($entity, $metadata);

        if ($where === []) {
            return;
        }

        $result = $this->connection()->delete(
            $metadata->tableName($this->tablePrefix()),
            $where,
        );

        if ($result === false) {
            throw new \RuntimeException(sprintf('Failed to delete "%s".', $metadata->className));
        }
    }

    private function synchronizeOwningManyToMany(object $entity, ClassMetadata $metadata, bool $newEntity = false): void
    {
        foreach ($metadata->associations() as $association) {
            if ($association->type !== AssociationMetadata::MANY_TO_MANY || !$association->isOwningSide()) {
                continue;
            }

            $value = $this->propertyValue($entity, $association->propertyName);

            if ($value instanceof PersistentCollection && !$value->isInitialized()) {
                continue;
            }

            if (!$value instanceof Collection && !is_array($value)) {
                continue;
            }

            $joinTable = $association->joinTable;

            if (!$joinTable instanceof JoinTableMetadata) {
                continue;
            }

            if ($this->joinTableWhere($entity, $metadata, $joinTable->joinColumns) === []) {
                continue;
            }

            $targetMetadata = $this->getClassMetadata($association->targetEntity);
            $currentIdentifiers = $this->collectionIdentifierKeys($value, $targetMetadata);
            $hasSnapshot = $this->getUnitOfWork()->hasCollectionSnapshot($entity, $association->propertyName);
            $snapshot = $this->getUnitOfWork()->collectionSnapshot($entity, $association->propertyName);

            if (
                !$newEntity
                && $hasSnapshot
                && $this->sameIdentifierKeys($snapshot, $currentIdentifiers)
            ) {
                continue;
            }

            if (!$newEntity && !$hasSnapshot && $currentIdentifiers === []) {
                $this->getUnitOfWork()->setCollectionSnapshot($entity, $association->propertyName, []);
                continue;
            }

            if (!$newEntity) {
                $this->deleteManyToManyRows($entity, $metadata, $association);
            }

            foreach ($value as $target) {
                if (!is_object($target)) {
                    continue;
                }

                $row = $this->joinTableRow($entity, $metadata, $target, $targetMetadata, $association);

                if ($row === []) {
                    continue;
                }

                $result = $this->connection()->insert($this->tableName($joinTable->name), $row);

                if ($result === false) {
                    throw new \RuntimeException(sprintf('Failed to synchronize many-to-many association "%s".', $association->propertyName));
                }
            }

            $this->getUnitOfWork()->setCollectionSnapshot($entity, $association->propertyName, $currentIdentifiers);
        }
    }

    private function deleteOwningManyToManyRows(object $entity, ClassMetadata $metadata): void
    {
        foreach ($metadata->associations() as $association) {
            if ($association->type === AssociationMetadata::MANY_TO_MANY && $association->isOwningSide()) {
                $this->deleteManyToManyRows($entity, $metadata, $association);
            }
        }
    }

    private function deleteManyToManyRows(object $entity, ClassMetadata $metadata, AssociationMetadata $association): void
    {
        $joinTable = $association->joinTable;

        if (!$joinTable instanceof JoinTableMetadata) {
            return;
        }

        $where = $this->joinTableWhere($entity, $metadata, $joinTable->joinColumns);

        if ($where === []) {
            return;
        }

        $result = $this->connection()->delete($this->tableName($joinTable->name), $where);

        if ($result === false) {
            throw new \RuntimeException(sprintf('Failed to clear many-to-many association "%s".', $association->propertyName));
        }

        $this->bumpAssociationRegion($metadata, $association);
    }

    /**
     * @param iterable<mixed> $collection
     * @return list<string>
     */
    private function collectionIdentifierKeys(iterable $collection, ClassMetadata $targetMetadata): array
    {
        $keys = [];

        foreach ($collection as $target) {
            if (!is_object($target)) {
                continue;
            }

            $identifier = $this->identifierValue($target, $targetMetadata);

            if ($identifier !== null) {
                $keys[] = $this->identifierValueKey($identifier);
            }
        }

        sort($keys);

        return array_values(array_unique($keys));
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private function sameIdentifierKeys(array $left, array $right): bool
    {
        sort($left);
        sort($right);

        return $left === $right;
    }

    private function referencedColumnValue(object $entity, ClassMetadata $metadata, string $columnName): mixed
    {
        return $this->hydrator->extract($entity, $metadata, $this)[$columnName] ?? null;
    }

    /**
     * @param list<JoinColumnMetadata> $joinColumns
     * @return array<string, mixed>
     */
    private function joinTableWhere(object $entity, ClassMetadata $metadata, array $joinColumns): array
    {
        $where = [];

        foreach ($joinColumns as $joinColumn) {
            $value = $this->referencedColumnValue($entity, $metadata, $joinColumn->referencedColumnName);

            if ($value === null || $value === '') {
                return [];
            }

            $where[$joinColumn->name] = $value;
        }

        return $where;
    }

    /** @return array<string, mixed> */
    private function joinTableRow(
        object $source,
        ClassMetadata $sourceMetadata,
        object $target,
        ClassMetadata $targetMetadata,
        AssociationMetadata $association,
    ): array {

        $joinTable = $association->joinTable;

        if (!$joinTable instanceof JoinTableMetadata) {
            return [];
        }

        return [
            ...$this->joinTableWhere($source, $sourceMetadata, $joinTable->joinColumns),
            ...$this->joinTableWhere($target, $targetMetadata, $joinTable->inverseJoinColumns),
        ];
    }

    /** @return array<string, mixed> */
    private function identifierWhere(object $entity, ClassMetadata $metadata): array
    {
        $identifiers = $metadata->identifierColumns();

        if ($identifiers === []) {
            throw new \LogicException(sprintf('Entity "%s" has no identifier column.', $metadata->className));
        }

        $data = $this->hydrator->extract($entity, $metadata, $this);
        $where = [];

        foreach ($identifiers as $identifier) {
            $id = $data[$identifier->columnName] ?? null;

            if ($id === null || $id === '') {
                return [];
            }

            $where[$identifier->columnName] = $id;
        }

        return $where;
    }

    /** @param array<string, mixed> $changes */
    private function dispatchLifecycleEvent(
        string $event,
        object $entity,
        ClassMetadata $metadata,
        array $changes = [],
    ): void {

        $args = $event === Events::PRE_UPDATE
            ? new PreUpdateEventArgs($entity, $this, $metadata, $changes)
            : new LifecycleEventArgs($entity, $this, $metadata, $changes);

        foreach ($metadata->lifecycleCallbacks($event) as $method) {
            $reflection = new \ReflectionMethod($entity, $method);
            $reflection->invokeArgs($entity, $reflection->getNumberOfParameters() > 0 ? [$args] : []);
        }

        foreach ($metadata->entityListeners($event) as $listenerClass) {
            $listener = $this->entityListener($listenerClass);
            $reflection = new \ReflectionMethod($listener, $event);
            $parameters = $reflection->getNumberOfParameters();
            $reflection->invokeArgs($listener, $parameters > 1 ? [$entity, $args] : [$entity]);
        }

        $this->events->dispatch($event, $args);
    }

    /** @param class-string $listenerClass */
    private function entityListener(string $listenerClass): object
    {
        return $this->entityListenerInstances[$listenerClass] ??= new $listenerClass();
    }

    private function scheduleOrphanRemovals(): void
    {
        foreach ($this->getUnitOfWork()->managedEntities() as $entity) {
            if (!$this->getUnitOfWork()->contains($entity)) {
                continue;
            }

            $metadata = $this->getClassMetadata($entity::class);

            foreach ($metadata->associations() as $association) {
                if (!$association->orphanRemoval || !$association->isToMany()) {
                    continue;
                }

                $value = $this->propertyValue($entity, $association->propertyName);

                if (!$value instanceof PersistentCollection || !$value->isInitialized()) {
                    continue;
                }

                $snapshot = $this->getUnitOfWork()->collectionSnapshot($entity, $association->propertyName);

                if ($snapshot === []) {
                    continue;
                }

                $current = [];

                foreach ($value as $child) {
                    if (is_object($child)) {
                        $current[$this->identifierKey($child, $this->getClassMetadata($child::class))] = true;
                    }
                }

                foreach ($snapshot as $identifierKey) {
                    if (isset($current[$identifierKey])) {
                        continue;
                    }

                    $orphan = $this->getUnitOfWork()->tryGetById($this->getClassMetadata($association->targetEntity), $identifierKey);

                    if (is_object($orphan)) {
                        $this->remove($orphan);
                    }
                }
            }
        }
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw EntityManagerClosedException::closed();
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function identifierFromData(ClassMetadata $metadata, array $data): ?array
    {
        $identifier = [];

        foreach ($metadata->identifierColumns() as $column) {
            $value = $data[$column->columnName] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            $identifier[$column->columnName] = $value;
        }

        return $identifier === [] ? null : $identifier;
    }

    /**
     * @param array<string, mixed> $identifier
     * @return array<string, mixed>|null
     */
    private function fetchRowByIdentifier(ClassMetadata $metadata, array $identifier): ?array
    {
        if ($identifier === []) {
            return null;
        }

        $predicates = [];
        $parameters = [];

        foreach ($identifier as $column => $value) {
            $predicates[] = sprintf('%s = %s', $this->quoteIdentifier($column), $this->parameterPlaceholder($value));
            $parameters[] = $value;
        }

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s LIMIT 1',
            $this->quoteIdentifier($metadata->tableName($this->tablePrefix())),
            implode(' AND ', $predicates),
        );
        $rows = $this->connection()->fetchAllAssociative($sql, ...$parameters);
        $row = $rows[0] ?? null;

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed> */
    private function normalizeIdentifierData(ClassMetadata $metadata, mixed $id): array
    {
        $columns = $metadata->identifierColumns();

        if ($columns === []) {
            throw new \LogicException(sprintf('Entity "%s" has no identifier column.', $metadata->className));
        }

        if (!is_array($id)) {
            if (count($columns) > 1) {
                throw new \InvalidArgumentException(sprintf('Composite identifier for "%s" must be passed as an array.', $metadata->className));
            }

            return [$columns[0]->columnName => $id];
        }

        $data = [];

        foreach ($columns as $column) {
            if (array_key_exists($column->columnName, $id)) {
                $data[$column->columnName] = $id[$column->columnName];
                continue;
            }

            if (array_key_exists($column->propertyName, $id)) {
                $data[$column->columnName] = $id[$column->propertyName];
                continue;
            }

            throw new \InvalidArgumentException(sprintf(
                'Missing identifier field "%s" for "%s".',
                $column->propertyName,
                $metadata->className,
            ));
        }

        return $data;
    }

    private function copyEntityState(object $source, object $target): void
    {
        $targetClass = new \ReflectionClass($target);

        // The source holds the loaded row, so filling an unloaded reference must not load it a second time.
        if ($targetClass->isUninitializedLazyObject($target)) {
            $targetClass->markLazyObjectAsInitialized($target);
        }

        $reflection = new \ReflectionObject($source);
        $metadata = $this->getClassMetadata($target::class);

        foreach ($reflection->getProperties() as $sourceProperty) {
            if (!$sourceProperty->isInitialized($source)) {
                continue;
            }

            $targetReflection = new \ReflectionObject($target);

            if (!$targetReflection->hasProperty($sourceProperty->getName())) {
                continue;
            }

            $targetProperty = $targetReflection->getProperty($sourceProperty->getName());

            if ($targetProperty->isReadOnly() && $targetProperty->isInitialized($target)) {
                continue;
            }

            $value = $sourceProperty->getValue($source);
            $association = $metadata->associationForProperty($sourceProperty->getName());

            // A lazy collection loads and snapshots through its owner, which has to be the managed target.
            if ($value instanceof PersistentCollection && $value->owner() === $source && $association instanceof AssociationMetadata) {
                $value = $this->hydrator->lazyCollection($target, $association, $this);
            }

            $targetProperty->setValue($target, $value);
        }
    }

    private function executePessimisticLock(object $entity, ClassMetadata $metadata, LockMode $lockMode): void
    {
        $where = $this->identifierWhere($entity, $metadata);

        if ($where === []) {
            throw new \LogicException(sprintf('Entity "%s" has no identifier value.', $metadata->className));
        }

        $predicates = [];
        $parameters = [];

        foreach ($where as $column => $value) {
            $predicates[] = sprintf('%s = %s', $this->quoteIdentifier($column), $this->parameterPlaceholder($value));
            $parameters[] = $value;
        }

        $suffix = $lockMode === LockMode::PESSIMISTIC_READ ? 'LOCK IN SHARE MODE' : 'FOR UPDATE';
        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s %s',
            $this->quoteIdentifier($metadata->tableName($this->tablePrefix())),
            implode(' AND ', $predicates),
            $suffix,
        );

        if ($this->connection()->executeStatement($sql, ...$parameters) === false) {
            throw PessimisticLockException::lockFailed($entity);
        }
    }

    private function identifierKey(object $entity, ClassMetadata $metadata): string
    {
        return $this->getUnitOfWork()->identifierKey($this->identifierWhere($entity, $metadata));
    }

    private function identifierValueKey(mixed $identifier): string
    {
        return $this->getUnitOfWork()->identifierKey($identifier);
    }

    /** @param array<string, mixed> $data */
    private function cacheEntity(ClassMetadata $metadata, array $data): void
    {
        if (!$this->secondLevelCache instanceof CacheInterface) {
            return;
        }

        $identifier = $this->identifierFromData($metadata, $data);

        if ($identifier === null) {
            return;
        }

        $this->secondLevelCache->set($this->entityCacheKey($metadata, $identifier), $data);
    }

    /** @param array<string, mixed> $identifier */
    private function evictEntity(ClassMetadata $metadata, array $identifier): void
    {
        if (!$this->secondLevelCache instanceof CacheInterface || $identifier === []) {
            return;
        }

        $this->secondLevelCache->delete($this->entityCacheKey($metadata, $identifier));
    }

    private function entityCacheKey(ClassMetadata $metadata, mixed $identifier): string
    {
        if (!is_array($identifier)) {
            $identifier = $this->normalizeIdentifierData($metadata, $identifier);
        }

        ksort($identifier);

        return sprintf(
            'orm.entity.%s.v%d.%s',
            str_replace('\\', '.', $metadata->className),
            $this->cacheRegionVersion($this->entityCacheRegion($metadata)),
            hash('sha256', serialize([$this->tablePrefix(), $identifier])),
        );
    }

    private function entityCacheRegion(ClassMetadata $metadata): string
    {
        return $metadata->cacheRegion ?? 'entity.' . $metadata->className;
    }

    private function bumpEntityRegion(ClassMetadata $metadata): void
    {
        $this->bumpCacheRegion($this->entityCacheRegion($metadata));
    }

    private function cacheRegionVersion(string $region): int
    {
        return $this->cacheRegionVersions[$region] ?? 0;
    }

    private function bumpCacheRegion(string $region): void
    {
        if (!$this->secondLevelCache instanceof CacheInterface) {
            return;
        }

        $this->cacheRegionVersions[$region] = ($this->cacheRegionVersions[$region] ?? 0) + 1;
    }

    /**
     * @param list<object> $results
     */
    private function cacheAssociationCollection(
        object $owner,
        ClassMetadata $ownerMetadata,
        AssociationMetadata $association,
        array $results,
    ): void {

        if (!$this->secondLevelCache instanceof CacheInterface || $association->cacheRegion === null) {
            return;
        }

        $key = $this->associationCacheKey($owner, $ownerMetadata, $association);

        if ($key === null) {
            return;
        }

        $identifiers = [];

        foreach ($results as $entity) {
            $identifier = $this->identifierValue($entity, $this->getClassMetadata($entity::class));

            if ($identifier !== null) {
                $identifiers[] = $identifier;
            }
        }

        $this->secondLevelCache->set($key, $identifiers);
    }

    /** @return list<object>|null */
    private function cachedAssociationCollection(
        object $owner,
        ClassMetadata $ownerMetadata,
        AssociationMetadata $association,
    ): ?array {

        if (!$this->secondLevelCache instanceof CacheInterface || $association->cacheRegion === null) {
            return null;
        }

        $key = $this->associationCacheKey($owner, $ownerMetadata, $association);

        if ($key === null) {
            return null;
        }

        $cached = $this->secondLevelCache->get($key);

        if (!is_array($cached)) {
            return null;
        }

        $results = [];

        foreach ($cached as $identifier) {
            $entity = $this->find($association->targetEntity, $identifier);

            if (is_object($entity)) {
                $results[] = $entity;
            }
        }

        $this->getUnitOfWork()->setCollectionSnapshot(
            $owner,
            $association->propertyName,
            array_map(fn (object $entity): string => $this->identifierKey($entity, $this->getClassMetadata($entity::class)), $results),
        );

        return $results;
    }

    private function associationCacheKey(
        object $owner,
        ClassMetadata $ownerMetadata,
        AssociationMetadata $association,
    ): ?string {

        $identifier = $this->identifierValue($owner, $ownerMetadata);

        if ($identifier === null) {
            return null;
        }

        $region = $this->associationCacheRegion($ownerMetadata, $association);

        return sprintf(
            'orm.association.%s.v%d.%s',
            str_replace('\\', '.', $region),
            $this->cacheRegionVersion($region),
            hash('sha256', serialize([$this->tablePrefix(), $ownerMetadata->className, $association->propertyName, $identifier])),
        );
    }

    private function associationCacheRegion(ClassMetadata $ownerMetadata, AssociationMetadata $association): string
    {
        return $association->cacheRegion ?? $ownerMetadata->className . '.' . $association->propertyName;
    }

    private function bumpAssociationRegion(ClassMetadata $ownerMetadata, AssociationMetadata $association): void
    {
        if ($association->cacheRegion === null) {
            return;
        }

        $this->bumpCacheRegion($this->associationCacheRegion($ownerMetadata, $association));
    }

    private function bumpAssociationRegionsFor(ClassMetadata $changedMetadata): void
    {
        foreach ($this->entities->classes() as $className) {
            try {
                $ownerMetadata = $this->getClassMetadata($className);
            } catch (\Throwable) {
                continue;
            }

            foreach ($ownerMetadata->associations() as $association) {
                if (
                    $association->cacheRegion !== null
                    && ($ownerMetadata->className === $changedMetadata->className || $association->targetEntity === $changedMetadata->className)
                ) {
                    $this->bumpAssociationRegion($ownerMetadata, $association);
                }
            }
        }
    }

    private function cascade(object $entity, ClassMetadata $metadata, string $operation): void
    {
        $key = $operation . ':' . spl_object_id($entity);

        if (isset($this->cascadeStack[$key])) {
            return;
        }

        $this->cascadeStack[$key] = true;

        try {
            foreach ($metadata->associations() as $association) {
                if (!$association->cascades($operation) && !($operation === 'remove' && $association->orphanRemoval)) {
                    continue;
                }

                $value = $this->propertyValue($entity, $association->propertyName);

                if ($value instanceof Collection || is_array($value)) {
                    foreach ($value as $child) {
                        if (is_object($child)) {
                            $operation === 'remove' ? $this->cascadeRemove($child) : $this->persist($child);
                        }
                    }
                    continue;
                }

                if (is_object($value)) {
                    $operation === 'remove' ? $this->cascadeRemove($value) : $this->persist($value);
                }
            }
        } finally {
            unset($this->cascadeStack[$key]);
        }
    }

    private static function isUnloaded(object $entity): bool
    {
        return (new \ReflectionClass($entity))->isUninitializedLazyObject($entity);
    }

    /** Loads an unloaded reference through its initializer: one SELECT, EntityNotFoundException for a missing row. */
    private static function initialize(object $entity): void
    {
        (new \ReflectionClass($entity))->initializeLazyObject($entity);
    }

    private function propertyValue(object $entity, string $propertyName): mixed
    {
        $property = (new \ReflectionObject($entity))->getProperty($propertyName);

        // An unloaded reference has no associations to cascade or synchronize yet.
        return !$property->isLazy($entity) && $property->isInitialized($entity) ? $property->getValue($entity) : null;
    }

    /** @return list<object> */
    private function loadOneToMany(object $owner, AssociationMetadata $association): array
    {
        if ($association->mappedBy === null) {
            return [];
        }

        $ownerMetadata = $this->getClassMetadata($owner::class);
        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $targetAssociation = $targetMetadata->associationForProperty($association->mappedBy);
        $joinColumns = $targetAssociation instanceof AssociationMetadata ? $targetAssociation->joinColumns : [];
        $predicates = [];
        $parameters = [];

        foreach ($joinColumns as $joinColumn) {
            if (!$joinColumn instanceof JoinColumnMetadata) {
                continue;
            }

            $ownerValue = $this->referencedColumnValue($owner, $ownerMetadata, $joinColumn->referencedColumnName);

            if ($ownerValue === null || $ownerValue === '') {
                return [];
            }

            $predicates[] = sprintf('%s = %s', $this->quoteIdentifier($joinColumn->name), $this->parameterPlaceholder($ownerValue));
            $parameters[] = $ownerValue;
        }

        if ($predicates === []) {
            return [];
        }

        $discriminator = $this->discriminatorCondition($targetMetadata, null, $parameters);

        if ($discriminator !== null) {
            $predicates[] = $discriminator;
        }

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s',
            $this->quoteIdentifier($targetMetadata->tableName($this->tablePrefix())),
            implode(' AND ', $predicates),
        );

        $orders = [];
        foreach ($association->orderBy as $field => $direction) {
            $metadataColumn = $targetMetadata->columnForProperty($field);
            $column = $metadataColumn instanceof ColumnMetadata ? $metadataColumn->columnName : $field;
            $orders[] = sprintf(
                '%s %s',
                $this->quoteIdentifier($column),
                strtoupper((string) $direction) === 'DESC' ? 'DESC' : 'ASC',
            );
        }

        if ($orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $orders);
        }

        $results = $this->hydrateRows($targetMetadata, $this->connection()->fetchAllAssociative($sql, ...$parameters));
        $this->getUnitOfWork()->setCollectionSnapshot(
            $owner,
            $association->propertyName,
            array_map(fn (object $entity): string => $this->identifierKey($entity, $this->getClassMetadata($entity::class)), $results),
        );

        return $results;
    }

    private function countOneToMany(object $owner, AssociationMetadata $association): int
    {
        if ($association->mappedBy === null) {
            return 0;
        }

        $ownerMetadata = $this->getClassMetadata($owner::class);
        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $targetAssociation = $targetMetadata->associationForProperty($association->mappedBy);
        $joinColumns = $targetAssociation instanceof AssociationMetadata ? $targetAssociation->joinColumns : [];
        $predicates = [];
        $parameters = [];

        foreach ($joinColumns as $joinColumn) {
            if (!$joinColumn instanceof JoinColumnMetadata) {
                continue;
            }

            $ownerValue = $this->referencedColumnValue($owner, $ownerMetadata, $joinColumn->referencedColumnName);

            if ($ownerValue === null || $ownerValue === '') {
                return 0;
            }

            $predicates[] = sprintf('%s = %s', $this->quoteIdentifier($joinColumn->name), $this->parameterPlaceholder($ownerValue));
            $parameters[] = $ownerValue;
        }

        if ($predicates === []) {
            return 0;
        }

        $discriminator = $this->discriminatorCondition($targetMetadata, null, $parameters);

        if ($discriminator !== null) {
            $predicates[] = $discriminator;
        }

        $sql = sprintf(
            'SELECT COUNT(*) FROM %s WHERE %s',
            $this->quoteIdentifier($targetMetadata->tableName($this->tablePrefix())),
            implode(' AND ', $predicates),
        );

        return (int) $this->connection()->fetchOne($sql, ...$parameters);
    }

    /** @return list<object> */
    private function loadManyToMany(object $owner, AssociationMetadata $association): array
    {
        $ownerMetadata = $this->getClassMetadata($owner::class);
        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $joinTable = $association->joinTable;
        $sourceJoinColumns = $joinTable instanceof JoinTableMetadata ? $joinTable->joinColumns : [];
        $targetJoinColumns = $joinTable instanceof JoinTableMetadata ? $joinTable->inverseJoinColumns : [];

        if (!$association->isOwningSide()) {
            $targetAssociation = $targetMetadata->associationForProperty((string) $association->mappedBy);
            $joinTable = $targetAssociation instanceof AssociationMetadata ? $targetAssociation->joinTable : null;
            $sourceJoinColumns = $joinTable instanceof JoinTableMetadata ? $joinTable->inverseJoinColumns : [];
            $targetJoinColumns = $joinTable instanceof JoinTableMetadata ? $joinTable->joinColumns : [];
        }

        if (!$joinTable instanceof JoinTableMetadata) {
            return [];
        }

        $targetConditions = [];
        $ownerPredicates = [];
        $parameters = [];

        foreach ($targetJoinColumns as $targetJoinColumn) {
            if (!$targetJoinColumn instanceof JoinColumnMetadata) {
                continue;
            }

            $targetConditions[] = sprintf(
                '%s.%s = %s.%s',
                $this->quoteIdentifier('e'),
                $this->quoteIdentifier($targetJoinColumn->referencedColumnName),
                $this->quoteIdentifier('j'),
                $this->quoteIdentifier($targetJoinColumn->name),
            );
        }

        foreach ($sourceJoinColumns as $sourceJoinColumn) {
            if (!$sourceJoinColumn instanceof JoinColumnMetadata) {
                continue;
            }

            $ownerValue = $this->referencedColumnValue($owner, $ownerMetadata, $sourceJoinColumn->referencedColumnName);

            if ($ownerValue === null || $ownerValue === '') {
                return [];
            }

            $ownerPredicates[] = sprintf(
                '%s.%s = %s',
                $this->quoteIdentifier('j'),
                $this->quoteIdentifier($sourceJoinColumn->name),
                $this->parameterPlaceholder($ownerValue),
            );
            $parameters[] = $ownerValue;
        }

        if ($targetConditions === [] || $ownerPredicates === []) {
            return [];
        }

        $discriminator = $this->discriminatorCondition($targetMetadata, 'e', $parameters);

        if ($discriminator !== null) {
            $ownerPredicates[] = $discriminator;
        }

        $sql = sprintf(
            'SELECT %1$s.* FROM %2$s %1$s INNER JOIN %3$s %4$s ON %5$s WHERE %6$s',
            $this->quoteIdentifier('e'),
            $this->quoteIdentifier($targetMetadata->tableName($this->tablePrefix())),
            $this->quoteIdentifier($this->tableName($joinTable->name)),
            $this->quoteIdentifier('j'),
            implode(' AND ', $targetConditions),
            implode(' AND ', $ownerPredicates),
        );

        $results = $this->hydrateRows($targetMetadata, $this->connection()->fetchAllAssociative($sql, ...$parameters));
        $this->getUnitOfWork()->setCollectionSnapshot(
            $owner,
            $association->propertyName,
            array_map(fn (object $entity): string => $this->identifierKey($entity, $targetMetadata), $results),
        );

        return $results;
    }

    private function countManyToMany(object $owner, AssociationMetadata $association): int
    {
        $ownerMetadata = $this->getClassMetadata($owner::class);
        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $joinTable = $association->joinTable;
        $sourceJoinColumns = $joinTable instanceof JoinTableMetadata ? $joinTable->joinColumns : [];

        if (!$association->isOwningSide()) {
            $targetAssociation = $targetMetadata->associationForProperty((string) $association->mappedBy);
            $joinTable = $targetAssociation instanceof AssociationMetadata ? $targetAssociation->joinTable : null;
            $sourceJoinColumns = $joinTable instanceof JoinTableMetadata ? $joinTable->inverseJoinColumns : [];
        }

        if (!$joinTable instanceof JoinTableMetadata) {
            return 0;
        }

        $predicates = [];
        $parameters = [];

        foreach ($sourceJoinColumns as $sourceJoinColumn) {
            if (!$sourceJoinColumn instanceof JoinColumnMetadata) {
                continue;
            }

            $ownerValue = $this->referencedColumnValue($owner, $ownerMetadata, $sourceJoinColumn->referencedColumnName);

            if ($ownerValue === null || $ownerValue === '') {
                return 0;
            }

            $predicates[] = sprintf('%s = %s', $this->quoteIdentifier($sourceJoinColumn->name), $this->parameterPlaceholder($ownerValue));
            $parameters[] = $ownerValue;
        }

        if ($predicates === []) {
            return 0;
        }

        $sql = sprintf(
            'SELECT COUNT(*) FROM %s WHERE %s',
            $this->quoteIdentifier($this->tableName($joinTable->name)),
            implode(' AND ', $predicates),
        );

        return (int) $this->connection()->fetchOne($sql, ...$parameters);
    }

    private function identifierValue(object $entity, ClassMetadata $metadata): mixed
    {
        $where = $this->identifierWhere($entity, $metadata);

        if ($where === []) {
            return null;
        }

        if (count($where) === 1) {
            return reset($where);
        }

        return $where;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<object>
     */
    private function hydrateRows(ClassMetadata $metadata, array $rows): array
    {
        return array_map(function (array $row) use ($metadata): object {
            $entity = $this->hydrator->hydrate($metadata, $row, $this);

            return $this->registerManaged($entity, $this->getClassMetadata($entity::class), $row);
        }, $rows);
    }

    private function connection(): ConnectionInterface
    {
        return $this->connections->connection();
    }

    /** @param array<string|int, mixed> $parameters */
    private function compileDql(string $dql, array $parameters = []): QueryBuilder|CompiledQuery
    {
        return DqlCompiler::compile($dql, $this, $this->entities, $parameters);
    }
}
