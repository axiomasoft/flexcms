<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlMessageSnapshots implements MessageSnapshotReader
{
    public function __construct(private ReadStorage $storage) {}

    public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
    {
        return $this->findMany($space, [$id])[0] ?? null;
    }

    public function findMany(SpaceId $space, array $ids): array
    {
        ReadInputs::bounded($ids, MessageId::class);

        if ($ids === []) {
            return [];
        }

        $keys = ReadStorage::bindings($this->storage->spaces->get($space)->idStrategyKey(), $ids);
        if ($keys === []) {
            return [];
        }

        $rows = $this->storage->query($space, 'messages')->whereIn('id', $keys)->whereNull('deleted_at')->get()->keyBy('id');

        return ReadStorage::orderedSnapshots($rows, $keys, SnapshotMapper::message(...));
    }
}
