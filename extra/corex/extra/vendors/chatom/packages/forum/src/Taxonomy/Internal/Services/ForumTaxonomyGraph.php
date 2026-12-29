<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Services;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * Rejects a taxonomy parent that is the node itself or that closes a cycle.
 * Database checks catch the self-row; this walk catches a longer loop.
 */
#[Internal]
final class ForumTaxonomyGraph
{
    public function assertParent(ForumCategory|ForumTag $node): void
    {
        /** @var int|string|null $key */
        $key = $node->getKey();
        $id = $key === null ? null : (string) $key;
        $parentId = $node->parent_id === null ? null : (string) $node->parent_id;

        if ($parentId === null || $parentId === '') {
            return;
        }

        if ($id !== null && $id !== '' && $parentId === $id) {
            throw ValidationException::withMessages([
                'parent_id' => ['A taxonomy node cannot parent itself.'],
            ]);
        }

        $seen = [];

        if ($id !== null && $id !== '') {
            $seen[$id] = true;
        }

        $current = $parentId;

        while ($current !== null && $current !== '') {
            if (isset($seen[$current])) {
                throw ValidationException::withMessages([
                    'parent_id' => ['A taxonomy parent would close a cycle.'],
                ]);
            }

            $seen[$current] = true;
            $connection = $node->getConnection();
            $query = $node->newQuery()->whereKey($node->getKeyType() === 'int' ? (int) $current : $current);

            if ($connection->getDriverName() === 'mysql') {
                // A locking read sees the parent committed by the previous
                // tree editor even in an older REPEATABLE READ snapshot.
                $query->lockForUpdate();
            }
            $next = $query->value('parent_id');
            $current = $next === null ? null : StoredValue::string($next);
        }
    }
}
