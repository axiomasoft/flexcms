<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Extenders\Permissions;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

final class ChatModule extends ModuleDefinition implements SchemaSetProvider, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/chat';

    public const string PREFIX = 'cht';

    public const string SPACE_ENTITY = 'cht.space';

    /** @var list<string> */
    public const array RIGHTS = ['chat.read', 'chat.write', 'chat.moderate'];

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Chat')
            ->description('Optional site-scoped chat module backed by axiomasoft/chatom.')
            ->tablePrefix($this->tablePrefix())
            ->components([Blocks\ChatWidget\Definition::class])
            ->extends([
                Permissions::group(self::SPACE_ENTITY, self::RIGHTS)->scopeable(),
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

    public function sets(): array
    {
        return (new SchemaSets)->sets();
    }
}
