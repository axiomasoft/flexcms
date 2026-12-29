<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/** @mixin Model */
#[Internal]
trait WritesTaxonomyTree
{
    /** @param array{touch?: bool|null} $options */
    public function save(array $options = []): bool
    {
        // PostgreSQL's existing trigger owns its advisory lock. Acquiring row
        // locks ahead of that lock would invert the order of a raw SQL update.
        if ($this->getConnection()->getDriverName() === 'pgsql') {
            return parent::save($options);
        }

        return resolve(SpaceTransactions::class)->run(SpaceId::from(resolve(ForumSettings::class)->space), function () use ($options): bool {
            // Serialize MySQL model edits before walking any ancestor. SQLite
            // serializes the write; a stale read transaction cannot then commit.
            $this->newQuery()->orderBy('id')->lockForUpdate()->get(['id']);

            return parent::save($options);
        });
    }
}
