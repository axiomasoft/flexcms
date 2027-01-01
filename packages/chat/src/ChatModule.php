<?php

declare(strict_types=1);

namespace Flex\Chat;

use Flex\Chat\Blocks\ChatWidget\Definition as ChatWidgetDefinition;
use Flex\Chat\Filament\ChatPanelContribution;
use Flex\Foundation\Modules\Contracts\WithBlocks;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class ChatModule extends ModuleDefinition implements WithBlocks, WithPanelContributions, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/chat';

    public const string PREFIX = 'cht';

    public const string SPACE_ENTITY = 'cht.space';

    /** @var list<string> */
    public const array RIGHTS = [
        'chat.read',
        'chat.write',
        'chat.moderate',
    ];

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Chat')
            ->description('Consolidated site-scoped chat module over Chatom')
            ->tablePrefix($this->tablePrefix())
            ->components([ChatWidgetDefinition::class])
            ->extends([
                Entity::make(Models\ChatSiteSpace::class)->handle(self::SPACE_ENTITY)->table('cht_site_spaces')->titleAttribute('space_key'),
            ]);
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return self::RIGHTS;
    }

    /** @return list<array{key: string, definition: class-string, variants: list<string>}> */
    public function blocks(): array
    {
        return [
            [
                'key' => 'chat.widget',
                'definition' => ChatWidgetDefinition::class,
                'variants' => ['default'],
            ],
        ];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [ChatPanelContribution::class];
    }
}
