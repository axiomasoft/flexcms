<?php

declare(strict_types=1);

namespace Tests\Unit\Forms;

use CoreX\Context\Data\PhysicalBinding;
use FlexCMS\Forms\PresentForm;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Sites\SiteScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(PresentForm::class)]
final class PresentFormTest extends TestCase
{
    private ?SiteScope $scope = null;

    private ?PresentForm $presenter = null;

    protected function setUp(): void
    {
        $this->scope = new SiteScope(
            'inst-1',
            'acc-1',
            null,
            'site-1',
            'ru',
            new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64)),
            1,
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

    private function scope(): SiteScope
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }

    private function presenter(): PresentForm
    {
        return $this->presenter ?? throw new \LogicException('Fixture not initialized.');
    }
}
