<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

/** Contribution registered through the plugin registrar. */
#[Internal]
final readonly class WebhookPurgeGuard implements MessagePurgeMember
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
    ) {}

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        $query = $this->rows($space, $message);

        if (! $query instanceof Builder) {
            return false;
        }

        // Hold matching terminal rows too: an operator cannot redrive one between veto and erasure.
        if ($this->transactions->connection($space)->transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        foreach ($query->get(['status']) as $row) {
            if (in_array($row->status, WebhookDeliveryStatus::values(WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Leased, WebhookDeliveryStatus::Retryable, WebhookDeliveryStatus::Failed), true)) {
                return true;
            }
        }

        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        if ($this->blocksPurge($space, $message->id)) {
            throw new MessageRejectedException(reason: RejectionCode::PurgeBlocked);
        }
        $query = $this->rows($space, $message->id);

        if (! $query instanceof Builder) {
            return;
        }
        $connection = $query->getConnection();
        $table = $this->spaces->get($space)->table('webhook_deliveries');
        $query->orderBy('id')->lockForUpdate()->chunkById(100, function (iterable $rows) use ($connection, $table): void {
            /** @var array<string, list<int|string>> $buckets */
            $buckets = [];
            foreach ($rows as $row) {
                $possible = $row->attempts > 0 || in_array($row->status, WebhookDeliveryStatus::values(WebhookDeliveryStatus::Delivered, WebhookDeliveryStatus::Dead), true);
                $status = $row->status === WebhookDeliveryStatus::Delivered->value ? WebhookDeliveryStatus::Delivered->value : WebhookDeliveryStatus::Suppressed->value;
                $failureClass = $possible ? 'resource_purged_after_dispatch_possible' : 'resource_purged';
                $buckets[$status."\0".$failureClass][] = $row->id;
            }

            foreach ($buckets as $key => $ids) {
                [$status, $failureClass] = explode("\0", $key, 2);
                $connection->table($table)->whereIn('id', $ids)->update([
                    'payload' => '[]',
                    'last_error' => null,
                    'lease_token' => null,
                    'lease_expires_at' => null,
                    'status' => $status,
                    'failure_class' => $failureClass,
                ]);
            }
        });
    }

    private function rows(SpaceId $space, MessageId $message): ?Builder
    {
        $connection = $this->transactions->connection($space);
        $table = $this->spaces->get($space)->table('webhook_deliveries');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return null;
        }

        return $connection->table($table)->where(static fn (Builder $query): Builder => $query
            ->where('payload->message_id', $message->value)
            ->orWhere(static fn (Builder $nested): Builder => $nested->where('event', 'like', 'message.%')->where('payload->id', $message->value))
            ->orWhere('payload->envelope->data->message_id', $message->value)
            ->orWhere('payload->envelope->data->first_message_id', $message->value)
            ->orWhere('payload->envelope->data->accepted_message_id', $message->value)
            ->orWhere('payload->envelope->data->previous_accepted_message_id', $message->value));
    }
}
