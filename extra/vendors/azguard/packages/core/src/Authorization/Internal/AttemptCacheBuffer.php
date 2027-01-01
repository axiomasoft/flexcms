<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Contracts\CacheKeySaltProvider;
use AzGuard\Contracts\NullCacheKeySaltProvider;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Panels\StateRefresh;
use AzGuard\Storage\Internal\AuthorityTransaction;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/**
 * @internal Manages cache-salt dimensions, permission-set cache keys, request-state memo lookups, and pending
 * cache publications for a single ReadAttempt.
 *
 * @phpstan-import-type CompiledContributionIndex from PermissionSetCache
 *
 * @phpstan-type CachePublication array{key: string, source: ProvidesGrants|ProvidesRoleGrants, items: list<Grant|RoleContribution>, context: EvaluationFrame, salt: array<string, string>}
 */
#[Internal]
final class AttemptCacheBuffer
{
    /** @var array<int|string, CachePublication> */
    private array $pending = [];

    /** @var array{key: string, sourceKeys: list<string>, index: CompiledContributionIndex, panel: string, builtAt: DateTimeImmutable}|null */
    private ?array $pendingCompiled = null;

    public function __construct(private readonly ?PermissionSetCache $cache = null) {}

    public function active(?AuthorityTransaction $transaction, bool $bypass = false): ?PermissionSetCache
    {
        return $bypass || $transaction !== null ? null : $this->cache;
    }

    public function cache(): ?PermissionSetCache
    {
        return $this->cache;
    }

    public function memoized(EvaluationFrame $initial, ?AuthorityTransaction $transaction, string $key): ?StateToken
    {
        return $transaction === null && $initial->panel()->settings()->stateRefresh() === StateRefresh::Request
            ? $this->cache?->state($key)
            : null;
    }

    /** @return array<string, string> */
    public function saltDimensions(EvaluationFrame $context): array
    {
        $container = $context->panel()->sourceContainer();

        if (! $container->bound(CacheKeySaltProvider::class)) {
            return [];
        }

        $saltProvider = $container->make(CacheKeySaltProvider::class);

        if ($saltProvider instanceof NullCacheKeySaltProvider) {
            return [];
        }

        $saltDimensions = [];
        foreach ($saltProvider->saltDimensions($context) as $dimension => $value) {
            $saltDimensions['salt:'.$dimension] = $value;
        }
        ksort($saltDimensions, SORT_STRING);

        return $saltDimensions;
    }

    /** @param array<string, string> $salt */
    public function keyAt(
        StateToken|CodeStateToken $state,
        Source $source,
        string $authority,
        AccessRequest $request,
        EvaluationFrame $frame,
        array $salt,
        ?string $revision = null,
    ): string {
        if ($revision !== null) {
            $salt['source:catalog_revision'] = $revision;
        }

        return PermissionSetCache::key(
            $state,
            $request->subject(),
            $frame->scope()->tenant,
            $frame->sourceScopes(),
            $source::class.':'.$source->id(),
            $frame->reads()->value,
            $authority,
            $frame->panel()->settings()->cacheGeneration(),
            $this->cache?->config() ?? $frame->panel()->sourceContainer()->make('config'),
            $salt,
        );
    }

    /**
     * @param  array<string, string>  $salt
     * @param  list<Grant|RoleContribution>  $items
     * @return CachePublication
     */
    public function publication(
        ProvidesGrants|ProvidesRoleGrants $source,
        string $authority,
        AccessRequest $request,
        EvaluationFrame $frame,
        StateToken|CodeStateToken $state,
        array $salt,
        array $items,
        ?string $revision = null,
    ): array {
        return [
            'key' => $this->keyAt($state, $source, $authority, $request, $frame, $salt, $revision),
            'source' => $source,
            'items' => $items,
            'context' => $frame->withState($state),
            'salt' => $salt,
        ];
    }

    /** @param CachePublication $entry */
    public function stage(array $entry): void
    {
        $this->pending[$entry['key']] = $entry;
    }

    /** @param list<CachePublication> $entries */
    public function replacePending(array $entries): void
    {
        $this->pending = $entries;
    }

    /** @param list<CachePublication> $entries */
    public function mergePending(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->pending[$entry['key']] = $entry;
        }
    }

    /**
     * @param  list<string>  $sourceKeys
     * @param  CompiledContributionIndex  $index
     */
    public function stageCompiledIndex(string $key, array $sourceKeys, array $index, string $panel, DateTimeImmutable $builtAt): void
    {
        $this->pendingCompiled = [
            'key' => $key,
            'sourceKeys' => $sourceKeys,
            'index' => $index,
            'panel' => $panel,
            'builtAt' => $builtAt,
        ];
    }

    public function clearPending(): void
    {
        $this->pending = [];
        $this->pendingCompiled = null;
    }

    /**
     * Publishes observed state memos and buffered permission sets once the attempt is confirmed.
     *
     * @param  array<string, string>  $stateKeys
     * @param  array<string, string>  $memoKeys
     * @param  array<string, StateToken>  $states
     */
    public function confirm(bool $publish, ?AuthorityTransaction $transaction, array $stateKeys, array $memoKeys, array $states): void
    {
        if (! $publish || $transaction !== null) {
            $this->clearPending();

            return;
        }

        foreach ($stateKeys as $id => $key) {
            $key = $memoKeys[$id] ?? $key;
            $state = $states[$id] ?? null;

            if ($state !== null && (! isset($memoKeys[$id]) || $state->subjectRevision() !== null)) {
                $this->cache?->rememberState($key, $state);
            }
        }

        foreach ($this->pending as ['key' => $key, 'source' => $source, 'items' => $items, 'context' => $context, 'salt' => $salt]) {
            if ($this->saltDimensions($context) === $salt) {
                $this->cache?->put($key, $context->panel(), $source->volatility(), $source instanceof FencesReads || $source instanceof DynamicRoleSource, $items, $context->now());
            }
        }

        if ($this->pendingCompiled !== null && $this->cache !== null) {
            $pending = $this->pendingCompiled;
            $validUntil = $pending['index']['valid_until'];
            $allPresent = true;

            foreach ($pending['sourceKeys'] as $sourceKey) {
                if (! $this->cache->hasValidSet($sourceKey, $pending['builtAt'])) {
                    $allPresent = false;

                    break;
                }
                $sourceValidUntil = $this->cache->setValidUntil($sourceKey);

                if ($sourceValidUntil !== null && ($validUntil === null || $sourceValidUntil < $validUntil)) {
                    $validUntil = $sourceValidUntil;
                }
            }

            if ($allPresent) {
                $this->cache->rememberCompiledIndex($pending['key'], $pending['index'], $pending['panel'], $pending['builtAt'], $validUntil);
            }
        }

        $this->pending = [];
        $this->pendingCompiled = null;
    }
}
