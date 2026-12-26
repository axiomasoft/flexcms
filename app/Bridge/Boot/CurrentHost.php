<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use App\Providers\PublicationBindings;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Forms\FormsServiceProvider;
use FlexCMS\MediaPublication\MediaPublicationServiceProvider;
use FlexCMS\Publication\PublicationServiceProvider;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\RenderServiceProvider;
use Illuminate\Foundation\Application;
use RuntimeException;

final class CurrentHost
{
    // Sites binds the principal first. Media decorates it. SitePanel owns Extensions registration.
    public const array PROVIDERS = [
        RenderServiceProvider::class, MediaPublicationServiceProvider::class, ContentServiceProvider::class,
        PublicationServiceProvider::class, PublicationBindings::class,
        FormsServiceProvider::class,
    ];

    public static function register(Application $app, ProfileBootPlan $plan): void
    {
        $release = $plan->release;
        if ($plan->schemaModules !== SchemaComposition::CURRENT || $release['providers'] !== self::PROVIDERS) {
            throw new RuntimeException('release composition');
        }
        $root = $app->basePath();
        self::verify($root, [
            'profiles/schema-map.json' => $plan->schemaMap,
            'composer.lock' => $plan->lock,
            'bootstrap/schema-plan.json' => $release['schemaPlan'],
            'bootstrap/cache/flex-blocks.php' => $release['blocks'],
            'public/build/manifest.json' => $release['assets'],
        ]);
        $schema = json_decode(file_get_contents("$root/bootstrap/schema-plan.json"), true, flags: JSON_THROW_ON_ERROR);
        self::verify($root, $schema['migrations']);

        $registry = BlockRegistry::fromCacheFile(
            "$root/bootstrap/cache/flex-blocks.php",
            array_map(static fn ($path) => "$root/$path", $release['roots']),
            "$root/bootstrap/views", "$root/public/assets",
        );
        if ($registry->profile !== $plan->profile || $registry->releaseId !== $release['id']) {
            throw new RuntimeException('foreign block registry');
        }
        $app->instance(BlockRegistry::class, $registry);
        $optional = $release['optionalProviders'] ?? $app['config']->get('flexcms.optional_providers', []);
        foreach ([...self::PROVIDERS, ...(is_array($optional) ? $optional : [])] as $class) {
            if (is_string($class) && class_exists($class)) {
                $app->register($class);
            }
        }
    }

    private static function verify(string $root, array $pins): void
    {
        foreach ($pins as $path => $digest) {
            $file = "$root/$path";
            if (realpath($file) !== $file || ! is_file($file) || ! hash_equals($digest, hash_file('sha256', $file))) {
                throw new RuntimeException("release digest $path");
            }
        }
    }
}
