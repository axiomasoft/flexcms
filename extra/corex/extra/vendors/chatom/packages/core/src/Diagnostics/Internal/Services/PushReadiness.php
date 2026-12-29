<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Notifications\Internal\PushDelivery;
use Chatom\Notifications\Internal\PushFanout;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;
use Throwable;

/** Current-process readiness only. Process inventory and graceful drain require release-owner evidence. */
#[Internal]
final readonly class PushReadiness
{
    public const string CUTOVER = 'Apply ledger/progress and member-watermark schema; verify artifact inventory; run strict doctor and a configured push probe.';

    public function __construct(private DriverSettings $drivers, private SpaceTransactions $transactions, private PluginContributions $plugins, private ChatManager $manager) {}

    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Space $space): array
    {
        $key = $space->driverOverride('push') ?? $this->drivers->push;
        $payload = ['driver_key' => $key, 'delivery_mode' => 'durable',
            'conformance_ready' => false, 'configured_durable_ready' => false, 'writer_fleet_verified' => false,
            'fleet_evidence' => 'External deployment inventory and old-writer graceful-drain receipt required; database inspection cannot verify the fleet.'];

        if ($key === 'null') {
            return [[], [...$payload, 'status' => 'push_disabled']];
        }
        $driverCompatible = true;

        try {
            if ($this->manager->pushDriver($key) instanceof NullPushDriver) {
                return [[], [...$payload, 'status' => 'push_disabled']];
            }
        } catch (Throwable) {
            $driverCompatible = false;
        }
        $schema = $this->transactions->schema($space->spaceId());
        $ledger = $space->table('outbox_deliveries');
        $prerequisites = [
            'driver_compatible' => $driverCompatible,
            'member_watermark' => $schema->hasColumn($space->table('members'), 'notification_join_position'),
            'delivery_ledger' => $schema->hasTable($ledger),
            'delivery_progress' => $schema->hasColumn($ledger, 'progress'),
        ];
        $graph = $this->plugins->graph();
        $prerequisites['handlers_compatible'] = ($graph->deliveries['core.push']->handler ?? null) === PushDelivery::class
            && in_array(1, $graph->deliveries['core.push']->supportedVersions ?? [], true)
            && ($graph->deliveries['core.push.fanout']->handler ?? null) === PushFanout::class
            && in_array(1, $graph->deliveries['core.push.fanout']->supportedVersions ?? [], true);
        $prerequisites['driver_registered'] = $graph->driver('push', $key) !== null;
        $payload['prerequisites'] = $prerequisites;
        $ready = array_all($prerequisites, static fn (bool $ready): bool => $ready);

        return [$ready ? [] : [new DoctorFinding('DOC-PUSH-NOT-READY', Severity::Error, 'DOC-PUSH', 'Configured durable push prerequisites are missing or incompatible.', self::CUTOVER)],
            [...$payload, 'status' => $ready ? 'configured_durable_ready' : 'not_ready', 'configured_durable_ready' => $ready, 'conformance_ready' => $ready]];
    }
}
