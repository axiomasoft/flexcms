<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\BatchesGrants;
use AzGuard\Contracts\Sources\BatchesRoleGrants;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\EvaluatesAutomaticRoles;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Panel;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Sources\Folder\FolderSource;
use AzGuard\Sources\Internal\PanelSources;
use AzGuard\Storage\Internal\AuthorityTransaction;
use AzGuard\Storage\Internal\StorageReadSession;
use Closure;
use Packman\Attributes\Internal;

/**
 * @internal One operation's consumed source revisions and pinned handles; never shared or cached.
 *
 * The boundary of a consistent read: the engine prepares host inputs once, this attempt materializes source data,
 * and the engine evaluates once. Each materialization reads a source at one state (its own bounded retry repeats raw
 * source reads only); it never asks the engine to run the pipeline again, so host hooks, model events and policies
 * run once per operation. A decision reflects the sources at read time.
 *
 * @phpstan-import-type Attached from PanelSources
 * @phpstan-import-type CompiledContributionIndex from PermissionSetCache
 */
#[Internal]
final class ReadAttempt
{
    /** @var array<string, StorageReadSession> */
    private array $sessions = [];

    /** @var array<string, StateToken> */
    private array $states = [];

    private ?PanelCatalog $overlay = null;

    private ?AuthorityTransaction $transaction = null;

    /** @var array<string, string> */
    private array $stateKeys = [];

    /** @var array<string, StateToken> */
    private array $fresh = [];

    /** @var array<string, string> memo key of the observed state of the database source, by source id */
    private array $memoKeys = [];

    /** @var array<string, StateToken> the state each fenced source was materialized at, by source id */
    private array $observed = [];

    private ?string $currentSource = null;

    /** @var array<string, CompiledContributionIndex> */
    private array $localCompiledIndexes = [];

    /** @var list<string>|null */
    private ?array $lastCompositeSourceKeys = null;

    private bool $lastLocalIndexable = false;

    private readonly AttemptCacheBuffer $cacheBuffer;

    private readonly BatchReadCoordinator $batch;

    /** @param list<Attached> $sources */
    public function __construct(
        private readonly PanelCatalog $static,
        private readonly array $sources,
        private readonly EvaluationFrame $initial,
        ?PermissionSetCache $cache = null,
        private readonly bool $publish = true,
        private readonly ?ReadSessions $shared = null,
    ) {
        $this->cacheBuffer = new AttemptCacheBuffer($cache);
        $this->batch = new BatchReadCoordinator;
    }

    public function currentSource(): ?string
    {
        return $this->currentSource;
    }

    /**
     * One read of a source outside an attempt: the database source reads its own snapshot, any other source is
     * materialized at one fenced state (up to three tries).
     *
     * @return array{list<Grant|RoleContribution>, EvaluationFrame}
     */
    public static function readSource(Source $source, AccessRequest $request, EvaluationFrame $frame, Trace $trace): array
    {
        if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
            return [[], $frame];
        }

        if ($source instanceof DatabaseSource) {
            $snapshot = $source->readContributions($request->subject(), $frame->sourceScopes(), $frame);
            foreach ([...$snapshot['grants'], ...$snapshot['roles']] as $item) {
                $trace->contribution($item, $source::class);
            }

            return [[...$snapshot['grants'], ...$snapshot['roles']], $frame->withState($snapshot['state'])];
        }

        [$items, $before] = self::fencedExternal(
            $source,
            $frame->panel(),
            $frame->scope()->tenant,
            $frame,
            static fn (): array => self::external($source, $request, $frame, $trace),
        );

        return [$items, $before === null ? $frame : $frame->withState($before)];
    }

    /** Releases operation-owned PDO pins; consumed state remains available to observer frames. */
    public function close(): void
    {
        $this->sessions = [];
        $this->localCompiledIndexes = [];
        $this->lastCompositeSourceKeys = null;
        $this->lastLocalIndexable = false;
        $this->cacheBuffer->clearPending();
        $this->batch->clearFrames();
    }

    /** @param list<AccessScope> $scopes */
    public function batch(array $scopes): void
    {
        $this->batch->configure($scopes);
    }

    /** @return list<Grant|RoleContribution> */
    public function databaseContributions(AccessRequest $request, EvaluationFrame $frame): array
    {
        $items = [];
        foreach ($this->sources as ['source' => $source]) {
            if ($source instanceof DatabaseSource) {
                $this->begin($source);
                $items = [...$items, ...$this->databaseItems($source, $request, $frame)];
            }
        }

        return $items;
    }

    /**
     * Coordinates a shared read-only snapshot across all batch attempts sharing a physical PDO handle.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $entries
     */
    public static function readMany(array $entries): void
    {
        BatchReadCoordinator::readMany($entries);
    }

    public function catalog(): PanelCatalog
    {
        if ($this->overlay !== null) {
            return $this->overlay;
        }
        $definitions = [];
        foreach ($this->sources as ['source' => $source]) {
            if (! $source instanceof ProvidesPermissions || ! $source->isDynamic()) {
                continue;
            }
            $this->begin($source);

            if ($source instanceof DatabaseSource) {
                [$state, $items] = $source->materializePermissions($this->sessions[$source->id()], $this->initial, $this->initial->scope()->tenant, $this->unread($source));
                $this->observe($source, $state);
            } else {
                [$items] = $this->fenced($source, fn (): array => [...Narrow::iterable($source->permissions($this->initial->panel(), $this->initial->scope()->tenant))]);
            }
            foreach ($items as $item) {
                $definitions[] = $item;
            }
        }

        return $this->overlay = $this->static->withDynamic($definitions);
    }

    /**
     * Resolves an already-compiled contribution index from this attempt (batch reuse) or request memo cache
     * when every contributing source is backed by a valid in-memory permission-set entry.
     *
     * @return CompiledContributionIndex|null
     */
    public function compiledIndex(AccessRequest $request, EvaluationFrame $frame): ?array
    {
        $localKey = self::localCompiledKey($frame);

        if (isset($this->localCompiledIndexes[$localKey])) {
            return $this->localCompiledIndexes[$localKey];
        }

        if ($this->batch->isActive()) {
            return null;
        }

        $rawCache = $this->cacheBuffer->cache();

        if ($rawCache === null || ! $rawCache->hasCompiledIndexes($frame->panel()->id())) {
            return null;
        }

        $this->currentSource = null;

        foreach ($this->sources as ['source' => $source]) {
            if ($source instanceof DatabaseSource) {
                $this->currentSource = $source::class;
                $this->begin($source);
            }
        }

        $cache = $this->cacheBuffer->active($this->transaction);

        if ($cache === null) {
            $this->currentSource = null;

            return null;
        }

        $sourceKeys = [];
        $observedStates = [];

        foreach ($this->sources as ['source' => $source]) {
            $this->currentSource = $source::class;

            if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
                continue;
            }

            $this->begin($source);

            if ($source->volatility() === Volatility::Volatile
                || ($source instanceof EvaluatesAutomaticRoles && $this->static->hasAutomaticRoles())) {
                $this->currentSource = null;

                return null;
            }

            $state = $this->keyState($source, $request, $frame);
            $context = $frame->withState($state);
            $salt = $this->cacheBuffer->saltDimensions($context);
            $lookupRevision = $source instanceof DynamicRoleSource ? (string) $source->catalogRevision($context) : null;
            $key = $this->cacheBuffer->keyAt($state, $source, $this->authorityOf($source), $request, $frame, $salt, $lookupRevision);

            if (! $cache->hasValidSet($key, $frame->now())) {
                $this->currentSource = null;

                return null;
            }

            $sourceKeys[] = $key;
            $observedStates[] = [$source, $state];
        }

        $compositeKey = self::compositeCompiledKey($sourceKeys, $frame);
        $compiled = $cache->compiledIndex($compositeKey, $frame->now());

        if ($compiled === null) {
            $this->currentSource = null;

            return null;
        }

        foreach ($observedStates as [$source, $state]) {
            if ($state instanceof StateToken) {
                $this->observe($source, $state);
            }
        }

        $this->currentSource = null;

        return $this->localCompiledIndexes[$localKey] = $compiled;
    }

    /** @param CompiledContributionIndex $index */
    public function rememberCompiledIndex(EvaluationFrame $frame, array $index, bool $cacheable): void
    {
        if (! $cacheable || ! $this->lastLocalIndexable) {
            return;
        }

        $this->localCompiledIndexes[self::localCompiledKey($frame)] = $index;

        if ($this->lastCompositeSourceKeys !== null) {
            $compositeKey = self::compositeCompiledKey($this->lastCompositeSourceKeys, $frame);
            $this->cacheBuffer->stageCompiledIndex($compositeKey, $this->lastCompositeSourceKeys, $index, $frame->panel()->id(), $frame->now());
        }
    }

    /** @return list<array{Source, Grant|RoleContribution}> */
    public function contributions(AccessRequest $request, EvaluationFrame $frame, ?Trace $trace = null): array
    {
        $this->currentSource = null;
        $contributions = [];
        $pending = [];
        $sourceKeys = [];
        $acceptedScopes = $frame->sourceScopes();
        $panelId = $frame->panel()->id();
        $localIndexable = true;
        // Authority is now consumed: recognize its root before any source can reuse request memo.
        foreach ($this->sources as ['source' => $source]) {
            if ($source instanceof DatabaseSource) {
                $this->currentSource = $source::class;
                $this->begin($source);
            }
        }
        $compositeIndexable = ! $this->batch->isActive() && $this->cacheBuffer->active($this->transaction) !== null;
        foreach ($this->sources as ['source' => $source]) {
            $this->currentSource = $source::class;

            if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
                continue;
            }
            $this->begin($source);
            // Automatic role predicates consume live subject/host data on every operation.
            $liveAutomatic = $source instanceof EvaluatesAutomaticRoles && $this->static->hasAutomaticRoles();

            if ($source->volatility() === Volatility::Volatile || $liveAutomatic) {
                $localIndexable = false;
                $compositeIndexable = false;
            }

            $cache = $this->cacheBuffer->active($this->transaction, $liveAutomatic);
            $items = $salt = $revision = $key = null;
            $state = $frame->state();
            $authority = $this->authorityOf($source);
            $batchDatabase = $source instanceof DatabaseSource && $this->batch->isActive();
            $fenced = $source instanceof FencesReads || $source instanceof DynamicRoleSource;
            $probed = $cache !== null && ! $batchDatabase && $cache->canHit($frame->panel(), $source->volatility(), $fenced);

            if ($probed) {
                $state = $this->keyState($source, $request, $frame);
                $context = $frame->withState($state);
                $salt = $this->cacheBuffer->saltDimensions($context);
                $lookupRevision = $source instanceof DynamicRoleSource ? (string) $source->catalogRevision($context) : null;
                $key = $this->cacheBuffer->keyAt($state, $source, $authority, $request, $frame, $salt, $lookupRevision);
                $items = $cache->get($key, $frame->panel(), $source->volatility(), $fenced, $frame->now());
            }

            if ($items !== null) {
                if ($state instanceof StateToken) {
                    $this->observe($source, $state);
                }

                if ($compositeIndexable) {
                    $sourceKeys[] = $key;
                }

                foreach ($items as $item) {
                    $trace?->contribution($item, $source::class);
                    $contributions[] = [$source, $item];
                }

                continue;
            }

            if ($source instanceof DatabaseSource) {
                $saltBefore = (! $probed && $cache !== null && ! $batchDatabase)
                    ? $this->cacheBuffer->saltDimensions($frame)
                    : null;
                $items = $this->databaseItems($source, $request, $frame);
                $observed = $this->states[$source->id()];

                if ($probed) {
                    if (! $state instanceof StateToken || ! $state->equals($observed)) {
                        $salt = null;
                    }
                } elseif ($cache !== null && ! $batchDatabase) {
                    $this->memoKeys[$source->id()] = IdentityCodec::digest([$this->stateKeys[$source->id()], $request->subject()]);
                    $state = $observed;
                    $saltAfter = $this->cacheBuffer->saltDimensions($frame->withState($observed));
                    $salt = $saltBefore === $saltAfter ? $saltAfter : null;
                }
            } elseif ($this->batch->isActive() && ($source instanceof BatchesGrants || $source instanceof BatchesRoleGrants)) {
                $failure = $this->batch->failure($source->id());

                if ($failure !== null) {
                    throw $failure;
                }

                if ($this->batch->hasAssignments($source->id())) {
                    $items = $this->batch->assignmentsFor($source->id(), $frame);
                    foreach ($items as $item) {
                        $trace?->contribution($item, $source::class);
                    }
                    $state = $this->states[$source->id()] ?? $frame->state();
                    $revision = $this->batch->revision($source->id());

                    if ($cache !== null) {
                        $salt ??= $this->cacheBuffer->saltDimensions($frame->withState($state));

                        if (! $this->batch->saltMatches($source->id(), $frame, $salt)) {
                            $salt = null;
                        }
                    }
                } else {
                    [[$items, $salt], $revision] = $this->fenced($source, function (EvaluationFrame $context) use ($source, $request, $frame, $trace, $cache): array {
                        $salt = $cache === null ? null : $this->cacheBuffer->saltDimensions($context);

                        return [self::external($source, $request, $frame, $trace), $salt];
                    }, $frame);
                    $state = $this->states[$source->id()] ?? $frame->state();
                }
            } else {
                [[$items, $salt], $revision] = $this->fenced($source, function (EvaluationFrame $context) use ($source, $request, $frame, $trace, $cache): array {
                    $salt = $cache === null ? null : $this->cacheBuffer->saltDimensions($context);

                    return [self::external($source, $request, $frame, $trace), $salt];
                }, $frame);
                $state = $this->states[$source->id()] ?? $frame->state();
            }
            foreach ($items as $item) {
                if ($source instanceof DatabaseSource) {
                    $trace?->contribution($item, $source::class);
                }

                if (($item instanceof Grant && $item->pattern->panel() !== $panelId)
                    || ($item->role !== null && $item->role->panel() !== $panelId) || ! EvaluationFrame::scopeIn($item->scope, $acceptedScopes)) {
                    throw new InvalidSourceContributionException('Contribution panel or scope differs from the request.');
                }
                $contributions[] = [$source, $item];
            }

            if ($salt !== null) {
                $publication = $this->cacheBuffer->publication($source, $authority, $request, $frame, $state, $salt, $items, $revision);
                $pending[] = $publication;

                if ($compositeIndexable) {
                    $sourceKeys[] = $publication['key'];
                }
            } else {
                $compositeIndexable = false;
            }
        }

        if ($this->batch->isActive()) {
            $this->cacheBuffer->mergePending($pending);
        } else {
            $this->cacheBuffer->replacePending($pending);
        }

        $this->lastLocalIndexable = $localIndexable;
        $this->lastCompositeSourceKeys = $compositeIndexable ? $sourceKeys : null;
        $this->currentSource = null;

        return $contributions;
    }

    /** Accepts the attempt and publishes contributions under their captured state and unchanged host dimensions. */
    public function confirm(EvaluationFrame $frame): EvaluationFrame
    {
        $this->transaction?->assertActive();
        foreach ($this->sessions as $session) {
            $session->assertUsable();
        }

        $this->cacheBuffer->confirm($this->publish, $this->transaction, $this->stateKeys, $this->memoKeys, $this->states);

        return $this->consumedFrame($frame);
    }

    /** @return list<array{Source, Grant|RoleContribution, bool}> each witness with its source and whether it holds in every context */
    public function selections(AccessRequest $request, EvaluationFrame $frame, ?string $type): array
    {
        $collector = new SelectionCollector;
        foreach ($this->sources as ['source' => $source]) {
            if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
                continue;
            }

            if (! $source instanceof FiltersQueries) {
                throw new VisibilityNotSupportedException('source_error', $source::class);
            }
            $this->begin($source);

            if ($source instanceof DatabaseSource) {
                [$state, $selection] = $source->materializeSelection($this->sessions[$source->id()], $request->subject(), $request->permission(), $type ?? 'global', $frame, $this->unread($source));
                $this->observe($source, $state);
                $selections = [$selection];
            } elseif ($source instanceof FolderSource) {
                $selections = $source->exactSelections($request->subject(), $type, $frame);
            } else {
                [$selection] = $this->fenced($source, fn (): ?AssignmentScopeSelection => $source->contextsCovering($request->subject(), $request->permission(), $type ?? 'global', $frame), $frame);
                $selections = [$selection];
            }

            $collector->add($source, $selections, $frame, $type);
        }

        return $collector->witnesses();
    }

    public function discardedFrame(EvaluationFrame $frame): EvaluationFrame
    {
        return $frame->withState($this->initial->state())->withSourceStates([]);
    }

    public function consumedFrame(EvaluationFrame $frame): EvaluationFrame
    {
        $this->currentSource = null;
        $database = null;
        foreach ($this->sources as ['source' => $source]) {
            $this->currentSource = $source::class;

            if ($source instanceof FencesReads && isset($this->stateKeys[$source->id()]) && ! isset($this->states[$source->id()])) {
                $this->states[$source->id()] = $this->readState($source);
            }

            if ($source instanceof DatabaseSource && isset($this->states[$source->id()])) {
                $database = $this->states[$source->id()];
            }
        }

        $this->currentSource = null;

        return $frame->withSourceStates($this->states, $database)->withAuthorityTransaction($this->transaction);
    }

    /** @internal */
    public function batchCoordinator(): BatchReadCoordinator
    {
        return $this->batch;
    }

    /** @internal */
    public function cacheBuffer(): AttemptCacheBuffer
    {
        return $this->cacheBuffer;
    }

    /** @internal */
    public function initialFrame(): EvaluationFrame
    {
        return $this->initial;
    }

    /**
     * @internal
     *
     * @return list<DatabaseSource>
     */
    public function databaseSources(): array
    {
        $sources = [];
        foreach ($this->sources as ['source' => $source]) {
            if ($source instanceof DatabaseSource) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /**
     * @internal
     *
     * @return list<Source>
     */
    public function batchedExternalSources(): array
    {
        $sources = [];
        foreach ($this->sources as ['source' => $source]) {
            if (! $source instanceof DatabaseSource && ($source instanceof BatchesGrants || $source instanceof BatchesRoleGrants)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /** @internal */
    public function prepareBatchDatabase(DatabaseSource $source, SubjectRef $subject): ?StorageReadSession
    {
        $this->begin($source);
        $session = $this->sessions[$source->id()];

        if ($this->transaction !== null || ! $session->canSnapshot() || $this->batch->hasAssignments($source->id())) {
            return null;
        }
        $source->prepareAssignments($session, $this->initial);
        $this->memoKeys[$source->id()] = IdentityCodec::digest([$this->stateKeys[$source->id()], $subject]);

        return $session;
    }

    /** @internal */
    public function sessionFor(DatabaseSource $source): StorageReadSession
    {
        return $this->sessions[$source->id()];
    }

    /** @internal */
    public function batchMemo(DatabaseSource $source): ?StateToken
    {
        $memo = $this->cacheBuffer->memoized($this->initial, $this->transaction, $this->memoKeys[$source->id()] ?? '');

        // A state this attempt already read (the dynamic catalog) is newer than a request memo.
        if ($memo === null || $memo->subjectRevision() === null || isset($this->states[$source->id()])) {
            return null;
        }

        return $memo;
    }

    /**
     * @internal
     *
     * @param  array<string, list<Grant|RoleContribution>>  $hits
     */
    public function acceptBatchMemo(DatabaseSource $source, StateToken $memo, array $hits): void
    {
        $this->states[$source->id()] = $memo;
        $this->batch->rememberSlices($hits);
    }

    /** @internal */
    public function observeBatch(Source $source, StateToken $state): void
    {
        $this->observe($source, $state);
    }

    /** @return list<Grant|RoleContribution> */
    private function databaseItems(DatabaseSource $source, AccessRequest $request, EvaluationFrame $frame): array
    {
        $scopes = $this->batch->scopes();

        if ($scopes === null) {
            [$state, $snapshot] = $source->materializeAssignments($this->sessions[$source->id()], $frame, $request->subject(), $frame->sourceScopes(), $this->unread($source));
            $this->observe($source, $state);

            return [...$snapshot['grants'], ...$snapshot['roles']];
        }

        $failure = $this->batch->failure($source->id());

        if ($failure !== null) {
            // One failed batch read fails every request of the group; it is not read again per request.
            throw $failure;
        }
        $state = $this->keyState($source, $request, $frame);
        $cache = $this->cacheBuffer->active($this->transaction);
        $salt = $cache === null ? [] : $this->cacheBuffer->saltDimensions($frame->withState($state));
        $authority = $this->authorityOf($source);
        $key = $this->cacheBuffer->keyAt($state, $source, $authority, $request, $frame, $salt);
        $slice = $this->batch->slice($key);

        if ($slice !== null) {
            return $slice;
        }
        $items = $cache?->get($key, $frame->panel(), $source->volatility(), true, $frame->now());

        if ($items !== null) {
            if ($state instanceof StateToken) {
                $this->observe($source, $state);
            }

            return $this->batch->rememberSlice($key, $items);
        }

        if (! $this->batch->hasAssignments($source->id())) {
            $salts = [];

            if ($cache !== null) {
                foreach ($this->batch->frames() as $candidate) {
                    $salts[spl_object_id($candidate)] = $candidate === $frame ? $salt : $this->cacheBuffer->saltDimensions($candidate->withState($state));
                }
                $salts[spl_object_id($frame)] = $salt;
            }

            try {
                [$observed, $snapshot] = $source->materializeAssignments($this->sessions[$source->id()], $frame, $request->subject(), $scopes, $this->unread($source));
            } catch (ConsistencyException $error) {
                $this->batch->fail($source->id(), $error);

                throw $error;
            }
            $this->observe($source, $observed);
            $this->batch->accept($source->id(), $frame->panel()->id(), $scopes, $snapshot);
            // Host dimensions may depend on the state, so they only qualify this snapshot if it observed the same state.
            $this->batch->recordSalts($source->id(), $state instanceof StateToken && $state->equals($observed) ? $salts : []);

            $state = $observed;
        }
        $items = $this->batch->assignmentsFor($source->id(), $frame);

        if ($cache !== null && $this->batch->saltMatches($source->id(), $frame, $salt)) {
            $entry = $this->cacheBuffer->publication($source, $authority, $request, $frame, $state, $salt, $items);
            $this->cacheBuffer->stage($entry);
            $this->batch->rememberSlice($entry['key'], $items);
        }

        return $items;
    }

    private function begin(Source $source): void
    {
        if (! $source instanceof FencesReads || isset($this->stateKeys[$source->id()])) {
            return;
        }

        if ($source instanceof DatabaseSource) {
            $this->sessions[$source->id()] = $this->shared === null ? $source->openReadSession($this->initial)
                : $this->shared->get($source, $this->initial->panel(), $this->initial->reads(), fn (): StorageReadSession => $source->openReadSession($this->initial));
            $this->transaction ??= $this->sessions[$source->id()]->transaction();
        }
        $authority = $source instanceof DatabaseSource
            ? [$this->sessions[$source->id()]->authorityIdentity(), $this->sessions[$source->id()]->handleIdentity()]
            : [$source::class];
        // DB panel_state covers all tenants; a custom state(panel, tenant) may partition its revision.
        $partition = $source instanceof DatabaseSource ? null : $this->initial->scope()->tenant;
        $key = IdentityCodec::digest([$this->initial->panel()->id(), $this->initial->state()->fingerprint(),
            $this->initial->panel()->settings()->cacheGeneration(), $partition, $source::class, $source->id(),
            $this->initial->reads()->value, $authority]);
        $this->stateKeys[$source->id()] = $key;

        if ($source instanceof DatabaseSource) {
            // The observed state of the database source is read with the subject's revision when a key needs it.
            return;
        }
        $memo = $this->cacheBuffer->memoized($this->initial, $this->transaction, $key);

        // Without a cache no lookup needs the state before the read: the materialization reads it.
        if ($memo !== null) {
            $this->states[$source->id()] = $memo;
        } elseif ($this->cacheBuffer->cache() !== null) {
            $this->states[$source->id()] = $this->fresh[$source->id()] = $this->readState($source);
        }
    }

    /** A state read on the source's session by this attempt and not yet used as the start of a read fence. */
    private function unread(Source $source): ?StateToken
    {
        $state = $this->fresh[$source->id()] ?? null;
        unset($this->fresh[$source->id()]);

        return $state;
    }

    private function authorityOf(Source $source): string
    {
        return $source instanceof DatabaseSource ? $this->sessions[$source->id()]->authorityIdentity() : $source::class;
    }

    /**
     * The state for a contribution lookup. The database source observes the panel state and subject revision in
     * one statement, and the decision reports that observed state, also on a cache hit.
     */
    private function keyState(Source $source, AccessRequest $request, EvaluationFrame $frame): StateToken|CodeStateToken
    {
        if ($source instanceof DatabaseSource && ($this->states[$source->id()] ?? null)?->subjectRevision() === null) {
            $this->begin($source);
            $memoKey = $this->memoKeys[$source->id()] = IdentityCodec::digest([$this->stateKeys[$source->id()], $request->subject()]);
            // A state this attempt already read (the dynamic catalog) is newer than a request memo.
            $state = (isset($this->states[$source->id()]) ? null : $this->cacheBuffer->memoized($this->initial, $this->transaction, $memoKey))
                ?? ($this->fresh[$source->id()] = $source->readObserved($this->sessions[$source->id()], $this->initial, $request->subject()));

            if (isset($this->observed[$source->id()])) {
                $this->observe($source, $state);
            } else {
                $this->states[$source->id()] = $state;
            }
        } elseif ($source instanceof FencesReads && ! isset($this->states[$source->id()])) {
            $state = $this->fresh[$source->id()] = $this->readState($source);

            if (isset($this->observed[$source->id()])) {
                $this->observe($source, $state);
            } else {
                $this->states[$source->id()] = $state;
            }
        }

        return $this->states[$source->id()] ?? $frame->state();
    }

    /**
     * Records the state a source was materialized at. Two reads of one source in one attempt (the dynamic catalog,
     * then the contributions) must agree, otherwise the attempt fails with ConsistencyException (a bounded
     * consistency_error, nothing runs again). For the database source they agree when incarnation and epoch are
     * equal: definitions change only with the epoch, and a grant of another subject moves the version alone. Another
     * FencesReads source is opaque, so its states must be equal.
     */
    private function observe(Source $source, StateToken $state): void
    {
        $previous = $this->observed[$source->id()] ?? null;

        if ($previous !== null && ! ($source instanceof DatabaseSource ? self::sameEpoch($previous, $state) : $previous->equals($state))) {
            throw new ConsistencyException('The source changed between two reads of one operation.');
        }
        $this->observed[$source->id()] = $state;
        $this->states[$source->id()] = $state;
    }

    private static function sameEpoch(StateToken $a, StateToken $b): bool
    {
        return $a->storageId() === $b->storageId() && $a->panel() === $b->panel() && $a->incarnation() === $b->incarnation()
            && $a->epoch() === $b->epoch() && $a->generation() === $b->generation() && $a->fingerprint() === $b->fingerprint();
    }

    /**
     * A bounded fence around one read of a source that is not the database source: the state before, the read, the
     * state after; up to three attempts, then ConsistencyException. Only the source read repeats.
     *
     * @template T
     *
     * @param  Closure(EvaluationFrame): T  $read
     * @return array{T, ?string} the materialization and its verified catalog revision
     */
    private function fenced(Source $source, Closure $read, ?EvaluationFrame $frame = null): array
    {
        $earlier = $source instanceof FencesReads ? $this->unread($source) : null;
        [$result, $before, $revision] = self::fencedExternal(
            $source,
            $this->initial->panel(),
            $this->initial->scope()->tenant,
            $frame ?? $this->initial,
            $read,
            $earlier,
        );

        if ($before !== null) {
            $this->observe($source, $before);
        }

        return [$result, $revision];
    }

    /**
     * @internal
     *
     * @template T
     *
     * @param  Closure(EvaluationFrame): T  $read
     * @return array{T, ?StateToken, ?string}
     */
    public static function fencedExternalBatch(
        Source $source,
        Panel $panel,
        TenantRef $tenant,
        EvaluationFrame $contextBase,
        Closure $read,
    ): array {
        return self::fencedExternal($source, $panel, $tenant, $contextBase, $read);
    }

    /**
     * Shared three-attempt fence over a non-database source's state token and dynamic-role catalog revision.
     *
     * @template T
     *
     * @param  Closure(EvaluationFrame): T  $read
     * @return array{T, ?StateToken, ?string}
     */
    private static function fencedExternal(
        Source $source,
        Panel $panel,
        TenantRef $tenant,
        EvaluationFrame $contextBase,
        Closure $read,
        ?StateToken $earlier = null,
    ): array {
        if (! $source instanceof FencesReads && ! $source instanceof DynamicRoleSource) {
            return [$read($contextBase), null, null];
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $before = $source instanceof FencesReads
                ? ($attempt === 0 && $earlier !== null ? $earlier : $source->state($panel, $tenant))
                : null;
            $context = $before === null ? $contextBase : $contextBase->withState($before);
            $revision = $source instanceof DynamicRoleSource ? (string) $source->catalogRevision($context) : null;
            $result = $read($context);

            $stateUnchanged = ! ($source instanceof FencesReads)
                || ($before !== null && $before->equals($source->state($panel, $tenant)));
            $revisionUnchanged = ! ($source instanceof DynamicRoleSource) || $revision === (string) $source->catalogRevision($context);

            if ($stateUnchanged && $revisionUnchanged) {
                return [$result, $before, $revision];
            }
        }

        throw new ConsistencyException('Source authority changed during all three read attempts.');
    }

    /** @return list<Grant|RoleContribution> */
    private static function external(Source $source, AccessRequest $request, EvaluationFrame $frame, ?Trace $trace): array
    {
        $items = [];

        if ($source instanceof ProvidesGrants) {
            foreach (Narrow::iterable($source->grants($request->subject(), $frame->sourceScopes(), $frame)) as $item) {
                if (! $item instanceof Grant) {
                    throw new InvalidSourceContributionException('Unexpected direct grant contribution type.');
                }
                PermissionGrammar::assertPattern($item->pattern->local());
                // Capture declared secrets before advancing a potentially throwing lazy iterator.
                $trace?->contribution($item, $source::class);
                $items[] = $item;
            }
        }

        if ($source instanceof ProvidesRoleGrants) {
            foreach (Narrow::iterable($source->roleGrants($request->subject(), $frame->sourceScopes(), $frame)) as $item) {
                if (! $item instanceof RoleContribution) {
                    throw new InvalidSourceContributionException('Unexpected role contribution type.');
                }
                $trace?->contribution($item, $source::class);
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function localCompiledKey(EvaluationFrame $frame): string
    {
        $panel = $frame->panel()->id();
        $tenant = $frame->scope()->tenant->key();
        $fingerprint = $frame->state()->fingerprint();

        return strlen($panel).':'.$panel.'|'.strlen($tenant).':'.$tenant.'|'.strlen($fingerprint).':'.$fingerprint.'|'.$frame->now()->format('U.u');
    }

    /** @param list<string> $sourceKeys */
    private static function compositeCompiledKey(array $sourceKeys, EvaluationFrame $frame): string
    {
        $panel = $frame->panel()->id();
        $tenant = $frame->scope()->tenant->key();
        $fingerprint = $frame->state()->fingerprint();

        return strlen($panel).':'.$panel.'|'.strlen($tenant).':'.$tenant.'|'.strlen($fingerprint).':'.$fingerprint.'|'.implode('|', $sourceKeys);
    }

    private function readState(FencesReads $source): StateToken
    {
        return $source instanceof DatabaseSource ? $source->readState($this->sessions[$source->id()], $this->initial)
            : $source->state($this->initial->panel(), $this->initial->scope()->tenant);
    }
}
