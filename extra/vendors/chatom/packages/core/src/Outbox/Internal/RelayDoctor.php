<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Signals;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

/** A tenant's own heartbeat is required; a healthy central poller proves nothing about it. */
#[Internal]
final readonly class RelayDoctor
{
    public function __construct(
        private RelayHeartbeat $heartbeat,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private PluginContributions $plugins,
        private RelayTenant $tenants,
    ) {}

    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Space $space): array
    {
        $heartbeat = $this->heartbeat->read($space);
        $qualified = $heartbeat !== null && $heartbeat['explicit_mode'] && time() - $heartbeat['at'] <= 300;
        $findings = $qualified ? [] : [new DoctorFinding('DOC-RELAY-POLLING', Severity::Warning, 'DOC-RELAY',
            'This tenant and space have no recent relay heartbeat with an explicit deployment mode.',
            'Schedule chatom:relay --central, or initialize each tenant in the host scheduler and use --expect-tenant. Run at least every minute.')];
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($this->spaces, $space->spaceId());
        $oldest = null;
        $unsupported = null;
        $due = 0;
        $pending = 0;
        $dead = 0;
        $leased = 0;
        $expiredLeases = 0;
        $oldestLease = null;
        $stale = 0;
        $compiled = $this->compiled();

        $clockNow = null;

        if ($connection->getSchemaBuilder()->hasTable($table)) {
            $clockNow = DeliveryClock::read($connection);
            $now = $clockNow->format('Y-m-d H:i:s');
            $rows = $connection->table($table)->where('originating_space', $space->getId());
            $stats = (clone $rows)->selectRaw(
                'min(case when status in (?, ?, ?) then created_at end) as oldest_at, '
                .'sum(case when status = ? and available_at <= ? then 1 else 0 end) as due_count, '
                .'sum(case when status = ? then 1 else 0 end) as pending_count, '
                .'sum(case when status = ? then 1 else 0 end) as dead_count, '
                .'sum(case when status = ? then 1 else 0 end) as leased_count, '
                .'sum(case when status = ? and leased_until < ? then 1 else 0 end) as expired_lease_count, '
                .'min(case when status = ? and leased_until is not null then leased_until end) as oldest_lease_at',
                [
                    DeliveryRowStatus::Pending->value,
                    DeliveryRowStatus::Leased->value,
                    DeliveryRowStatus::Dead->value,
                    DeliveryRowStatus::Pending->value,
                    $now,
                    DeliveryRowStatus::Pending->value,
                    DeliveryRowStatus::Dead->value,
                    DeliveryRowStatus::Leased->value,
                    DeliveryRowStatus::Leased->value,
                    $now,
                    DeliveryRowStatus::Leased->value,
                ],
            )->first();

            if ($stats !== null) {
                $oldest = $stats->oldest_at;
                $due = Values::integer($stats->due_count ?? 0);
                $pending = Values::integer($stats->pending_count ?? 0);
                $dead = Values::integer($stats->dead_count ?? 0);
                $leased = Values::integer($stats->leased_count ?? 0);
                $expiredLeases = Values::integer($stats->expired_lease_count ?? 0);
                $oldestLease = $stats->oldest_lease_at;
            }

            $unsupported = (clone $rows)
                ->whereIn('status', DeliveryRowStatus::values(DeliveryRowStatus::Pending, DeliveryRowStatus::Dead))
                ->whereNot(fn (Builder $q) => DeliveryLeases::applyCompatible($q, $this->plugins))
                ->min('created_at');
            $stale = $this->staleScope($rows);
        }

        if ($unsupported !== null) {
            $findings[] = new DoctorFinding('DELIVERY_PAYLOAD_VERSION_UNSUPPORTED', Severity::Warning, 'DOC-RELAY',
                'Durable work has no compatible handler in this process.', 'Restore compatible supportedVersions and redrive the same dead row; do not replace the business event.');
        }

        if ($expiredLeases > 0) {
            $findings[] = new DoctorFinding('DOC-RELAY-LEASE', Severity::Warning, 'DOC-RELAY',
                'A leased delivery is past its lease deadline.',
                'Expired leases return to pending on the next chatom:relay run. Do not redrive a leased row.');
        }

        if ($dead > 0) {
            $findings[] = new DoctorFinding('DOC-RELAY-DEAD', Severity::Warning, 'DOC-RELAY',
                'Dead deliveries are waiting for an explicit operator decision.',
                'Inspect with chatom:outbox redrive --id=<delivery-id> (dry-run), then pass --apply only for that same id.');
        }

        if ($stale > 0) {
            $findings[] = new DoctorFinding('DELIVERY_SCOPE_STALE', Severity::Warning, 'DOC-RELAY',
                'A delivery scope does not match the captured tenant, originating space or compatibility contract.',
                'Restore the captured tenant, originating space and compatibility contract, then redrive the same delivery id. Do not substitute a destination.');
        }

        $age = ! is_string($oldest)
            ? 0
            : max(0, $clockNow->getTimestamp() - new DateTimeImmutable($oldest, new DateTimeZone('UTC'))->getTimestamp());
        resolve(Signals::class)->outboxAge($age, $due);

        return [$findings, ['polling_qualified' => $qualified, 'heartbeat' => $heartbeat,
            'oldest_required_at' => $oldest, 'oldest_required_age_seconds' => $age, 'due' => $due, 'oldest_unsupported_at' => $unsupported,
            'pending' => $pending, 'dead' => $dead, 'leased' => $leased, 'expired_leases' => $expiredLeases,
            'oldest_lease_until' => is_string($oldestLease) ? $oldestLease : null, 'stale_scope' => $stale, 'compiled' => $compiled]];
    }

    private function staleScope(Builder $rows): int
    {
        $fingerprint = RelayTenant::fingerprint($this->tenants->current());
        $stale = 0;

        foreach ((clone $rows)->whereIn('status', DeliveryRowStatus::values(DeliveryRowStatus::Pending, DeliveryRowStatus::Leased, DeliveryRowStatus::Dead))->oldest()->limit(500)
            ->get(['scope', 'originating_space', 'consumer_key', 'handler_version', 'destination_key', 'payload']) as $row) {
            if (DeliveryRows::scopeStale($row, $fingerprint)) {
                $stale++;
            }
        }

        return $stale;
    }

    /** @return array{plugins: list<array{id: string, class: string}>, capabilities: list<array{id: string, default_enabled: bool}>, handlers: list<array{consumer: string, owner: string, handler: string, version: int, supported_versions: list<int>}>} */
    private function compiled(): array
    {
        $graph = $this->plugins->graph();
        $plugins = [];

        foreach ($graph->pluginClasses as $id => $class) {
            $plugins[] = ['id' => $id, 'class' => $class];
        }
        usort($plugins, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
        $capabilities = [];

        foreach ($graph->capabilities as $capability) {
            $capabilities[] = ['id' => $capability->id, 'default_enabled' => $capability->defaultEnabled];
        }
        usort($capabilities, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
        $handlers = [];

        foreach ($graph->deliveries as $key => $definition) {
            $handlers[] = [
                'consumer' => $definition->key,
                'owner' => $graph->deliveryOwners[$key] ?? 'core',
                'handler' => $definition->handler,
                'version' => $definition->version,
                'supported_versions' => $definition->supportedVersions,
            ];
        }
        usort($handlers, static fn (array $left, array $right): int => $left['consumer'] <=> $right['consumer']);

        return ['plugins' => $plugins, 'capabilities' => $capabilities, 'handlers' => $handlers];
    }
}
