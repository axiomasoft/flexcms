<?php

declare(strict_types=1);

namespace Flex\Webhooks;

use Flex\Webhooks\Internal\WebhooksSchemaSets;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class WebhooksModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/webhooks';

    #[Override]
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Webhooks')
            ->description('Durable outbound webhook subscriptions, signing, delivery, and replay.')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return 'whk';
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [WebhooksSchemaSets::class];
    }
}
