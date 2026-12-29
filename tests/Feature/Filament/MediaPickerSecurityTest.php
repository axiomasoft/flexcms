<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use FlexCMS\Media\Filament\Components\MediaPickerField;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class MediaPickerSecurityTest extends TestCase
{
    public function test_media_picker_uses_slide_over_and_rejects_cross_site_and_private_assets(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $translator = new Translator(new ArrayLoader, 'en');
        $app->instance('translator', $translator);
        $app->instance('validator', new ValidationFactory($translator, $app));

        try {
            $assets = [
                'file-public-a' => ['siteId' => 'site-a', 'visibility' => 'public', 'authorized' => true],
                'file-private-a' => ['siteId' => 'site-a', 'visibility' => 'private', 'authorized' => true],
                'file-public-b' => ['siteId' => 'site-b', 'visibility' => 'public', 'authorized' => true],
                'file-denied-a' => ['siteId' => 'site-a', 'visibility' => 'public', 'authorized' => false],
            ];

            $field = MediaPickerField::make('hero_image')
                ->forSite('site-a')
                ->targetVisibility('public')
                ->resolveAssetUsing(static fn (string $id): ?array => $assets[$id] ?? null)
                ->authorizeUsing(static fn (): bool => true);

            self::assertTrue($field->getPickerAction()->isModalSlideOver());
            self::assertSame('file-public-a', $field->validateAndDehydrate('file-public-a'));

            foreach (['file-public-b', 'file-private-a', 'file-denied-a', 'missing-id'] as $badId) {
                try {
                    $field->validateAndDehydrate($badId);
                    self::fail("Expected MediaPickerField to reject '{$badId}'.");
                } catch (ValidationException) {
                    self::addToAssertionCount(1);
                }
            }
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
        }
    }
}
