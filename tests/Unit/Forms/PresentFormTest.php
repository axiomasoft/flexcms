<?php

declare(strict_types=1);

namespace Tests\Unit\Forms;

use FlexCMS\Forms\FormsModule;
use FlexCMS\Forms\PresentForm;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Modules\Compiler\ModuleCompiler;
use FlexCMS\Foundation\Modules\Discovery\ModuleDiscoverer;
use FlexCMS\Foundation\Modules\Enums\DiscoverySource;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Render\Data\BlockPresentation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Enums\IsolationMode;

#[CoversClass(PresentForm::class)]
final class PresentFormTest extends TestCase
{
    private ?ExecutionContext $scope = null;

    private ?PresentForm $presenter = null;

    protected function setUp(): void
    {
        $this->scope = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $this->presenter = new PresentForm;
    }

    public function test_respond_passes_through_when_no_contact_form_applies(): void
    {
        $hero = new BlockPresentation('h1', 'core.hero', 'default', 'main', (object) ['title' => 'Hi']);
        $contact = new BlockPresentation('f1', 'forms.contact', 'default', 'main', (object) ['title' => 'Contact']);
        $expected = new Response('ok', 200);

        $calls = 0;
        $next = static function () use (&$calls, $expected): Response {
            $calls++;

            return $expected;
        };

        $nonFormPage = new PageView(status: 200, code: 'ok', headers: [], owner: 'cms.content', presentations: [$hero]);
        self::assertSame($expected, $this->presenter()->respond($this->scope(), $nonFormPage, $next));

        $notFoundPage = new PageView(status: 404, code: 'not_found', headers: [], owner: 'cms.content', presentations: [$contact]);
        self::assertSame($expected, $this->presenter()->respond($this->scope(), $notFoundPage, $next));

        $otherOwnerPage = new PageView(status: 200, code: 'ok', headers: [], owner: 'store.catalog', presentations: [$contact]);
        self::assertSame($expected, $this->presenter()->respond($this->scope(), $otherOwnerPage, $next));

        self::assertSame(3, $calls);
    }

    public function test_present_returns_non_contact_blocks_unchanged_without_touching_session(): void
    {
        $hero = new BlockPresentation('h1', 'core.hero', 'default', 'main', (object) ['title' => 'Hello']);
        $cta = new BlockPresentation('c1', 'core.cta', 'primary', 'actions', (object) ['label' => 'Go']);
        $page = new PageView(status: 200, code: 'ok', headers: [], owner: 'cms.content', presentations: [$hero, $cta]);

        $presented = $this->presenter()->present($this->scope(), $page);

        self::assertSame([$hero, $cta], $presented);
    }

    public function test_forms_module_compiles_offline_with_operations_routes_and_permissions(): void
    {
        $compiled = (new ModuleCompiler)->compile([
            (new ModuleDiscoverer)->fromDefinition(new FormsModule, DiscoverySource::Official),
        ]);

        self::assertFalse($compiled->containsClosures);
        self::assertSame('flexcms/forms', $compiled->permissionTable['forms.read']);
        self::assertSame('flexcms/forms', $compiled->permissionTable['forms.manage']);
        self::assertSame('flexcms/forms', $compiled->permissionTable['submissions.read']);
        self::assertSame('flexcms/forms', $compiled->permissionTable['submissions.delete']);
        self::assertSame('flexcms/forms', $compiled->operationTable['forms.submit']);
        self::assertSame('flexcms/forms', $compiled->blockTable['forms.contact']);
        self::assertArrayHasKey('POST /api/v1/forms/submit', $compiled->routeTable);
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }

    private function presenter(): PresentForm
    {
        return $this->presenter ?? throw new \LogicException('Fixture not initialized.');
    }
}
