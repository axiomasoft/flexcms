<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Reads;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlChannelSnapshots implements ChannelSnapshotReader
{
    public function __construct(private ReadStorage $storage) {}

    private function validateIds(mixed $ids): void
    {
        if (! is_array($ids) || ! array_is_list($ids) || array_any($ids, static fn (mixed $id): bool => ! $id instanceof ChannelId)) {
            throw new InvalidArgumentException('Channel snapshot batch requires a list of ChannelId values.');
        }
    }

    public function find(SpaceId $space, ChannelId $id): ?ChannelSnapshot
    {
        return $this->findMany($space, [$id])[0] ?? null;
    }

    /**
     * @return list<ChannelSnapshot> */
    public function findMany(SpaceId $space, array $ids): array
    {
        $this->validateIds($ids);

        if (count($ids) > 100) {
            throw new InvalidArgumentException('Channel snapshot batch requires at most 100 ChannelId values.');
        }

        if ($ids === []) {
            return [];
        }

        $keys = ReadStorage::bindings($this->storage->spaces->get($space)->idStrategyKey(), $ids);
        if ($keys === []) {
            return [];
        }

        $rows = $this->storage->query($space, 'channels')->whereIn('id', $keys)->whereNull('deleted_at')->get()->keyBy('id');

        return ReadStorage::orderedSnapshots(
            $rows, $keys, static fn (array $row): ChannelSnapshot => SnapshotMapper::channel($space, $row),
        );
    }
}
