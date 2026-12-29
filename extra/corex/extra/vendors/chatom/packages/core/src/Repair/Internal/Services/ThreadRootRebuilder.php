<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Repair\Contracts\EnumeratesProjectionTargets;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Data\ScanPage;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\ProjectionCode;
use Packman\Attributes\Internal;

/**
 * PRJ-THREAD-ROOT: messages.thread_root_id of a reply, derived from its parent chain (the top-level ancestor, through
 * soft-deleted ones). Replies stored before roots were written carry none. Only rows with a parent are part of the
 * projection: a top-level row is never written. A chain that cannot be derived (purged or foreign-channel ancestor,
 * cycle, past the walk budget without a stored root to continue from) is listed under `unresolved` by the dry run and
 * refused by apply; see MessageRepository::threadRootOf().
 *
 * A scan lists the replies by id (keyset) up to the highest reply id seen when the scan began; the cursor carries both.
 */
#[Internal]
final readonly class ThreadRootRebuilder implements EnumeratesProjectionTargets, ProjectionRebuilder
{
    public function __construct(
        private SpaceTransactions $transactions,
        private MessageRepository $messages,
    ) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::ThreadRoot;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $drifted = 0;
        $unresolved = [];

        foreach ($ids as $id) {
            $reply = $this->messages->findWithTrashed(id: $id, space: $space->getId());

            if (! $reply instanceof Message || $reply->parent_id === null) {
                continue;
            }

            $expected = $this->messages->threadRootOf(reply: $reply, space: $space->getId());

            if ($expected === null) {
                $unresolved[] = $id;
            } elseif ($this->stored($reply->thread_root_id) !== $expected) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::ThreadRoot,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            reason: $unresolved === [] ? null : 'thread_unresolved',
            extra: $unresolved === [] ? [] : ['unresolved' => $unresolved],
        );
    }

    public function scan(Space $space, RepairScope $scope, int $limit, ?string $cursor): ScanPage
    {
        $query = $this->transactions->connection($space->spaceId())->table($space->table('messages'))->whereNotNull('parent_id');
        [$after, $highWater] = $this->position($cursor);

        if ($highWater === null) {
            // max() is not defined for uuid on PostgreSQL; the newest key by order is.
            $newest = $query->clone()->orderByDesc('id')->value('id');
            $highWater = $newest === null ? '' : Values::string($newest);
        }

        if ($highWater === '') {
            return new ScanPage([], null, '');
        }

        $ids = $query->where('id', '<=', $highWater)
            ->when($after !== null, static fn ($rows) => $rows->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit + 1)
            ->pluck('id')
            ->map(static fn (mixed $id): string => Values::string($id))
            ->values()
            ->all();
        $page = array_slice($ids, 0, $limit);
        $last = $page === [] ? null : $page[array_key_last($page)];

        return new ScanPage(
            ids: $page,
            nextCursor: count($ids) > $limit && $last !== null ? $this->cursorAfter($last, $highWater) : null,
            highWater: $highWater,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $reply = $this->messages->findWithTrashed(id: $id, space: $space->getId());

        if (! $reply instanceof Message) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $connection = $this->transactions->connection($space->spaceId());
        $messages = $space->table('messages');
        $locked = $connection->table($messages)->where('id', $id)->lockForUpdate()->first(['parent_id', 'thread_root_id']);

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        if ($locked->parent_id === null) {
            return;
        }

        $root = $this->messages->threadRootOf(reply: $reply, space: $space->getId())
            ?? throw RepairRefusedException::forMessage('thread_unresolved');

        if ($this->stored($locked->thread_root_id) !== $root) {
            $connection->table($messages)->where('id', $id)->update(['thread_root_id' => $root]);
        }
    }

    private function stored(mixed $root): ?string
    {
        return $root === null ? null : Values::string($root);
    }

    private function cursorAfter(string $id, string $highWater): string
    {
        return rtrim(strtr(base64_encode(json_encode([$id, $highWater], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{0: ?string, 1: ?string} the id to continue after and the high-water mark the scan is bound by */
    private function position(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $parts = $decoded === false ? null : json_decode($decoded, true);

        if (! is_array($parts) || ! array_is_list($parts) || count($parts) !== 2 || ! is_string($parts[0]) || ! is_string($parts[1]) || $parts[1] === '') {
            throw RepairRefusedException::forMessage('invalid_cursor');
        }

        return [$parts[0], $parts[1]];
    }
}
