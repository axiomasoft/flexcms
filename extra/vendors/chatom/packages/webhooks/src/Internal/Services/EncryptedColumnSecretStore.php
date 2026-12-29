<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;
use SensitiveParameter;

#[Internal]
final readonly class EncryptedColumnSecretStore implements WebhookSecretStore
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private SpaceTransactions $transactions,
    ) {}

    public function current(SpaceId $space, WebhookEndpointId $endpoint): Secret
    {
        $endpoint = $this->endpoint($space, $endpoint);

        return Secret::fromString($endpoint->signing_secret, ($endpoint->secret_version ?? 1));
    }

    public function previous(SpaceId $space, WebhookEndpointId $endpoint, DateTimeImmutable $at): ?Secret
    {
        $endpoint = $this->endpoint($space, $endpoint);

        if ($endpoint->previous_secret_expires_at === null || $endpoint->previous_secret_expires_at <= $at
            || $endpoint->previous_signing_secret === null) {
            return null;
        }

        return Secret::fromString($endpoint->previous_signing_secret, (int) $endpoint->previous_secret_version);
    }

    public function rotate(SpaceId $space, WebhookEndpointId $endpoint, #[SensitiveParameter] Secret $next, DateTimeImmutable $graceUntil): int
    {
        $endpoint = $this->endpoint($space, $endpoint);

        return $this->transactions->run($space, function () use ($endpoint, $next, $graceUntil): int {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->findOrFail($endpoint->getKey());
            $version = ($current->secret_version ?? 1);
            $current->forceFill([
                'previous_signing_secret' => $current->signing_secret,
                'previous_secret_version' => $version,
                'previous_secret_expires_at' => $graceUntil,
                'signing_secret' => $next->reveal(),
                'secret_version' => $version + 1,
                'revision' => ($current->revision) + 1,
            ])->save();

            return $version + 1;
        });
    }

    /** Endpoint bootstrap uses encrypted columns; external stores are provisioned by the host. */
    public function initialize(WebhookEndpoint $endpoint, #[SensitiveParameter] string $value): void
    {
        $endpoint->setAttribute('signing_secret', $value);
    }

    private function endpoint(SpaceId $space, WebhookEndpointId $id): WebhookEndpoint
    {
        $model = WebhookStorage::endpoint($this->spaces->get($space));
        // Spaces may use different id strategies; an id of another shape cannot be a row of this table.
        $endpoint = $model->acceptsChatomKey($id->value) ? $model->newQuery()->find($id->value) : null;

        return $endpoint instanceof WebhookEndpoint ? $endpoint : throw new UnknownWebhookEndpointException;
    }
}
