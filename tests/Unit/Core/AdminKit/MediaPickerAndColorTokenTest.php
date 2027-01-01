<?php

declare(strict_types=1);

namespace Tests\Unit\Core\AdminKit;

use Filament\Support\Colors\ColorManager;
use Filament\Support\Facades\FilamentColor;
use Flex\AdminKit\Components\ColorTokenField;
use Flex\AdminKit\Components\MediaPickerField;
use Flex\AdminKit\Data\PanelBrand;
use Flex\AdminKit\Http\Middleware\ApplySitePanelColors;
use Flex\Dam\Dam\AssetUrlBuilder;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Enums\AssetStatus;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class MediaPickerAndColorTokenTest extends TestCase
{
    public function test_media_picker_builds_dam_public_url_and_enforces_scope_dimension(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $translator = new Translator(new ArrayLoader, 'en');
        $app->instance('translator', $translator);
        $app->instance('validator', new ValidationFactory($translator, $app));

        try {
            $scopeA = new ScopeDimension('tenant-1', 'site', 'site-a');
            $assets = [
                'ok-a' => ['tenantId' => 'tenant-1', 'scopeType' => 'site', 'scopeId' => 'site-a', 'visibility' => 'public', 'authorized' => true],
                'wrong-site' => ['tenantId' => 'tenant-1', 'scopeType' => 'site', 'scopeId' => 'site-b', 'visibility' => 'public', 'authorized' => true],
                'wrong-tenant' => ['tenantId' => 'tenant-2', 'scopeType' => 'site', 'scopeId' => 'site-a', 'visibility' => 'public', 'authorized' => true],
                'wrong-type' => ['tenantId' => 'tenant-1', 'scopeType' => 'workspace', 'scopeId' => 'site-a', 'visibility' => 'public', 'authorized' => true],
                'private-a' => ['tenantId' => 'tenant-1', 'scopeType' => 'site', 'scopeId' => 'site-a', 'visibility' => 'private', 'authorized' => true],
            ];

            $field = MediaPickerField::make('og_image_id')
                ->forScope($scopeA)
                ->targetVisibility(AssetVisibility::Public)
                ->resolveAssetUsing(static fn (string $id): ?array => $assets[$id] ?? null);

            self::assertSame('flex-admin-kit::filament.media-picker-field', $field->getView());
            self::assertSame('ok-a', $field->validateAndDehydrate('ok-a'));

            foreach (['wrong-site', 'wrong-tenant', 'wrong-type', 'private-a', 'missing'] as $badId) {
                try {
                    $field->validateAndDehydrate($badId);
                    self::fail("Expected MediaPickerField to reject '{$badId}'.");
                } catch (ValidationException) {
                    self::addToAssertionCount(1);
                }
            }

            // AssetUrlBuilder generates SEO-friendly /media/p/ URL with zero raw SHA-256.
            $record = new AssetRecord(
                id: '01950000-0000-7000-8000-000000006001',
                installationId: '01950000-0000-7000-8000-000000000001',
                scopeType: 'site',
                scopeId: 'site-a',
                folderId: null,
                shortId: 'ab12cd34',
                slug: 'hero-banner',
                blobId: null,
                sha256: str_repeat('a', 64),
                mimeType: 'image/webp',
                kind: 'image',
                sizeBytes: 1234,
                width: 1200,
                height: 630,
                focalX: 0.5,
                focalY: 0.5,
                visibility: AssetVisibility::Public,
                status: AssetStatus::Active,
                altDefault: 'Hero',
                title: 'Hero',
                version: 2,
                uploadedBy: null,
                deletedAt: null,
                revokedAt: null,
            );
            $url = $field->previewUrl($record, scopeHandle: 'main-site');
            self::assertIsString($url);
            self::assertStringStartsWith('/media/p/main-site/ab12cd34/v2-', $url);
            self::assertStringEndsWith('/hero-banner-400w.webp', $url);
            (new AssetUrlBuilder)->assertNoRawSha256($url);
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
        }
    }

    public function test_color_token_field_and_middleware_sanitize_and_register_per_site_colors(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $translator = new Translator(new ArrayLoader, 'en');
        $app->instance('translator', $translator);
        $app->instance('validator', new ValidationFactory($translator, $app));
        $colorManager = new ColorManager;
        $app->instance(ColorManager::class, $colorManager);

        try {
            $field = ColorTokenField::make('primary_color');
            self::assertSame('oklch(0.62 0.21 25)', $field->sanitizeOrFail('oklch(0.62 0.21 25)'));
            self::assertSame('#1a2b3c', $field->sanitizeOrFail(' #1a2b3c '));

            try {
                $field->sanitizeOrFail('red; background:url(javascript:alert(1))');
                self::fail('Expected ColorTokenField to reject CSS injection.');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }

            $middleware = new ApplySitePanelColors(
                new PanelBrand(color: '#0ea5e9'),
                new ContextStateHolder,
                new CascadeSettingsStore(self::createStub(ConnectionResolverInterface::class)),
            );
            $response = $middleware->handle(Request::create('/admin'), static fn (): Response => new Response('ok'));
            self::assertSame(200, $response->getStatusCode());
            self::assertNotNull(FilamentColor::getColor('primary'));
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
        }
    }
}
