<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** Stops deliveries; the endpoint stays inspectable. */
#[Internal]
final class DisableEndpointCommand extends Command
{
    protected $signature = 'chatom:webhooks:disable
        {endpoint : Endpoint identifier in the selected space}
        {--space=default : Space owning the endpoint}';

    protected $description = 'Stop deliveries to a webhook endpoint';

    public function handle(WebhookEndpoints $endpoints): int
    {
        try {
            $id = WebhookEndpointId::from(StoredValue::string($this->argument('endpoint')));
            $space = SpaceId::from(StoredValue::string($this->option('space')));
            $endpoints->disable($id, $space);
            $this->info('endpoint_disabled');

            return self::SUCCESS;
        } catch (UnknownWebhookEndpointException) {
            $this->error('endpoint_not_found');

            return self::FAILURE;
        } catch (InvalidCommandException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
