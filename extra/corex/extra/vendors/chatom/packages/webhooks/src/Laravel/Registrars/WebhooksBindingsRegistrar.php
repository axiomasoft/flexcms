<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Laravel\Registrars;

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Internal\Services\EncryptedColumnSecretStore;
use Chatom\Webhooks\Internal\Services\SystemDnsResolver;
use Chatom\Webhooks\Internal\Services\WebhookEndpointsApi;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;

/** Registers runtime service bindings for Chatom webhooks. */
#[Internal('Package registrar invoked by WebhooksServiceProvider.')]
final class WebhooksBindingsRegistrar implements PackageRegistrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->make(PluginInspector::class)->facetsOf(WebhooksPlugin::ID) !== null) {
            $app->bind(DnsResolver::class, SystemDnsResolver::class);
            $app->bindIf(WebhookSecretStore::class, EncryptedColumnSecretStore::class);
            $app->bind(WebhookEndpoints::class, WebhookEndpointsApi::class);
        }
    }
}
