<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Jobs;

use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Concerns\CapturesTenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryRunner;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Packman\Attributes\Internal;

/**
 * Delivers one WebhookDelivery after a current-policy recheck. Policy refusal
 * is suppressed. Transport failure stays retryable. The relay owns retries.
 * The job carries ids and the tenant it was dispatched in, never a model.
 */
#[Internal]
final class DeliverWebhook implements ShouldQueue
{
    use CapturesTenantContext;
    use InteractsWithQueue;
    use Queueable;

    private readonly string $spaceId;

    public function __construct(
        private readonly string $deliveryId,
        SpaceId|string $space = 'default',
    ) {
        // Stored as the string a job queued before the SpaceId contract carries, so in-flight payloads still run.
        $this->spaceId = (string) (is_string($space) ? SpaceId::from($space) : $space);
        $this->captureTenantContext();
    }

    public function handle(?WebhookDispatcher $dispatcher = null): void
    {
        $this->verifyTenantContext();

        // Queued while the package was registered, handled after it was unregistered. The job ends without an
        // effect; the delivery stays pending in its table for the retry once the module runs again.
        if (! in_array(WebhooksPlugin::class, Plugins::registered(app()), true)) {
            return;
        }

        // Disabled plugins have no compiled models. Preserve the queued delivery until the plugin is enabled again.
        if (! in_array(WebhooksPlugin::ID, resolve(GraphView::class)->order, true)) {
            return;
        }

        resolve(WebhookDeliveryRunner::class)->deliver(
            deliveryId: $this->deliveryId,
            space: $this->space(),
        );
    }

    private function space(): SpaceId
    {
        return SpaceId::from($this->spaceId);
    }
}
