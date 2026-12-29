<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Add a test stage through the plugin graph, with the same checks as a companion contribution. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PipelineTesting
{
    public static function stage(Application $app, StageDefinition $stage): void
    {
        $handler = $stage->handler;
        $namespace = $handler === null ? __NAMESPACE__ : FixturePlugins::namespaceOf($handler);

        if ($handler !== null && $handler !== $stage->handler) {
            $original = $stage->handler;
            $app->bind($handler, static fn () => $app->make($original));
            $stage = $stage->handledBy($handler);
        }
        FixturePlugins::add($app, $namespace, [['stage', [$stage]]], 'pipeline');
    }
}
