<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MessageBatchReader
{
    public function __construct(private SpaceTransactions $transactions) {}

    /** @param list<string> $ids
     * @return list<Message>
     */
    public function findMany(array $ids, Space $space): array
    {
        if ($ids === []) {
            return [];
        }
        $class = $space->model('message');
        /** @var Message $model */
        $model = new $class;
        $model->setTable($space->table('messages'));
        $this->transactions->assertSame(space: $space->spaceId(), model: $model);

        $rows = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach ($model->newQuery()->whereKey($chunk)->get() as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
