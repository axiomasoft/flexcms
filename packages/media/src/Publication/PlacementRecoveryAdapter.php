<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PlacementRecoveryAdapter implements RestrictionOwner
{
    public function owner(): string
    {
        return 'media';
    }

    public function replay(ConnectionInterface $connection, RecordedRestriction $record): int
    {
        [$kind, $id] = array_pad(explode(':', $record->objectRef, 2), 2, '');
        if ($record->siteId === null || $record->siteId === '' || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('A media restriction requires a site and a placement or source UUID.');
        }

        // Slot names repeat across owners. A use identifies one placement, never a slot.
        $column = match ($kind) {
            'use' => 'id',
            'source' => 'file_id',
            default => throw new InvalidArgumentException('Unknown media restriction target.'),
        };

        return $connection->table('cms_med_placements')
            ->where('installation_id', $record->installationId)
            ->where('site_id', $record->siteId)
            ->where($column, $id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $connection->raw('CURRENT_TIMESTAMP')]);
    }
}
