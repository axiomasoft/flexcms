<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use SensitiveParameter;

/**
 * Create, update, disable, revoke, and rotate an endpoint. Scope and URL
 * changes bump the destination revision so older deliveries are suppressed.
 */
#[Internal]
final readonly class EndpointAudience
{
    public function __construct(
        private DeliveryGate $gate,
        private WebhookEgress $egress,
        private AuditIntents $audits,
        private WebhookDeliveryPolicy $policy,
        private EgressProfiles $profiles,
        private SpaceTransactions $transactions,
        private AuditIds $auditIds,
        private SpaceDefinitions $spaces,
        private WebhookSecretStore $secrets,
        private EncryptedColumnSecretStore $encryptedSecrets,
    ) {}

    /**
     * @param  list<string>  $events
     * @param  list<string>|null  $dataAllowlist
     * @param  list<string>|null  $scopeAllowlist
     */
    public function create(
        string $url,
        array $events,
        #[SensitiveParameter] ?string $secret = null,
        DeliveryScope $scope = DeliveryScope::Storage,
        ?string $space = null,
        ?string $storageConnection = null,
        ?array $dataAllowlist = null,
        ?array $scopeAllowlist = null,
    ): WebhookEndpoint {
        $this->assertEvents($events);
        $secret ??= 'whsec_'.base64_encode(random_bytes(32));
        Secret::fromString($secret, 1);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: $scopeAllowlist,
        );
        $this->assertUrl(url: $url, profile: EgressProfile::public());

        $storageSpace = $this->spaces->get(SpaceId::from($space ?? 'default'));
        $auditId = $this->auditIds->generate();
        $occurredAt = new DateTimeImmutable;

        return $this->transactions->run($storageSpace->spaceId(), function () use ($storageSpace, $url, $events, $secret, $scope, $space, $storageConnection, $dataAllowlist, $allowlist, $auditId, $occurredAt): WebhookEndpoint {
            $endpoint = WebhookStorage::endpoint($storageSpace)->newQuery()->make([
                'url' => $url,
                'events' => $events,
                'data_allowlist' => $dataAllowlist,
                'secret_version' => 1,
                'is_active' => true,
                'revision' => 1,
                'space' => $space ?? 'default',
                'storage_connection' => $storageConnection,
                'delivery_scope' => $scope->value,
                'scope_allowlist' => $allowlist,
                'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
                'egress_profile' => null,
            ]);
            $this->encryptedSecrets->initialize($endpoint, $secret);
            $endpoint->save();
            $this->auditEndpoint($endpoint, 'created', $auditId, $occurredAt);

            return $endpoint;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(WebhookEndpoint $endpoint, array $changes): WebhookEndpoint
    {
        $auditId = $this->auditIds->generate();
        $occurredAt = new DateTimeImmutable;
        $storageSpace = $this->storageSpace($endpoint);

        return $this->transactions->run($storageSpace, function () use ($endpoint, $changes, $auditId, $occurredAt, $storageSpace): WebhookEndpoint {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->findOrFail($endpoint->getKey());

            $scope = isset($changes['delivery_scope'])
                ? DeliveryScope::from(StoredValue::string($changes['delivery_scope']))
                : DeliveryScope::from(($current->delivery_scope ?? DeliveryScope::Storage->value));
            $events = $changes['events'] ?? $current->events;
            $url = isset($changes['url']) ? StoredValue::string($changes['url']) : $current->url;
            $scopeAllowlist = array_key_exists('scope_allowlist', $changes)
                ? $changes['scope_allowlist']
                : $current->scope_allowlist;

            if (! is_array($events)) {
                throw new InvalidArgumentException('event_allowlist_required');
            }

            $validatedEvents = [];
            foreach ($events as $event) {
                if (! is_string($event)) {
                    throw new InvalidArgumentException('event_allowlist_required');
                }
                $validatedEvents[] = $event;
            }
            $events = $validatedEvents;
            $this->assertEvents($events);
            $allowlist = $this->assertScope(
                scope: $scope,
                scopeAllowlist: is_array($scopeAllowlist) ? $scopeAllowlist : null,
            );

            if ($this->profile($current->egress_profile)->name !== 'public' && $scope !== DeliveryScope::TrustedGlobal) {
                throw new InvalidArgumentException('private_egress_requires_trusted_global');
            }

            $this->assertUrl(
                url: $url,
                profile: $this->profile($current->egress_profile),
            );

            $current->forceFill([
                'url' => $url,
                'events' => $events,
                'data_allowlist' => array_key_exists('data_allowlist', $changes)
                    ? $changes['data_allowlist']
                    : $current->data_allowlist,
                'delivery_scope' => $scope->value,
                'scope_allowlist' => $allowlist,
                'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
                'storage_connection' => array_key_exists('storage_connection', $changes)
                    ? $changes['storage_connection']
                    : $current->storage_connection,
                'space' => array_key_exists('space', $changes) ? $changes['space'] : $current->space,
                'revision' => ($current->revision) + 1,
            ])->save();

            $this->auditEndpoint($current, 'rescope', $auditId, $occurredAt, $storageSpace);

            return $endpoint->refresh();
        });
    }

    public function assignEgressProfile(WebhookEndpoint $endpoint, ?string $profile, ActorRef $by, bool $operator = false): WebhookEndpoint
    {
        $space = $this->storageSpace($endpoint);
        $auditId = $this->auditIds->generate();
        $occurredAt = new DateTimeImmutable;

        return $this->transactions->run($space, function () use ($endpoint, $profile, $by, $operator, $space, $auditId, $occurredAt): WebhookEndpoint {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->findOrFail($endpoint->getKey());

            if (! $operator && ! Gate::allows('chatom.webhooks.manage-egress', [$current, $profile])) {
                throw new AuthorizationException('egress_profile_assignment_denied');
            }

            $resolved = $this->profile($profile);

            if ($resolved->name !== 'public' && (StoredValue::string($current->delivery_scope) !== DeliveryScope::TrustedGlobal->value
                || $this->gate->finiteAllowlist($current->scope_allowlist) === [])) {
                throw new InvalidArgumentException('private_egress_requires_trusted_global');
            }

            $from = $current->egress_profile;
            $current->forceFill(['egress_profile' => $profile, 'revision' => ($current->revision) + 1])->save();
            $this->audits->record(new AuditIntent(
                id: $auditId,
                space: $space,
                action: AuditAction::Endpoint,
                actor: $by,
                target: ['endpoint_id' => StoredValue::string($current->getKey()), 'from' => $from, 'to' => $profile],
                outcome: 'egress_profile_changed',
                occurredAt: $occurredAt,
            ));

            return $endpoint->refresh();
        });
    }

    private function profile(?string $name): EgressProfile
    {
        return $this->profiles->profile($name) ?? throw new InvalidArgumentException('egress_profile_unknown');
    }

    private function storageSpace(WebhookEndpoint $endpoint): SpaceId
    {
        foreach ($this->spaces->all() as $space) {
            if ($space->connectionName() === $endpoint->getConnection()->getName()
                && $space->table('webhook_endpoints') === $endpoint->getTable()) {
                return $space->spaceId();
            }
        }

        throw new InvalidArgumentException('egress_profile_storage_unknown');
    }

    public function disable(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return $this->deactivate($endpoint, 'disabled', ['is_active' => false]);
    }

    public function revoke(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return $this->deactivate($endpoint, 'revoked', ['is_active' => false, 'revoked_at' => now()]);
    }

    /**
     * Lifecycle write under the space lock: the revision bump suppresses older deliveries and the audit record
     * commits with the state change.
     *
     * @param  array{is_active: false, revoked_at?: DateTimeInterface}  $state
     */
    private function deactivate(WebhookEndpoint $endpoint, string $outcome, array $state): WebhookEndpoint
    {
        $auditId = $this->auditIds->generate();
        $occurredAt = new DateTimeImmutable;

        return $this->transactions->run($this->storageSpace($endpoint), function () use ($endpoint, $outcome, $state, $auditId, $occurredAt): WebhookEndpoint {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->findOrFail($endpoint->getKey());
            $current->forceFill([...$state, 'revision' => ($current->revision) + 1])->save();
            $this->auditEndpoint($current, $outcome, $auditId, $occurredAt);

            return $endpoint->refresh();
        });
    }

    public function rotateSecret(WebhookEndpoint $endpoint, #[SensitiveParameter] ?string $secret = null): WebhookEndpoint
    {
        $secret ??= 'whsec_'.base64_encode(random_bytes(32));
        Secret::fromString($secret, 1);

        $space = $this->storageSpace($endpoint);
        $auditId = $this->auditIds->generate();
        $occurredAt = new DateTimeImmutable;

        return $this->transactions->run($space, function () use ($endpoint, $secret, $space, $auditId, $occurredAt): WebhookEndpoint {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->findOrFail($endpoint->getKey());
            $version = $this->secrets->rotate(
                $space,
                WebhookEndpointId::from(StoredValue::string($current->getKey())),
                Secret::fromString($secret, ($current->secret_version ?? 1) + 1),
                now()->addSeconds($this->policy->rotationWindowSeconds)->toDateTimeImmutable(),
            );
            $this->audits->record(new AuditIntent(
                id: $auditId,
                space: $space,
                action: AuditAction::Endpoint,
                actor: ActorRef::of('system', 'endpoint'),
                target: ['endpoint_id' => StoredValue::string($current->getKey()), 'version' => (string) $version],
                outcome: 'secret_rotated',
                occurredAt: $occurredAt,
            ));

            return $endpoint->refresh();
        });
    }

    private function auditEndpoint(WebhookEndpoint $endpoint, string $outcome, AuditId $auditId, DateTimeImmutable $occurredAt, ?SpaceId $space = null): void
    {
        $this->audits->record(new AuditIntent(
            id: $auditId,
            space: $space ?? $this->storageSpace($endpoint),
            action: AuditAction::Endpoint,
            actor: ActorRef::of('system', 'endpoint'),
            target: [
                'endpoint_id' => StoredValue::string($endpoint->getKey()),
                'action' => $outcome,
            ],
            outcome: $outcome,
            occurredAt: $occurredAt,
        ));
    }

    /**
     * @param  list<string>  $events
     */
    private function assertEvents(array $events): void
    {
        if ($events === []) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        foreach ($events as $event) {
            if ($event === '') {
                throw new InvalidArgumentException('event_allowlist_required');
            }
        }
    }

    /**
     * @return list<string>|null
     */
    private function assertScope(DeliveryScope $scope, mixed $scopeAllowlist): ?array
    {
        if ($scope !== DeliveryScope::TrustedGlobal) {
            return null;
        }

        $finite = $this->gate->finiteAllowlist($scopeAllowlist);

        if ($finite === []) {
            throw new InvalidArgumentException('finite_scope_required');
        }

        return $finite;
    }

    private function assertUrl(string $url, EgressProfile $profile): void
    {
        $decision = $this->egress->inspect(url: $url, profile: $profile);

        if (! $decision->allowed) {
            throw new InvalidArgumentException(StoredValue::string($decision->reason));
        }
    }
}
