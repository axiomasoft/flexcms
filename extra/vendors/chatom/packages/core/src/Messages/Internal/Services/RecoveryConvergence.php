<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Messages\Internal\Data\RecoveryNotice;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * Applies a snapshot, then only notices whose revision or position is newer
 * than that snapshot. Arrival order and duplicates do not restore older state.
 */
#[Internal]
final class RecoveryConvergence
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<RecoveryNotice>  $notices
     * @return array<string, mixed>
     */
    public function project(array $snapshot, array $notices): array
    {
        $messages = [];

        foreach (is_array($snapshot['messages'] ?? null) ? $snapshot['messages'] : [] as $row) {
            if (is_array($row) && isset($row['id'])) {
                $messages[Values::string($row['id'])] = Values::record($row);
            }
        }

        $members = [];

        foreach (is_array($snapshot['members'] ?? null) ? $snapshot['members'] : [] as $row) {
            if (is_array($row) && isset($row['user_id'])) {
                $members[Values::string($row['user_id'])] = Values::record($row);
            }
        }

        $removed = array_fill_keys(Values::strings($snapshot['removed_member_ids'] ?? []), true);
        $reactions = [];

        foreach (is_array($snapshot['reactions'] ?? null) ? $snapshot['reactions'] : [] as $row) {
            if (is_array($row) && isset($row['message_id'], $row['user_id'], $row['emoji'])) {
                $reactions[Values::string($row['message_id']).'|'.Values::string($row['user_id']).'|'.Values::string($row['emoji'])] = Values::record($row);
            }
        }

        $high = Values::integer($snapshot['high_position'] ?? 0);

        foreach ($notices as $notice) {
            if (str_starts_with($notice->family, 'presence.') || str_starts_with($notice->family, 'typing.')) {
                continue;
            }

            if (str_starts_with($notice->family, 'message.')) {
                $this->applyMessage($messages, $notice, $high);

                continue;
            }

            if (str_starts_with($notice->family, 'member.')) {
                $this->applyMember($members, $removed, $notice);

                continue;
            }

            if ($notice->family === 'reaction.added' && $this->newerThanSnapshot($notice, $messages)) {
                $key = $notice->entityId.'|'.Values::string($notice->fields['user_id'] ?? '').'|'.Values::string($notice->fields['emoji'] ?? '');
                $reactions[$key] = [
                    'message_id' => $notice->entityId,
                    'user_id' => Values::string(Values::string($notice->fields['user_id'] ?? '')),
                    'emoji' => Values::string(Values::string($notice->fields['emoji'] ?? '')),
                ];
            }

            if ($notice->family === 'reaction.removed' && $this->newerThanSnapshot($notice, $messages)) {
                $key = $notice->entityId.'|'.Values::string($notice->fields['user_id'] ?? '').'|'.Values::string($notice->fields['emoji'] ?? '');
                unset($reactions[$key]);
            }
        }

        $snapshot['messages'] = array_values($messages);
        $snapshot['members'] = array_values($members);
        $snapshot['removed_member_ids'] = array_keys($removed);
        $snapshot['reactions'] = array_values($reactions);

        return $snapshot;
    }

    /**
     * @param  array<string, array<string, mixed>>  $messages
     */
    private function applyMessage(array &$messages, RecoveryNotice $notice, int $high): void
    {
        $current = $messages[$notice->entityId] ?? null;
        $currentRevision = is_array($current) ? Values::integer($current['revision'] ?? 0) : 0;

        if ($notice->revision !== null && $notice->revision <= $currentRevision) {
            return;
        }

        if ($notice->family === 'message.sent' && $current === null && $notice->position !== null && $notice->position <= $high) {
            return;
        }

        if ($notice->family === 'message.deleted') {
            $messages[$notice->entityId] = [
                'id' => $notice->entityId,
                'position' => $notice->position ?? (is_array($current) ? $current['position'] : null),
                'revision' => $notice->revision ?? ($currentRevision + 1),
                'visible' => false,
                'deleted' => true,
                'body' => null,
                'content' => null,
            ];

            return;
        }

        if ($current === null && $notice->family !== 'message.sent' && $notice->family !== 'message.edited') {
            return;
        }

        $base = is_array($current) ? $current : [
            'id' => $notice->entityId,
            'position' => $notice->position,
            'visible' => true,
            'deleted' => false,
            'body' => null,
            'content' => null,
        ];
        $base['revision'] = $notice->revision ?? $currentRevision;

        if (array_key_exists('body', $notice->fields)) {
            $base['body'] = $notice->fields['body'];
        }

        if ($notice->position !== null) {
            $base['position'] = $notice->position;
        }

        $messages[$notice->entityId] = $base;
    }

    /**
     * @param  array<string, array<string, mixed>>  $members
     * @param  array<string, true>  $removed
     */
    private function applyMember(array &$members, array &$removed, RecoveryNotice $notice): void
    {
        $currentRevision = Values::integer($members[$notice->entityId]['revision'] ?? 0);

        if ($notice->revision !== null && $notice->revision <= $currentRevision) {
            return;
        }

        if ($notice->family === 'member.removed') {
            unset($members[$notice->entityId]);
            $removed[$notice->entityId] = true;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $messages
     */
    private function newerThanSnapshot(RecoveryNotice $notice, array $messages): bool
    {
        if ($notice->revision === null) {
            return true;
        }

        $message = $messages[$notice->entityId] ?? null;

        if (! is_array($message)) {
            return true;
        }

        return $notice->revision > Values::integer($message['revision'] ?? 0);
    }
}
