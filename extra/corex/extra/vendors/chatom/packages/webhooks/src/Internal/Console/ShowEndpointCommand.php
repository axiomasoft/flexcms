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

/** Prints one endpoint; the signing secret is never part of the output. */
#[Internal]
final class ShowEndpointCommand extends Command
{
    protected $signature = 'chatom:webhooks:show
        {endpoint : Endpoint identifier in the selected space}
        {--space=default : Space owning the endpoint}
        {--json : Print the result as JSON}';

    protected $description = 'Show a webhook endpoint without its signing secret';

    public function handle(WebhookEndpoints $endpoints): int
    {
        try {
            $id = WebhookEndpointId::from(StoredValue::string($this->argument('endpoint')));
            $space = SpaceId::from(StoredValue::string($this->option('space')));
            $view = $endpoints->find($id, $space) ?? throw new UnknownWebhookEndpointException;
            $row = $this->row($view);

            if ($this->option('json')) {
                $this->line(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            foreach ($row as $key => $value) {
                $this->line($key.': '.json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            }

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
