<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\IssuedWebhookSecret;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Data\WebhookEndpointView;
use Chatom\Webhooks\Enums\WebhookEvent;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use SensitiveParameter;

/** Adapts the typed public contract to the internal endpoint audience. */
#[Internal]
final readonly class WebhookEndpointsApi implements WebhookEndpoints
{
    private const string DEFAULT_SPACE = 'default';

    private const string SECRET_PREFIX = 'whsec_';

    private const int SECRET_BYTES = 32;

    private const int FIRST_SECRET_VERSION = 1;

    public function __construct(
        private EndpointAudience $audience,
        private SpaceDefinitions $spaces,
    ) {}

    public function register(RegisterWebhookEndpoint $command): IssuedWebhookSecret
    {
        $secret = $command->secret ?? $this->generateSecret(self::FIRST_SECRET_VERSION);
        $events = array_map(static fn (WebhookEvent|string $event): string => $event instanceof WebhookEvent ? $event->value : $event, $command->events);
        $this->assertSubscribable($events);

        try {
            $endpoint = $this->audience->create(
                url: $command->url,
                events: $events,
                secret: $secret->reveal(),
                space: $this->space($command->space)->value,
                dataAllowlist: $command->dataAllowlist,
            );
        } catch (InvalidArgumentException $exception) {
            throw $this->invalid(RegisterWebhookEndpoint::class, $exception);
        }

        return new IssuedWebhookSecret(
            endpoint: $this->view($endpoint),
            secret: Secret::fromString($secret->reveal(), $endpoint->secret_version),
        );
    }

    public function find(WebhookEndpointId $id, ?SpaceId $space = null): ?WebhookEndpointView
    {
        $endpoint = $this->lookup($id, $space);

        return $endpoint instanceof WebhookEndpoint ? $this->view($endpoint) : null;
    }

    public function rotateSecret(WebhookEndpointId $id, ?SpaceId $space = null, #[SensitiveParameter] ?Secret $secret = null): IssuedWebhookSecret
    {
        $endpoint = $this->existing($id, $space);
        $next = $secret ?? $this->generateSecret($endpoint->secret_version + 1);
        $rotated = $this->audience->rotateSecret($endpoint, $next->reveal());

        return new IssuedWebhookSecret(
            endpoint: $this->view($rotated),
            secret: Secret::fromString($next->reveal(), $rotated->secret_version),
        );
    }

    public function disable(WebhookEndpointId $id, ?SpaceId $space = null): WebhookEndpointView
    {
        return $this->view($this->audience->disable($this->existing($id, $space)));
    }

    public function revoke(WebhookEndpointId $id, ?SpaceId $space = null): WebhookEndpointView
    {
        $endpoint = $this->existing($id, $space);

        // Revocation is final; repeating it keeps the original timestamp.
        if ($endpoint->revoked_at !== null) {
            return $this->view($endpoint);
        }

        return $this->view($this->audience->revoke($endpoint));
    }

    /**
     * Only a shared family of the event catalog can be subscribed: a viewer projection, an ephemeral or an in-process
     * family has no payload that is the same for every recipient.
     *
     * @param  list<string>  $events
     */
    private function assertSubscribable(array $events): void
    {
        $catalog = resolve(EventFamilyRegistry::class);

        foreach ($events as $event) {
            if (! ($catalog->findWire($event)?->shared() ?? false)) {
                throw InvalidCommandException::field(RegisterWebhookEndpoint::class, 'events', "[{$event}] is not a shared event family of the catalog");
            }
        }
    }

    private function existing(WebhookEndpointId $id, ?SpaceId $space): WebhookEndpoint
    {
        return $this->lookup($id, $space) ?? throw new UnknownWebhookEndpointException;
    }

    private function lookup(WebhookEndpointId $id, ?SpaceId $space): ?WebhookEndpoint
    {
        $spaceId = $this->space($space);
        $model = WebhookStorage::endpoint($this->spaces->get($spaceId));

        if (! $model->acceptsChatomKey($id->value)) {
            return null;
        }

        $endpoint = $model->newQuery()
            ->whereKey($id->value)
            ->where('space', $spaceId->value)
            ->first();

        return $endpoint instanceof WebhookEndpoint ? $endpoint : null;
    }

    private function view(WebhookEndpoint $endpoint): WebhookEndpointView
    {
        $events = [];
        foreach ($endpoint->events as $event) {
            $events[] = WebhookEvent::tryFrom($event) ?? $event;
        }

        return new WebhookEndpointView(
            id: WebhookEndpointId::from(StoredValue::string($endpoint->getKey())),
            space: SpaceId::from($endpoint->space ?? self::DEFAULT_SPACE),
            url: $endpoint->url,
            events: $events,
            dataAllowlist: $endpoint->data_allowlist,
            active: $endpoint->is_active,
            revokedAt: $endpoint->revoked_at?->toDateTimeImmutable(),
            secretVersion: $endpoint->secret_version,
            revision: $endpoint->revision,
        );
    }

    private function space(?SpaceId $space): SpaceId
    {
        return $space ?? SpaceId::from(self::DEFAULT_SPACE);
    }

    private function generateSecret(int $version): Secret
    {
        return Secret::fromString(self::SECRET_PREFIX.base64_encode(random_bytes(self::SECRET_BYTES)), $version);
    }

    /** @param  class-string  $command */
    private function invalid(string $command, InvalidArgumentException $exception): InvalidCommandException
    {
        $reason = $exception->getMessage();

        return match ($reason) {
            'event_allowlist_required' => InvalidCommandException::field($command, 'events', 'must be a non-empty list of WebhookEvent'),
            'secret_format' => InvalidCommandException::field($command, 'secret', 'must be a whsec_ secret of 24..64 bytes'),
            default => InvalidCommandException::field($command, 'url', "is not an allowed public HTTPS destination ({$reason})"),
        };
    }
}
