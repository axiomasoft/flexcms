<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Contracts\Sources\BatchesGrants;
use AzGuard\Contracts\Sources\BatchesRoleGrants;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Internal\StorageReadSession;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal Coordinates batched database reads for DecisionSets: groups attempts by physical PDO handle and
 * initializer context, short-circuits request-memo hits, executes shared snapshots, and stores per-request slices.
 */
#[Internal]
final class BatchReadCoordinator
{
    /** @var list<AccessScope>|null */
    private ?array $scopes = null;

    /** @var array<string, list<Grant|RoleContribution>> */
    private array $assignments = [];

    /** @var list<EvaluationFrame> */
    private array $frames = [];

    /** @var array<string, array<int, array<string, string>>> salt captured before batch assignment reads, by source and frame */
    private array $salts = [];

    /** @var array<string, list<Grant|RoleContribution>> */
    private array $slices = [];

    /** @var array<string, Throwable> */
    private array $failures = [];

    /** @var array<string, ?string> */
    private array $revisions = [];

    /** @param list<AccessScope> $scopes */
    public function configure(array $scopes): void
    {
        $unique = [];
        foreach ($scopes as $scope) {
            $unique[IdentityCodec::compose([$scope])] = $scope;
        }
        $this->scopes = array_values($unique);
    }

    public function isActive(): bool
    {
        return $this->scopes !== null;
    }

    /** @return list<AccessScope>|null */
    public function scopes(): ?array
    {
        return $this->scopes;
    }

    public function clearFrames(): void
    {
        $this->frames = [];
    }

    /** @param list<EvaluationFrame> $frames */
    public function setFrames(array $frames): void
    {
        $this->frames = $frames;
    }

    /** @return list<EvaluationFrame> */
    public function frames(): array
    {
        return $this->frames;
    }

    public function failure(string $sourceId): ?Throwable
    {
        return $this->failures[$sourceId] ?? null;
    }

    public function fail(string $sourceId, Throwable $error): void
    {
        $this->failures[$sourceId] = $error;
    }

    /** @return list<Grant|RoleContribution>|null */
    public function slice(string $key): ?array
    {
        return $this->slices[$key] ?? null;
    }

    /**
     * @param  list<Grant|RoleContribution>  $items
     * @return list<Grant|RoleContribution>
     */
    public function rememberSlice(string $key, array $items): array
    {
        return $this->slices[$key] = $items;
    }

    /** @param array<string, list<Grant|RoleContribution>> $slices */
    public function rememberSlices(array $slices): void
    {
        $this->slices = [...$this->slices, ...$slices];
    }

    public function hasAssignments(string $sourceId): bool
    {
        return array_key_exists($sourceId, $this->assignments);
    }

    /** @return list<Grant|RoleContribution> */
    public function assignmentsFor(string $sourceId, EvaluationFrame $frame): array
    {
        $accepted = $frame->sourceScopes();
        $items = [];

        foreach ($this->assignments[$sourceId] as $item) {
            if (EvaluationFrame::scopeIn($item->scope, $accepted)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @param  array{grants: list<Grant>, roles: list<RoleContribution>}  $snapshot
     */
    public function accept(string $sourceId, string $panel, array $scopes, array $snapshot): void
    {
        $consumed = array_flip(array_map(static fn (AccessScope $scope): string => IdentityCodec::compose([$scope]), $scopes));
        $items = [];
        foreach ([...$snapshot['grants'], ...$snapshot['roles']] as $item) {
            if (($item instanceof Grant && $item->pattern->panel() !== $panel)
                || ($item->role !== null && $item->role->panel() !== $panel)
                || ! isset($consumed[IdentityCodec::compose([$item->scope])])) {
                throw new InvalidSourceContributionException('Batch contribution differs from the consumed scopes.');
            }
            $items[] = $item;
        }
        $this->assignments[$sourceId] = $items;
    }

    /** @param array<int, array<string, string>> $salts */
    public function recordSalts(string $sourceId, array $salts): void
    {
        $this->salts[$sourceId] = $salts;
    }

    /** @param array<string, string> $salt */
    public function saltMatches(string $sourceId, EvaluationFrame $frame, array $salt): bool
    {
        return ($this->salts[$sourceId][spl_object_id($frame)] ?? null) === $salt;
    }

    public function recordRevision(string $sourceId, ?string $revision): void
    {
        $this->revisions[$sourceId] = $revision;
    }

    public function revision(string $sourceId): ?string
    {
        return $this->revisions[$sourceId] ?? null;
    }

    /**
     * One snapshot for a DecisionSet: the database reads of every batch attempt that shares a physical PDO run in
     * one read-only transaction, retaining each logical store's own table prefix: the observed state of each subject,
     * the cache lookups of its requests and the raw rows of the subjects with a miss. Policies and hooks run outside;
     * rows are hydrated after COMMIT. Each attempt then evaluates from what was read, so all its decisions and those
     * of the other subjects match one database state. A failed read fails the attempts of that snapshot; an attempt
     * inside an authority transaction or a test baseline keeps its own read.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $entries
     */
    public static function readMany(array $entries): void
    {
        $plans = [];
        foreach ($entries as [$request, $frame]) {
            $attempt = $frame->readAttempt;

            if ($attempt === null || ! $attempt->batchCoordinator()->isActive()) {
                continue;
            }
            $plans[spl_object_id($attempt)]['attempt'] = $attempt;
            $plans[spl_object_id($attempt)]['requests'][] = [$request, $frame];
        }

        $groups = [];
        foreach ($plans as ['attempt' => $attempt, 'requests' => $requests]) {
            $coordinator = $attempt->batchCoordinator();
            $coordinator->setFrames(array_column($requests, 1));

            foreach ($attempt->databaseSources() as $source) {
                try {
                    $session = $attempt->prepareBatchDatabase($source, $requests[0][0]->subject());

                    if ($session === null || self::servedByMemo($attempt, $source, $requests)) {
                        continue;
                    }
                } catch (Throwable $error) {
                    $coordinator->fail($source->id(), $error);

                    continue;
                }
                // A PDO can host only one snapshot at a time, and distinct initializer contexts
                // require sequential snapshots on that handle so transaction-local state never bleeds.
                $groups[$session->handleIdentity()."\0".$session->contextIdentity()][] = [$attempt, $source, $requests[0][0]->subject(), $requests];
            }
        }

        foreach ($groups as $members) {
            self::readSnapshotGroup($members);
        }

        $externalGroups = [];
        foreach ($plans as ['attempt' => $attempt, 'requests' => $requests]) {
            $coordinator = $attempt->batchCoordinator();

            foreach ($attempt->batchedExternalSources() as $source) {
                if ($coordinator->hasAssignments($source->id())) {
                    continue;
                }
                $initial = $attempt->initialFrame();
                $groupKey = spl_object_id($source)."\0".$initial->panel()->id()."\0".$initial->scope()->tenant->key()."\0".$initial->reads()->value;
                $externalGroups[$groupKey][] = [$attempt, $source, $requests[0][0]->subject(), $requests];
            }
        }

        foreach ($externalGroups as $members) {
            self::readExternalBatchGroup($members);
        }
    }

    /**
     * Executes one batched read across all attempts sharing a custom BatchesGrants / BatchesRoleGrants source,
     * panel, tenant, and read mode, fencing state and dynamic catalog revisions when supported.
     *
     * @param  non-empty-list<array{ReadAttempt, Source, SubjectRef, non-empty-list<array{AccessRequest, EvaluationFrame}>}>  $members
     */
    private static function readExternalBatchGroup(array $members): void
    {
        [$firstAttempt, $source] = $members[0];
        $initial = $firstAttempt->initialFrame();
        $panel = $initial->panel();
        $tenant = $initial->scope()->tenant;

        /** @var array<string, SubjectRef> $subjectsByKey */
        $subjectsByKey = [];
        /** @var array<string, AccessScope> $scopesByKey */
        $scopesByKey = [];

        foreach ($members as [$attempt, , $subject]) {
            $subjectsByKey[$subject->key()] = $subject;
            foreach ($attempt->batchCoordinator()->scopes() ?? [] as $scope) {
                $scopesByKey[IdentityCodec::compose([$scope])] = $scope;
            }
        }

        $subjects = array_values($subjectsByKey);
        $allScopes = array_values($scopesByKey);

        try {
            [[$grantsBySubject, $rolesBySubject, $saltsByMember], $before, $revision] = ReadAttempt::fencedExternalBatch(
                $source,
                $panel,
                $tenant,
                $initial,
                static function (EvaluationFrame $context) use ($source, $subjects, $allScopes, $members): array {
                    $saltsByMember = [];
                    $contextState = $context->state();
                    foreach ($members as $n => [$attempt, , , $requests]) {
                        $cacheBuffer = $attempt->cacheBuffer();

                        if ($cacheBuffer->cache() !== null) {
                            $salts = [];
                            foreach ($requests as [, $frame]) {
                                $salts[spl_object_id($frame)] = $cacheBuffer->saltDimensions(
                                    $contextState instanceof StateToken ? $frame->withState($contextState) : $frame,
                                );
                            }
                            $saltsByMember[$n] = $salts;
                        }
                    }

                    $grantsBySubject = [];

                    if ($source instanceof BatchesGrants) {
                        foreach ($source->grantsMany($subjects, $allScopes, $context) as $subjectKey => $items) {
                            $list = [];
                            foreach (Narrow::iterable($items) as $item) {
                                if (! $item instanceof Grant) {
                                    throw new InvalidSourceContributionException('Unexpected direct grant contribution type.');
                                }
                                PermissionGrammar::assertPattern($item->pattern->local());
                                $list[] = $item;
                            }
                            $grantsBySubject[$subjectKey] = $list;
                        }
                    } elseif ($source instanceof ProvidesGrants) {
                        foreach ($subjects as $subject) {
                            $list = [];
                            foreach (Narrow::iterable($source->grants($subject, $allScopes, $context)) as $item) {
                                if (! $item instanceof Grant) {
                                    throw new InvalidSourceContributionException('Unexpected direct grant contribution type.');
                                }
                                PermissionGrammar::assertPattern($item->pattern->local());
                                $list[] = $item;
                            }
                            $grantsBySubject[$subject->key()] = $list;
                        }
                    }

                    $rolesBySubject = [];

                    if ($source instanceof BatchesRoleGrants) {
                        foreach ($source->roleGrantsMany($subjects, $allScopes, $context) as $subjectKey => $items) {
                            $list = [];
                            foreach (Narrow::iterable($items) as $item) {
                                if (! $item instanceof RoleContribution) {
                                    throw new InvalidSourceContributionException('Unexpected role contribution type.');
                                }
                                $list[] = $item;
                            }
                            $rolesBySubject[$subjectKey] = $list;
                        }
                    } elseif ($source instanceof ProvidesRoleGrants) {
                        foreach ($subjects as $subject) {
                            $list = [];
                            foreach (Narrow::iterable($source->roleGrants($subject, $allScopes, $context)) as $item) {
                                if (! $item instanceof RoleContribution) {
                                    throw new InvalidSourceContributionException('Unexpected role contribution type.');
                                }
                                $list[] = $item;
                            }
                            $rolesBySubject[$subject->key()] = $list;
                        }
                    }

                    return [$grantsBySubject, $rolesBySubject, $saltsByMember];
                },
            );
        } catch (Throwable $error) {
            foreach ($members as [$attempt]) {
                $attempt->batchCoordinator()->fail($source->id(), $error);
            }

            return;
        }

        foreach ($members as $n => [$attempt, , $subject]) {
            $coordinator = $attempt->batchCoordinator();

            try {
                if ($before !== null) {
                    $attempt->observeBatch($source, $before);
                }
                $coordinator->accept(
                    $source->id(),
                    $panel->id(),
                    $allScopes,
                    [
                        'grants' => $grantsBySubject[$subject->key()] ?? [],
                        'roles' => $rolesBySubject[$subject->key()] ?? [],
                    ],
                );
                $coordinator->recordRevision($source->id(), $revision);
                $coordinator->recordSalts($source->id(), $saltsByMember[$n] ?? []);
            } catch (Throwable $error) {
                $coordinator->fail($source->id(), $error);
            }
        }
    }

    /**
     * Executes one read-only snapshot transaction across all batch members sharing a PDO handle and context,
     * then hydrates raw rows after commit.
     *
     * @param  non-empty-list<array{ReadAttempt, DatabaseSource, SubjectRef, non-empty-list<array{AccessRequest, EvaluationFrame}>}>  $members
     */
    private static function readSnapshotGroup(array $members): void
    {
        $session = $members[0][0]->sessionFor($members[0][1]);
        $participants = array_map(static fn (array $member): StorageReadSession => $member[0]->sessionFor($member[1]), $members);

        try {
            $read = $session->snapshot(static function () use ($members): array {
                // One statement per source and subject type for all observed states, not one per subject.
                [$entries, $sources] = [[], []];
                foreach ($members as $n => [$attempt, $source, $subject]) {
                    $initial = $attempt->initialFrame();
                    $group = spl_object_id($source)."\0".$initial->reads()->value;
                    $entries[$group][$n] = [$initial, $subject];
                    $sources[$group] = $source;
                }
                $states = [];
                foreach ($entries as $id => $byMember) {
                    $n = array_key_first($byMember);
                    $memberSession = $members[$n][0]->sessionFor($members[$n][1]);
                    $states += $sources[$id]->readObservedMany($memberSession, $byMember);
                }

                [$seen, $missing, $fetched] = [[], [], []];
                foreach ($members as $n => [$attempt, $source, $subject, $requests]) {
                    $observed = $states[$n];
                    $hits = [];
                    $salts = [];
                    $cacheBuffer = $attempt->cacheBuffer();
                    $cache = $cacheBuffer->cache();
                    $miss = $cache === null;
                    $authority = $attempt->sessionFor($source)->authorityIdentity();

                    if ($cache !== null) {
                        foreach ($requests as [$request, $frame]) {
                            $salt = $salts[spl_object_id($frame)] = $cacheBuffer->saltDimensions($frame->withState($observed));
                            $key = $cacheBuffer->keyAt($observed, $source, $authority, $request, $frame, $salt);
                            $items = $cache->get($key, $frame->panel(), $source->volatility(), true, $frame->now());
                            $miss = $miss || $items === null;

                            if ($items !== null) {
                                $hits[$key] = $items;
                            }
                        }
                    }
                    $seen[$n] = [$observed, $hits, $salts];

                    if ($miss) {
                        $initial = $attempt->initialFrame();
                        // Subjects of one source, panel and scope list share their raw reads.
                        $group = IdentityCodec::digest([spl_object_id($source), $initial->panel()->id(), $initial->reads()->value, $attempt->batchCoordinator()->scopes() ?? []]);
                        $missing[$group][$n] = $subject;
                    }
                }

                foreach ($missing as $byMember) {
                    $n = array_key_first($byMember);
                    [$attempt, $source] = $members[$n];
                    $fetched += $source->assignmentRowsMany($attempt->sessionFor($source), $attempt->initialFrame(), $byMember, $attempt->batchCoordinator()->scopes() ?? []);
                }

                $read = [];
                foreach ($seen as $n => [$observed, $hits, $salts]) {
                    $read[$n] = [$observed, $hits, $salts, $fetched[$n] ?? null];
                }

                return $read;
            }, $participants);
        } catch (Throwable $error) {
            foreach ($members as [$attempt, $source]) {
                $attempt->batchCoordinator()->fail($source->id(), $error);
            }

            return;
        }

        foreach ($members as $n => [$attempt, $source, $subject]) {
            [$observed, $hits, $salts, $rows] = $read[$n];
            $coordinator = $attempt->batchCoordinator();

            try {
                if ($rows instanceof Throwable) {
                    throw $rows;
                }
                $attempt->observeBatch($source, $observed);
                $coordinator->rememberSlices($hits);

                if ($rows !== null) {
                    $initial = $attempt->initialFrame();
                    $coordinator->accept(
                        $source->id(),
                        $initial->panel()->id(),
                        $coordinator->scopes() ?? [],
                        $source->hydrateAssignments($attempt->sessionFor($source), $initial, $subject, $rows),
                    );
                    $coordinator->recordSalts($source->id(), $salts);
                }
            } catch (Throwable $error) {
                $coordinator->fail($source->id(), $error);
            }
        }
    }

    /**
     * With `state_refresh = request`, a subject whose observed state this request already read and whose every
     * request hits the cache under it needs no read at all: the relaxed mode of the panel, as for a single check.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $requests
     */
    private static function servedByMemo(ReadAttempt $attempt, DatabaseSource $source, array $requests): bool
    {
        $memo = $attempt->batchMemo($source);
        $cacheBuffer = $attempt->cacheBuffer();
        $cache = $cacheBuffer->cache();

        if ($memo === null || $cache === null) {
            return false;
        }
        $authority = $attempt->sessionFor($source)->authorityIdentity();
        $hits = [];
        foreach ($requests as [$request, $frame]) {
            $key = $cacheBuffer->keyAt($memo, $source, $authority, $request, $frame, $cacheBuffer->saltDimensions($frame->withState($memo)));
            $items = $cache->get($key, $frame->panel(), $source->volatility(), true, $frame->now());

            if ($items === null) {
                return false;
            }
            $hits[$key] = $items;
        }
        $attempt->acceptBatchMemo($source, $memo, $hits);

        return true;
    }
}
