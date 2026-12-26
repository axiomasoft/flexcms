<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use DomainException;
use FlexCMS\Render\Internal\TemplateGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TemplateGuard::class)]
final class TemplateGuardTest extends TestCase
{
    public function test_accepts_pure_blade_template(): void
    {
        $source = <<<'BLADE'
        <section data-widget-root="hero">
            <h1>{{ $view->title }}</h1>
            {{-- @php is allowed inside blade comment --}}
            <p>{{ $view->summary }}</p>
        </section>
        BLADE;

        TemplateGuard::assertSafeTemplate($source, 'hero.blade.php');
        self::addToAssertionCount(1);
    }

    public function test_rejects_forbidden_constructs_and_raw_php_even_in_comments(): void
    {
        $cases = [
            'php_tag' => '{{-- <?php echo 1; ?> --}}',
            'php_tag_short' => '<?= $x ?>',
            'blade_php_directive' => '@php $a = 1; @endphp',
            'blade_inject_directive' => "@inject('svc', 'App\\\\Service')",
            'blade_include_forbidden' => "@include('partials.nav')",
            'blade_include_if_forbidden' => "@includeIf('partials.nav')",
            'blade_each_forbidden' => "@each('item', \$items, 'item')",
            'livewire_directive' => "@livewire('counter')",
            'livewire_attribute' => '<button wire:click="save">Save</button>',
            'container_lookup_app' => '{{ app("config")->get("app.name") }}',
            'container_lookup_resolve' => '{{ resolve("foo") }}',
            'framework_or_db_call_db' => '{{ DB::table("users")->count() }}',
            'framework_or_db_call_ns' => '{{ Illuminate\\Support\\Str::slug("a") }}',
            'inline_script_forbidden' => '<script>alert(1)</script>',
        ];

        foreach ($cases as $label => $snippet) {
            try {
                TemplateGuard::assertSafeTemplate($snippet, "{$label}.blade.php");
                self::fail("Expected DomainException for forbidden construct '{$label}'.");
            } catch (DomainException $e) {
                self::assertStringStartsWith('forbidden_template_construct:', $e->getMessage());
            }
        }
    }

    public function test_enforces_single_dom_owner_in_template_and_rendered_html(): void
    {
        try {
            TemplateGuard::assertSafeTemplate(
                '<div data-widget-root="a"></div><div data-widget-root="b"></div>',
                'double.blade.php',
            );
            self::fail('Expected second_dom_owner in template.');
        } catch (DomainException $e) {
            self::assertStringStartsWith('second_dom_owner:', $e->getMessage());
        }

        TemplateGuard::assertSingleDomOwnerInHtml('<div data-widget-root="a"></div><div data-widget-root="b"></div>');

        foreach ([
            '<div data-widget-root="dup"></div><div data-widget-root="dup"></div>',
            '<script>console.log(1)</script>',
            '<div wire:id="123"></div>',
        ] as $html) {
            try {
                TemplateGuard::assertSingleDomOwnerInHtml($html);
                self::fail("Expected second_dom_owner for HTML: {$html}");
            } catch (DomainException $e) {
                self::assertStringStartsWith('second_dom_owner:', $e->getMessage());
            }
        }
    }

    public function test_extracts_active_properties_and_reports_missing_required_slots(): void
    {
        $source = <<<'BLADE'
        {{-- {{ $view->commentedSlot }} --}}
        <!-- {{ $view->htmlCommentSlot }} -->
        <article>
            <h1>{{ $view->title }}</h1>
            <p>{{ $view?->body }}</p>
            <span>{{ $other->ignored }}</span>
        </article>
        BLADE;

        $props = TemplateGuard::extractPropertiesForVariables($source, ['view']);
        self::assertSame(['title', 'body'], $props);

        $missing = TemplateGuard::missingRequiredSlots($source, ['title', 'body', 'cta'], ['view']);
        self::assertSame(['cta'], $missing);
        self::assertSame([], TemplateGuard::missingRequiredSlots($source, ['title'], ['view']));
    }
}
