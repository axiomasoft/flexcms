<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

use App\Providers\PublicationBindings;
use CoreX\Schema\Data\SchemaComposition;
use FlexCMS\Content\ContentServiceProvider;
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
            'config/platform/schema-map.json' => $plan->schemaMap,
            'composer.lock' => $plan->lock,
            'bootstrap/schema-plan.json' => $release['schemaPlan'],
            'bootstrap/cache/flex-blocks.php' => $release['blocks'],
            'public/build/manifest.json' => $release['assets'],
        ]);
        $schemaJson = file_get_contents("$root/bootstrap/schema-plan.json");
        if ($schemaJson === false) {
            throw new RuntimeException('release schema plan');
        }
        $schema = json_decode($schemaJson, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($schema) || ! is_array($schema['migrations'] ?? null)) {
            throw new RuntimeException('release schema plan');
        }
        self::verify($root, $schema['migrations']);

        $roots = $release['roots'] ?? null;
        if (! is_array($roots)) {
            throw new RuntimeException('release block roots');
        }
        /** @var array<string, string> $rootMap */
        $rootMap = [];
        foreach ($roots as $key => $path) {
            if (! is_string($key) || ! is_string($path)) {
                throw new RuntimeException('release block roots');
            }
            $rootMap[$key] = "$root/$path";
        }
        $registry = BlockRegistry::fromCacheFile(
            "$root/bootstrap/cache/flex-blocks.php",
            $rootMap,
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

    /** @param  array<array-key, mixed>  $pins */
    private static function verify(string $root, array $pins): void
    {
        foreach ($pins as $path => $digest) {
            if (! is_string($path) || ! is_string($digest)) {
                throw new RuntimeException('release digest');
            }
            $file = "$root/$path";
            $actual = is_file($file) ? hash_file('sha256', $file) : false;
            if (realpath($file) !== $file || $actual === false || ! hash_equals($digest, $actual)) {
                throw new RuntimeException("release digest $path");
            }
        }
    }
}
