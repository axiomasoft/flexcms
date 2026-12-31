<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AssembledAppTestCase;

final class ImportBlueprintProposalCommandTest extends AssembledAppTestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flex-bp-cli-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_imports_proposal_and_outputs_verified_patch_json(): void
    {
        $blueprintPath = $this->writeBlueprintFile('CliArticleType');
        $proposalPath = $this->tempDir.'/proposal.json';
        $baseDigest = $this->baseDigest();

        file_put_contents($proposalPath, json_encode([
            'baseDigest' => $baseDigest,
            'operation' => 'add_field',
            'fieldId' => 'article.summary',
            'payload' => [
                'column' => 'summary',
                'kind' => 'text',
                'max' => 300,
                'label' => 'Summary',
                'requiredOnCreate' => false,
                'nullableDuringTransition' => true,
                'exposeAs' => 'summary',
            ],
        ], JSON_THROW_ON_ERROR));

        $exit = Artisan::call('flex:blueprint:import-proposal', [
            'blueprint' => $blueprintPath,
            'proposal' => $proposalPath,
            '--class' => 'CliArticleType',
            '--json' => true,
        ]);
        $raw = Artisan::output();

        self::assertSame(0, $exit, $raw);
        /** @var array<string, mixed> $json */
        $json = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($json['ok']);
        self::assertSame('cms.article', $json['typeKey']);
        self::assertIsString($json['planDigest']);
        self::assertNotEmpty($json['sqlStatements']);
        self::assertIsString($json['phpPatch']);
        self::assertStringContainsString('summary', $json['phpPatch']);
    }

    public function test_rejects_web_panel_ddl_proposal(): void
    {
        $blueprintPath = $this->writeBlueprintFile('CliWebDdlArticleType');
        $proposalPath = $this->tempDir.'/web-proposal.json';

        file_put_contents($proposalPath, json_encode([
            'baseDigest' => $this->baseDigest(),
            'operation' => 'rename_label',
            'fieldId' => 'article.title',
            'payload' => ['label' => 'New Title'],
            'channel' => 'web_panel',
        ], JSON_THROW_ON_ERROR));

        $exit = Artisan::call('flex:blueprint:import-proposal', [
            'blueprint' => $blueprintPath,
            'proposal' => $proposalPath,
            '--class' => 'CliWebDdlArticleType',
            '--json' => true,
        ]);
        $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertFalse($json['ok']);
        self::assertSame('web_ddl_forbidden', $json['errorCode']);
    }

    public function test_rejects_stale_base_digest_proposal(): void
    {
        $blueprintPath = $this->writeBlueprintFile('CliStaleArticleType');
        $proposalPath = $this->tempDir.'/stale-proposal.json';

        file_put_contents($proposalPath, json_encode([
            'baseDigest' => str_repeat('0', 64),
            'operation' => 'rename_label',
            'fieldId' => 'article.title',
            'payload' => ['label' => 'New Title'],
        ], JSON_THROW_ON_ERROR));

        $exit = Artisan::call('flex:blueprint:import-proposal', [
            'blueprint' => $blueprintPath,
            'proposal' => $proposalPath,
            '--class' => 'CliStaleArticleType',
            '--json' => true,
        ]);
        $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertFalse($json['ok']);
        self::assertSame('stale_proposal_digest', $json['errorCode']);
    }

    private function baseDigest(): string
    {
        $compiler = $this->app->make(CompileType::class);

        return $compiler->handle(new TypeDefinition(
            typeKey: 'cms.article',
            package: 'flexcms/content',
            tablePrefix: 'ct',
            primaryTable: 'ct_article',
            schemaVersion: 1,
            fields: [
                Field::text(id: 'article.title', column: 'title', max: 255)
                    ->label('Заголовок')
                    ->notNull()
                    ->requiredOnCreate()
                    ->exposeAs('title')
                    ->sinceVersion(1),
            ],
            tables: ['ct_article'],
        ))->lock->digest;
    }

    private function writeBlueprintFile(string $className): string
    {
        $path = $this->tempDir.'/'.$className.'.php';
        $code = <<<PHP
<?php

declare(strict_types=1);

use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;

final class {$className}
{
    public const string TYPE_KEY = 'cms.article';
    public const string PACKAGE = 'flexcms/content';
    public const string TABLE_PREFIX = 'ct';
    public const string PRIMARY_TABLE = 'ct_article';

    public static function describe(int \$version = 1): TypeDefinition
    {
        if (! in_array(\$version, [1], true)) {
            throw new InvalidArgumentException("Unsupported version: {\$version}");
        }

        \$fields = [
            Field::text(id: 'article.title', column: 'title', max: 255)
                ->label('Заголовок')
                ->notNull()
                ->requiredOnCreate()
                ->exposeAs('title')
                ->sinceVersion(1),
        ];

        return new TypeDefinition(
            typeKey: self::TYPE_KEY,
            package: self::PACKAGE,
            tablePrefix: self::TABLE_PREFIX,
            primaryTable: self::PRIMARY_TABLE,
            schemaVersion: \$version,
            fields: \$fields,
            tables: ['ct_article'],
            indexes: [],
            constraints: [],
            views: [],
        );
    }
}
PHP;
        file_put_contents($path, $code);

        return $path;
    }
}
