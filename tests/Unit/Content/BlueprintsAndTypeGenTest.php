<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use FlexCMS\Content\Blueprints\BlueprintRegistry;
use FlexCMS\Content\Blueprints\BlueprintTypeGenerator;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\GlobalBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Enums\ContentKind;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class BlueprintsAndTypeGenTest extends TestCase
{
    public function test_content_kind_semantics_and_fluent_blueprint_fields_compile_cleanly(): void
    {
        self::assertTrue(ContentKind::Structure->supportsHierarchy());
        self::assertTrue(ContentKind::Taxonomy->supportsHierarchy());
        self::assertFalse(ContentKind::Collection->supportsHierarchy());

        self::assertTrue(ContentKind::Single->isSingleton());
        self::assertTrue(ContentKind::Global->isSingleton());
        self::assertFalse(ContentKind::Collection->isSingleton());

        self::assertTrue(ContentKind::Collection->hasRoute());
        self::assertFalse(ContentKind::Global->hasRoute());

        $type = new TypeDefinition(
            typeKey: 'studio.article',
            package: 'studio/content-types',
            tablePrefix: 'ct',
            primaryTable: 'ct_article',
            schemaVersion: 2,
            fields: [
                Field::text('studio.article.title', 'title', max: 180)->label('Title')->requiredOnCreate()->notNull(),
                Field::slug('studio.article.slug', 'slug')->label('Slug')->requiredOnCreate(),
                Field::richText('studio.article.body', 'body')->label('Body'),
                Field::blockSlot('studio.article.sections', 'sections', allowedBlocks: ['core.hero', 'core.rich-text'])->label('Sections'),
                Field::decimal('studio.article.rating', 'rating', precision: 5, scale: 2)->label('Rating'),
                Field::boolean('studio.article.featured', 'featured')->label('Featured')->localized(false),
                Field::datetime('studio.article.published_at', 'published_at')->label('Published At'),
                Field::select('studio.article.status', 'status', options: ['draft', 'review', 'published'])->label('Status'),
                Field::media('studio.article.cover', 'cover_file_id')->label('Cover Image'),
                Field::mediaGallery('studio.article.gallery', 'gallery')->label('Gallery'),
                Field::taxonomy('studio.article.tags', 'tags', taxonomyKey: 'studio.tag', multiple: true)->label('Tags'),
                Field::json('studio.article.metadata', 'metadata')->label('Metadata')->withMeta(['editor' => 'json']),
            ],
            tables: ['ct_article'],
            contentKind: ContentKind::Collection,
            routePattern: '/blog/{slug}',
            label: 'Article',
            description: 'Editorial blog article',
        );

        $compiler = new CompileType;
        $plan = $compiler->handle($type);
        self::assertSame('studio.article', $plan->lock->typeKey);
        self::assertNotEmpty($plan->generatedFieldsPhp);
        self::assertArrayHasKey(2, $plan->formRules);
        self::assertCount(12, $plan->formRules[2]);

        $v3 = $type->withFields([
            ...$type->fields,
            Field::decimal('studio.article.read_time', 'read_time', precision: 5, scale: 1)->label('Read Time')->nullableDuringTransition(),
        ], schemaVersion: 3);
        $diffPlan = $compiler->handle($v3, $plan->lock);
        self::assertNotEmpty($diffPlan->sqlStatements);
        self::assertStringContainsString('ALTER TABLE ct_article ADD COLUMN read_time numeric(5,1);', implode("\n", $diffPlan->sqlStatements));

        self::assertSame('collection', $type->toArray()['contentKind']);
        self::assertSame('/blog/{slug}', $type->toArray()['routePattern']);
        self::assertCount(12, $type->fields);
        self::assertFalse($type->fields[5]->localized);
        self::assertSame('json', $type->fields[11]->meta['editor']);
    }

    public function test_blueprint_registry_discovers_directory_and_typegen_emits_valid_php85_dto_and_json_schema(): void
    {
        $tmpDir = sys_get_temp_dir().'/flexcms-bp-test-'.bin2hex(random_bytes(5));
        mkdir($tmpDir, 0700, true);

        try {
            file_put_contents($tmpDir.'/case-study.php', <<<'PHP'
<?php
declare(strict_types=1);
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Content\Enums\ContentKind;

return new TypeDefinition(
    typeKey: 'studio.case_study',
    package: 'studio/content-types',
    tablePrefix: 'ct',
    primaryTable: 'ct_case_study',
    schemaVersion: 1,
    fields: [
        Field::text('studio.case_study.title', 'title', max: 160)->label('Title')->requiredOnCreate()->notNull(),
        Field::slug('studio.case_study.slug', 'slug')->label('Slug')->requiredOnCreate(),
        Field::boolean('studio.case_study.highlighted', 'highlighted')->label('Highlighted'),
        Field::select('studio.case_study.industry', 'industry', options: ['fintech', 'retail', 'saas'])->label('Industry'),
        Field::datetime('studio.case_study.launched_at', 'launched_at')->label('Launched At'),
    ],
    tables: ['ct_case_study'],
    contentKind: ContentKind::Collection,
    routePattern: '/cases/{slug}',
    label: 'Case Study',
);
PHP);
            file_put_contents($tmpDir.'/site-footer.php', <<<'PHP'
<?php
declare(strict_types=1);
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Content\Enums\ContentKind;

return new TypeDefinition(
    typeKey: 'studio.site_footer',
    package: 'studio/content-types',
    tablePrefix: 'ct',
    primaryTable: 'ct_site_footer',
    schemaVersion: 1,
    fields: [
        Field::text('studio.site_footer.copyright', 'copyright', max: 200)->label('Copyright')->requiredOnCreate()->notNull(),
    ],
    tables: ['ct_site_footer'],
    contentKind: ContentKind::Global,
    label: 'Site Footer',
);
PHP);

            $registry = new BlueprintRegistry;
            $registry->discoverFromDirectory($tmpDir);

            self::assertCount(2, $registry->all());
            self::assertCount(1, $registry->byKind(ContentKind::Collection));
            self::assertCount(1, $registry->byKind(ContentKind::Global));

            $caseStudy = $registry->get('studio.case_study');
            self::assertInstanceOf(TypeDefinition::class, $caseStudy);

            $generator = new BlueprintTypeGenerator;
            $phpCode = $generator->generatePhpDto($caseStudy, 'Tests\\Generated\\Blueprints');
            $dtoFile = $tmpDir.'/StudioCaseStudyData.php';
            file_put_contents($dtoFile, $phpCode);

            $lintOut = [];
            $lintExit = 0;
            exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($dtoFile)), $lintOut, $lintExit);
            self::assertSame(0, $lintExit, implode("\n", $lintOut));
            self::assertStringContainsString('final readonly class StudioCaseStudyData', $phpCode);
            self::assertStringContainsString('public string $title', $phpCode);
            self::assertStringContainsString('?DateTimeImmutable $launchedAt', $phpCode);

            $schema = $generator->generateJsonSchema($caseStudy);
            self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
            self::assertSame('object', $schema['type']);
            self::assertSame(['title', 'slug', 'highlighted'], $schema['required']);
            self::assertIsArray($schema['properties']);
            self::assertSame(['fintech', 'retail', 'saas'], $schema['properties']['industry']['enum']);
            self::assertSame('date-time', $schema['properties']['launched_at']['format']);
        } finally {
            $globbed = glob($tmpDir.'/*');
            foreach (is_array($globbed) ? $globbed : [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }

    public function test_global_body_round_trip_and_code_rejection(): void
    {
        $ctx = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000002',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000002', 'site', '01950000-0000-7000-8000-000000000003'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );

        $body = GlobalBody::fromArray([
            'handle' => 'site_header',
            'values' => [
                'siteName' => 'FlexCMS Studio',
                'ctaLabel' => 'Get Started',
            ],
        ]);

        $draft = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Global,
            key: new DocumentKey($ctx, 'global-header', 'en'),
            version: 1,
            baseRevision: null,
            body: $body,
        );

        $envelope = $draft->toEnvelopeArray();
        self::assertSame('site_header', $envelope['handle']);
        self::assertSame('FlexCMS Studio', $envelope['values']['siteName']);

        $decoded = DraftDocument::fromEnvelopeArray($ctx, NodeKind::Global, $envelope, 1);
        self::assertInstanceOf(GlobalBody::class, $decoded->body);
        self::assertSame($draft->canonicalHash(), $decoded->canonicalHash());

        $this->expectException(ContentException::class);
        GlobalBody::fromArray([
            'handle' => 'Invalid Handle!',
            'values' => [],
        ]);
    }
}
