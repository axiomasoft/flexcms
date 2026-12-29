<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Data\WebhookEndpointView;
use Chatom\Webhooks\Enums\WebhookEvent;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** Registers an endpoint; its signing secret is printed here once and never again. */
#[Internal]
final class RegisterEndpointCommand extends Command
{
    protected $signature = 'chatom:webhooks:register
        {url : Receiver URL}
        {events* : Event wire keys to subscribe}
        {--space=default : Space owning the endpoint}
        {--json : Print the result as JSON}';

    protected $description = 'Register a webhook endpoint and print its signing secret once';

    public function handle(WebhookEndpoints $endpoints): int
    {
        try {
            $issued = $endpoints->register(new RegisterWebhookEndpoint(
                url: StoredValue::string($this->argument('url')),
                events: array_values(array_map(StoredValue::string(...), $this->argument('events'))),
                space: SpaceId::from(StoredValue::string($this->option('space'))),
            ));
        } catch (InvalidCommandException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $row = $this->row($issued->endpoint);

        if ($this->option('json')) {
            $this->line(json_encode([...$row, 'secret' => $issued->secret->reveal()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('endpoint: '.StoredValue::string($row['id']));
        $this->line('secret: '.$issued->secret->reveal());
        $this->warn('This secret is shown once; store it now.');

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function row(WebhookEndpointView $view): array
    {
        return [
            'id' => $view->id->value,
            'space' => $view->space->value,
            'url' => $view->url,
            'events' => array_map(static fn (WebhookEvent|string $event): string => $event instanceof WebhookEvent ? $event->value : $event, $view->events),
            'active' => $view->active,
            'revoked_at' => $view->revokedAt?->format(DATE_ATOM),
            'secret_version' => $view->secretVersion,
            'revision' => $view->revision,
        ];
    }
}
