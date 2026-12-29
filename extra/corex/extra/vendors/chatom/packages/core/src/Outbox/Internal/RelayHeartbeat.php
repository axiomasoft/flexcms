<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Cache\Repository;
use Packman\Attributes\Internal;

/** Host cache persists round-robin position and tenant/space-specific polling coverage. */
#[Internal]
final class RelayHeartbeat
{
    private const int ADVERTISE_THROTTLE_NS = 15_000_000_000;

    /** @var array<string, int|float> */
    private array $advertisedAt = [];

    public function __construct(
        private readonly Repository $cache,
        private readonly RelayTenant $tenants,
        private readonly SpaceDefinitions $spaces,
        private readonly PluginContributions $plugins,
    ) {}

    /** @return list<string> Logical audience order for one physical ledger, rotated across claims. */
    public function origins(Space $owner, string $kind): array
    {
        $table = DeliveryStorage::table($this->spaces, $owner->spaceId());
        $origins = array_values(array_filter($this->spaces->all(), fn (Space $space): bool => $space->connectionName() === $owner->connectionName() && DeliveryStorage::table($this->spaces, $space->spaceId()) === $table));
        $key = 'chatom.relay.origins.'.RelayTenant::fingerprint($this->tenants->current()).'.'.hash('sha256', $owner->connectionName().$table.$kind);
        $offset = Values::integer($this->cache->get($key, 0)) % max(1, count($origins));
        $this->cache->forever($key, ($offset + 1) % max(1, count($origins)));

        return array_map(fn (Space $space): string => $space->getId(), [...array_slice($origins, $offset), ...array_slice($origins, 0, $offset)]);
    }

    /**
     * @param  list<Space>  $spaces
     * @return list<Space>
     */
    public function rotate(array $spaces, string $kind): array
    {
        if ($spaces === []) {
            return [];
        }
        $last = $this->cache->get($this->rotationKey($kind));
        $offset = 0;
        foreach ($spaces as $index => $space) {
            if ($space->getId() === $last) {
                $offset = ($index + 1) % count($spaces);

                break;
            }
        }

        return [...array_slice($spaces, $offset), ...array_slice($spaces, 0, $offset)];
    }

    public function advance(Space $owner, string $kind): void
    {
        $this->cache->forever($this->rotationKey($kind), $owner->getId());
    }

    private function rotationKey(string $kind): string
    {
        return 'chatom.relay.rotation.'.RelayTenant::fingerprint($this->tenants->current()).'.'.$kind;
    }

    public function record(Space $space, bool $explicitMode): void
    {
        $this->cache->put($this->key($space), ['at' => time(), 'explicit_mode' => $explicitMode], 86400);
    }

    /** @param array<string, DeliveryDefinition> $definitions */
    public function advertise(Space $owner, array $definitions): void
    {
        $table = DeliveryStorage::table($this->spaces, $owner->spaceId());
        $throttleKey = implode(':', [
            (string) spl_object_id($this->cache),
            RelayTenant::fingerprint($this->tenants->current()),
            $owner->connectionName(),
            $table,
            (string) spl_object_id($this->plugins),
            (string) count($definitions),
        ]);
        $now = hrtime(true);

        if (isset($this->advertisedAt[$throttleKey]) && ($now - $this->advertisedAt[$throttleKey]) < self::ADVERTISE_THROTTLE_NS) {
            return;
        }

        foreach ($this->spaces->all() as $space) {
            if ($space->connectionName() !== $owner->connectionName()
                || DeliveryStorage::table($this->spaces, $space->spaceId()) !== $table) {
                continue;
            }
            foreach ($definitions as $definition) {
                if ($definition->key === 'core.agent') {
                    foreach ($this->plugins->graph()->agents as $type => $agent) {
                        foreach ($agent->supportedVersions as $version) {
                            $this->cache->put($this->supportKey($space->getId(), 'core.agent.'.$type, $version), true, max(300, $definition->leaseSeconds + 60));
                        }
                    }

                    continue;
                }
                foreach ($definition->supportedVersions as $version) {
                    $this->cache->put($this->supportKey($space->getId(), $definition->key, $version), true, max(300, $definition->leaseSeconds + 60));
                }
            }
        }

        $this->advertisedAt[$throttleKey] = $now;
    }

    public function supported(string $space, string $consumer, int $version, string $destination = ''): bool
    {
        if ($consumer === 'core.agent') {
            $consumer .= '.'.explode(':', $destination, 2)[0];
        }

        return $this->cache->get($this->supportKey($space, $consumer, $version)) === true;
    }

    private function supportKey(string $space, string $consumer, int $version): string
    {
        return 'chatom.relay.support.'.RelayTenant::fingerprint($this->tenants->current()).'.'.hash('sha256', DeliveryJson::encode([
            'space' => $space, 'consumer' => $consumer, 'version' => $version,
        ]));
    }

    /** @return array{at: int, explicit_mode: bool}|null */
    public function read(Space $space): ?array
    {
        $value = $this->cache->get($this->key($space));

        return is_array($value) && is_int($value['at'] ?? null) && is_bool($value['explicit_mode'] ?? null)
            ? ['at' => $value['at'], 'explicit_mode' => $value['explicit_mode']] : null;
    }

    private function key(Space $space): string
    {
        return 'chatom.relay.heartbeat.'.RelayTenant::fingerprint($this->tenants->current()).'.'.hash('sha256', $space->getId());
    }
}
