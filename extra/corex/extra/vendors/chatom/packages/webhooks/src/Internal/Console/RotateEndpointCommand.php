<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Data\WebhookEndpointView;
use Chatom\Webhooks\Enums\WebhookEvent;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** Rotates the secret; the previous one stays valid for the rotation window and the new one is printed once. */
#[Internal]
final class RotateEndpointCommand extends Command
{
    protected $signature = 'chatom:webhooks:rotate
        {endpoint : Endpoint identifier in the selected space}
        {--space=default : Space owning the endpoint}
        {--json : Print the result as JSON}';

    protected $description = 'Rotate the signing secret of a webhook endpoint and print the new one once';

    public function handle(WebhookEndpoints $endpoints): int
    {
        try {
            $id = WebhookEndpointId::from(StoredValue::string($this->argument('endpoint')));
            $space = SpaceId::from(StoredValue::string($this->option('space')));
            $issued = $endpoints->rotateSecret($id, $space);
            $row = $this->row($issued->endpoint);

            if ($this->option('json')) {
                $this->line(json_encode([...$row, 'secret' => $issued->secret->reveal()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            $this->line('endpoint: '.StoredValue::string($row['id']));
            $this->line('secret: '.$issued->secret->reveal());
            $this->warn('This secret is shown once; store it now.');

            return self::SUCCESS;
        } catch (UnknownWebhookEndpointException) {
            $this->error('endpoint_not_found');

            return self::FAILURE;
        } catch (InvalidCommandException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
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
