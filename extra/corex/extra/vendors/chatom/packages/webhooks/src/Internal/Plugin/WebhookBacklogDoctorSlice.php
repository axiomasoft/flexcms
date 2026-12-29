<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Illuminate\Console\Scheduling\Schedule;
use Packman\Attributes\Internal;

/** Webhook delivery backlog: counts by status, outbox age, deliveries that gave up, and whether the relay is scheduled. */
#[Internal]
final readonly class WebhookBacklogDoctorSlice implements HealthCheck
{
    public function __construct(private Signals $signals, private SpaceTransactions $transactions, private OutboxWriter $outbox) {}

    public function code(): string
    {
        return 'DOC-BACKLOG';
    }

    public function slice(Space $space): array
    {
        $connection = $this->transactions->connection(SpaceId::from($space->getId()));
        $schema = $connection->getSchemaBuilder();
        $deliveries = $space->table('webhook_deliveries');

        if (! $schema->hasTable($deliveries)) {
            return [[new DoctorFinding(
                code: 'DOC-BACKLOG-010',
                severity: Severity::Info,
                slice: 'DOC-BACKLOG',
                message: 'The webhook delivery table does not exist, so the backlog was not counted.',
                remediation: 'Run chatom:schema:sync and migrate.',
            )], ['due' => 0, 'leased' => 0, 'dead' => 0, 'suppressed' => 0, 'outbox_age_seconds' => 0]];
        }

        $now = now()->toDateTimeString();
        $dueStatuses = WebhookDeliveryStatus::values(WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Retryable, WebhookDeliveryStatus::Failed);
        $counts = $connection->table($deliveries)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status IN (?, ?, ?) AND next_retry_at <= ? THEN 1 ELSE 0 END), 0) AS due_count, '
                .'COALESCE(SUM(CASE WHEN status = ? AND lease_expires_at > ? THEN 1 ELSE 0 END), 0) AS leased_count, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS dead_count, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS suppressed_count',
                [
                    ...$dueStatuses,
                    $now,
                    WebhookDeliveryStatus::Leased->value,
                    $now,
                    WebhookDeliveryStatus::Dead->value,
                    WebhookDeliveryStatus::Suppressed->value,
                ],
            )
            ->first();
        $due = is_object($counts) && is_numeric($counts->due_count ?? null) ? (int) $counts->due_count : 0;
        $leased = is_object($counts) && is_numeric($counts->leased_count ?? null) ? (int) $counts->leased_count : 0;
        $dead = is_object($counts) && is_numeric($counts->dead_count ?? null) ? (int) $counts->dead_count : 0;
        $suppressed = is_object($counts) && is_numeric($counts->suppressed_count ?? null) ? (int) $counts->suppressed_count : 0;

        $age = $this->outbox->pendingAgeSeconds($space->spaceId());

        $this->signals->outboxAge(seconds: $age, due: $due);

        $findings = [];

        if ($dead > 0) {
            $findings[] = new DoctorFinding(
                code: 'DOC-BACKLOG-001',
                severity: Severity::Warning,
                slice: 'DOC-BACKLOG',
                message: "{$dead} webhook deliveries gave up after their last retry.",
                remediation: 'Fix the receiving endpoint, then resend them with chatom:webhooks:redrive --identity=<event_id>|<destination_revision> (a dry-run unless you pass --apply).',
            );
        }

        $relayScheduled = $this->relayScheduled();

        $endpoints = $space->table('webhook_endpoints');

        if (! $relayScheduled && $schema->hasTable($endpoints) && $connection->table($endpoints)->where('is_active', true)->exists()) {
            $findings[] = new DoctorFinding(
                code: 'DOC-BACKLOG-002',
                severity: Severity::Warning,
                slice: 'DOC-BACKLOG',
                message: 'Webhook endpoints are active but chatom:relay is not scheduled, so nothing is delivered.',
                remediation: "Schedule it: Schedule::command('chatom:relay')->everyMinute()->withoutOverlapping(), and Schedule::command('chatom:webhooks:retry')->everyMinute()->withoutOverlapping() for retries.",
            );
        }

        return [$findings, [
            'relay_scheduled' => $relayScheduled,
            'due' => $due,
            'leased' => $leased,
            'dead' => $dead,
            'suppressed' => $suppressed,
            'outbox_age_seconds' => $age,
        ]];
    }

    private function relayScheduled(): bool
    {
        // The schedule is only bound once the console kernel defines it; unbound means nothing is scheduled.
        if (! app()->bound(Schedule::class)) {
            return false;
        }

        foreach (resolve(Schedule::class)->events() as $event) {
            if (str_contains($event->command ?? $event->description ?? '', 'chatom:relay')) {
                return true;
            }
        }

        return false;
    }
}
