<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Webhooks\Internal\Settings\WebhookStorage;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class WebhookStorageSection implements ConfigSection
{
    /** Built-in models; the plugin contributes them as space entities during compilation. */
    public const array MODEL_DEFAULTS = ['webhook_endpoint' => WebhookEndpoint::class, 'webhook_delivery' => WebhookDelivery::class];

    public function key(): string
    {
        return 'chatom-webhooks';
    }

    public function settingsClass(): string
    {
        return WebhookStorage::class;
    }

    public function compile(ConfigReader $config): WebhookStorage
    {
        $tables = [];
        // Partial overrides: unlisted entities keep the built-in models.
        $models = [...self::MODEL_DEFAULTS, ...$config->stringMap('models', self::MODEL_DEFAULTS, doc: 'Webhook model overrides; replacing them is not supported.')];
        foreach ($models as $key => $class) {
            if (! is_a($class, Model::class, true)) {
                $config->fail("models.{$key}", 'must name an Eloquent model');
            }
        }

        /** @var array<string, class-string<Model>> $models */
        return new WebhookStorage($tables, $models);
    }
}
