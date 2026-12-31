<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use FlexCMS\Chat\Blocks\ChatWidget\Definition as ChatWidgetDefinition;
use FlexCMS\Chat\ChatModule;
use FlexCMS\Chat\SchemaSets;
use Packman\Modules\Data\Entities\Entity;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ChatModuleBoundaryTest extends TestCase
{
    public function test_chat_module_manifest_and_permissions(): void
    {
        $module = new ChatModule;
        $manifest = $module->manifest();

        self::assertSame('flexcms/chat', $manifest->composerName);
        self::assertSame('cht', $module->tablePrefix());
        self::assertSame('cht', $manifest->tablePrefix);
        self::assertSame([ChatWidgetDefinition::class], $manifest->components);
        self::assertSame([SchemaSets::class], $module->schemaSetProviders());
        self::assertSame(['chat.read', 'chat.write', 'chat.moderate'], $module->permissions());

        self::assertNotEmpty($manifest->extenders);
        self::assertInstanceOf(Entity::class, $manifest->extenders[0]);
        self::assertSame('cht.space', $manifest->extenders[0]->handle);

        $withSite = (new SchemaSets(siteInstalled: true))->sets();
        self::assertCount(1, $withSite);
        self::assertSame('flexcms/chat:tenant', $withSite[0]->id());
        self::assertSame(SchemaScope::Tenant, $withSite[0]->scope);
        self::assertSame(SchemaLifecycle::Module, $withSite[0]->lifecycle);
        self::assertSame(['flexcms/site:tenant'], $withSite[0]->prerequisiteSets);

        $standalone = (new SchemaSets(siteInstalled: false))->sets();
        self::assertCount(1, $standalone);
        self::assertSame([], $standalone[0]->prerequisiteSets);
    }

    public function test_chat_widget_block_definition_schema(): void
    {
        $def = ChatWidgetDefinition::describe();

        self::assertSame('chat.widget', $def['key']);
        self::assertSame(1, $def['schemaVersion']);
        self::assertSame(1, $def['viewContract']);
        self::assertSame('main', $def['slot']);
        self::assertContains('heading', $def['publicData']['required']);
        self::assertContains('spaceKey', $def['publicData']['required']);

        $viewFile = dirname(__DIR__, 3).'/packages/chat/blocks/ChatWidget/'.$def['variants']['default']['view'];
        self::assertFileExists($viewFile);
    }

    public function test_chat_package_has_zero_storefront_commerz_studio_flexchat_or_site_coupling(): void
    {
        $packageRoot = dirname(__DIR__, 3).'/packages/chat';
        $dirs = ['src', 'blocks', 'database'];
        $forbidden = [
            'FlexStore\\',
            'Commerz\\',
            'FlexChat\\',
            'Studio\\Pickup',
            'FlexCMS\\Foundation\\Chat\\',
            'FlexCMS\\Sites\\',
            'use FlexCMS\\Site\\',
            'SiteChatChannelService',
        ];

        $checked = 0;
        foreach ($dirs as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($packageRoot.'/'.$dir));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $checked++;
                $contents = (string) file_get_contents($file->getPathname());
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    self::assertStringContainsString('declare(strict_types=1);', $contents, $file->getPathname());
                }
                foreach ($forbidden as $needle) {
                    self::assertStringNotContainsString(
                        $needle,
                        $contents,
                        "Forbidden reference '{$needle}' found in {$file->getPathname()}",
                    );
                }
            }
        }

        self::assertGreaterThanOrEqual(12, $checked);
    }

    public function test_schema_map_and_delta_match_migration(): void
    {
        $packageRoot = dirname(__DIR__, 3).'/packages/chat';
        $migrationPath = $packageRoot.'/database/migrations/2026_12_26_000100_create_cht_site_spaces.php';
        $map = json_decode((string) file_get_contents($packageRoot.'/schema-map.json'), true, 512, JSON_THROW_ON_ERROR);
        $delta = json_decode((string) file_get_contents($packageRoot.'/schema-delta.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('flexcms/chat:tenant', $map['id']);
        self::assertSame(hash_file('sha256', $migrationPath), $map['migrations'][0]['sha256']);
        self::assertSame(['cht_site_spaces'], $map['migrations'][0]['tables']);

        self::assertSame('cht', $delta['tablePrefix']);
        self::assertArrayHasKey('cht_site_spaces', $delta['catalogDelta']['relations']);
        self::assertArrayHasKey('cht_site_spaces_subject_uq', $delta['catalogDelta']['constraints']['cht_site_spaces']);
        self::assertArrayHasKey('cht_site_spaces_ck', $delta['catalogDelta']['constraints']['cht_site_spaces']);
        $columns = array_column($delta['catalogDelta']['columns']['cht_site_spaces'], 'attname');
        foreach (['id', 'installation_id', 'account_id', 'site_id', 'space_key', 'chatom_space_id', 'subject_type', 'subject_id', 'status', 'created_at', 'updated_at'] as $expected) {
            self::assertContains($expected, $columns);
        }
    }
}
