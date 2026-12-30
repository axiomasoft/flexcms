<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use FlexCMS\Content\Blueprints\BlueprintRepository;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Blueprints\Compiler\FormProposal;
use FlexCMS\Content\Blueprints\Compiler\ProposalImporter;
use FlexCMS\Content\Blueprints\Compiler\ProposalPhpAstVerifier;
use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\FieldNamePolicy;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Packman\Schema\Laravel\PackmanMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

final class BlueprintAstVerifierTest extends TestCase
{
    private string $schemaName = '';

    private ?Container $previousContainer = null;

    private ?ConnectionInterface $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p06_bp_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'));
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $this->connection = $capsule->getConnection();
        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}");

        $migration = require dirname(__DIR__, 3).'/packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php';
        if ($migration instanceof PackmanMigration && method_exists($migration, 'up')) {
            $migration->up();
        }
    }

    protected function tearDown(): void
    {
        if ($this->schemaName !== '') {
            DB::statement('SET search_path TO public');
            DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
        }
        DB::disconnect();
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_compiles_generic_article_blueprint_identically_via_git_and_form_proposal(): void
    {
        $compiler = new CompileType;
        $importer = new ProposalImporter($compiler);

        $v1Type = $this->articleType(1);
        $v2Type = $this->articleType(2);

        $v1Compiled = $compiler->handle($v1Type);
        $fromGit = $compiler->handle($v2Type, $v1Compiled->lock);

        $basePhp = $this->articleBasePhp();
        $fromForm = $importer->handle(
            proposal: new FormProposal(
                baseDigest: $v1Compiled->lock->digest,
                operation: 'add_field',
                fieldId: 'article.summary',
                payload: [
                    'column' => 'summary',
                    'kind' => 'text',
                    'max' => 300,
                    'label' => 'Анонс',
                    'requiredOnCreate' => false,
                    'nullableDuringTransition' => true,
                    'exposeAs' => 'summary',
                ],
            ),
            baseType: $v1Type,
            previousLock: $v1Compiled->lock,
            basePhpSource: $basePhp,
            sourceRelativePath: 'app/Blueprints/ArticleType.php',
            expectedClassName: 'ArticleType',
        );

        self::assertSame($fromGit->planDigest, $fromForm->planDigest);
        self::assertSame($fromGit->sqlStatements, $fromForm->sqlStatements);
        self::assertNotNull($fromForm->phpPatch);
        self::assertStringContainsString('ArticleType.php', $fromForm->phpPatch);

        $ddlSql = $compiler->renderCreateTableSql($v2Type);
        self::assertStringContainsString('CREATE TABLE ct_article', $ddlSql);
        self::assertStringContainsString('gin (custom_attrs jsonb_path_ops)', $ddlSql);

        // Persist in cms_blueprints
        $conn = $this->connection ?? throw new \LogicException('No DB connection.');
        $repo = new BlueprintRepository($conn);
        $ctx = $this->makeContext();
        $repo->upsert($ctx, 'article', $v2Type, $fromGit->lock, 'physical');
        $saved = $repo->find($ctx, 'article');
        self::assertNotNull($saved);
        self::assertSame('ct_article', $saved['physicalTable']);
        self::assertSame(2, $saved['schemaVersion']);
        self::assertSame($fromGit->lock->digest, $saved['definitionHash']);
    }

    #[DataProvider('maliciousPhpSnippets')]
    public function test_ast_verifier_rejects_eval_include_shell_exec_and_dangerous_calls(string $injection): void
    {
        $compiler = new CompileType;
        $verifier = new ProposalPhpAstVerifier($compiler);
        $v1Lock = $compiler->handle($this->articleType(1))->lock;
        $malicious = str_replace(
            '$fields = [',
            $injection."\n        \$fields = [",
            $this->articleBasePhp(),
        );

        try {
            $verifier->verifyRoundTripCompilation(
                patchedPhpSource: $malicious,
                targetVersion: 1,
                previousLock: $v1Lock,
                generatorVersion: CompileType::GENERATOR_VERSION,
                selectedPrefix: 'ct',
                existingPrefixOwners: [],
                expectedPlanDigest: str_repeat('a', 64),
                expectedClassName: 'ArticleType',
            );
            self::fail("Expected AST verifier to reject: {$injection}");
        } catch (SchemaCompileException $e) {
            self::assertSame('forbidden_ast_node', $e->errorCode);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function maliciousPhpSnippets(): iterable
    {
        yield 'eval' => ['eval("phpinfo();");'];
        yield 'include' => ['include "/etc/passwd";'];
        yield 'shell_exec_backticks' => ['`whoami`;'];
        yield 'exec_call' => ['exec("id");'];
        yield 'system_call' => ['system("ls");'];
        yield 'shell_exec_call' => ['shell_exec("uname -a");'];
    }

    public function test_rejects_stale_base_digest_and_web_ddl(): void
    {
        $compiler = new CompileType;
        $importer = new ProposalImporter($compiler);
        $v1Type = $this->articleType(1);
        $v1Lock = $compiler->handle($v1Type)->lock;

        // 1. Stale baseDigest
        try {
            $importer->handle(
                proposal: new FormProposal(str_repeat('0', 64), 'rename_label', 'article.title', ['label' => 'New']),
                baseType: $v1Type,
                previousLock: $v1Lock,
            );
            self::fail('Expected stale_proposal_digest.');
        } catch (SchemaCompileException $e) {
            self::assertSame('stale_proposal_digest', $e->errorCode);
        }

        // 2. Web DDL via CompileType::handle(inWebContext: true)
        try {
            $compiler->handle($v1Type, inWebContext: true);
            self::fail('Expected web_ddl_forbidden from CompileType.');
        } catch (SchemaCompileException $e) {
            self::assertSame('web_ddl_forbidden', $e->errorCode);
        }

        // 3. Web DDL via ProposalImporter channel=web_panel
        try {
            $importer->handle(
                proposal: new FormProposal($v1Lock->digest, 'rename_label', 'article.title', ['label' => 'New'], channel: 'web_panel'),
                baseType: $v1Type,
                previousLock: $v1Lock,
            );
            self::fail('Expected web_ddl_forbidden from web_panel proposal.');
        } catch (SchemaCompileException $e) {
            self::assertSame('web_ddl_forbidden', $e->errorCode);
        }

        // 4. Web DDL via executeDirectDdl=true
        try {
            $importer->handle(
                proposal: new FormProposal($v1Lock->digest, 'rename_label', 'article.title', ['label' => 'New'], executeDirectDdl: true),
                baseType: $v1Type,
                previousLock: $v1Lock,
            );
            self::fail('Expected web_ddl_forbidden from executeDirectDdl.');
        } catch (SchemaCompileException $e) {
            self::assertSame('web_ddl_forbidden', $e->errorCode);
        }

        // 5. Configurable FieldNamePolicy rejects forbidden domain field names without hardcoding in Field
        $policy = FieldNamePolicy::forbid(['price'], ['shipping_'], 'custom_policy_violation');
        try {
            Field::text('item.price', 'price', 32, $policy);
            self::fail('Expected custom_policy_violation.');
        } catch (SchemaCompileException $e) {
            self::assertSame('custom_policy_violation', $e->errorCode);
        }
    }

    private function articleType(int $version): TypeDefinition
    {
        $fields = [
            Field::text(id: 'article.title', column: 'title', max: 255)
                ->label('Заголовок')
                ->notNull()
                ->requiredOnCreate()
                ->exposeAs('title')
                ->sinceVersion(1),
        ];
        if ($version >= 2) {
            $fields[] = Field::text(id: 'article.summary', column: 'summary', max: 300)
                ->label('Анонс')
                ->nullableDuringTransition()
                ->exposeAs('summary')
                ->sinceVersion(2);
        }

        return new TypeDefinition(
            typeKey: 'cms.article',
            package: 'flexcms/content',
            tablePrefix: 'ct',
            primaryTable: 'ct_article',
            schemaVersion: $version,
            fields: $fields,
            tables: ['ct_article'],
            indexes: [],
            constraints: [],
            views: [],
        );
    }

    private function articleBasePhp(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;

final class ArticleType
{
    public const string TYPE_KEY = 'cms.article';
    public const string PACKAGE = 'flexcms/content';
    public const string TABLE_PREFIX = 'ct';
    public const string PRIMARY_TABLE = 'ct_article';

    public static function describe(int $version = 1): TypeDefinition
    {
        if (! in_array($version, [1], true)) {
            throw new InvalidArgumentException("Unsupported version: {$version}");
        }

        $fields = [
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
            schemaVersion: $version,
            fields: $fields,
            tables: ['ct_article'],
            indexes: [],
            constraints: [],
            views: [],
        );
    }
}
PHP;
    }

    private function makeContext(): ExecutionContext
    {
        $tenantId = '01950000-0000-7000-8000-000000000010';

        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'admin',
            restoreEpoch: '0000000000000000000000000000000000000000000000000000000000000001',
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }
}
