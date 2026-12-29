<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Bootstrap;

use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Internal\Services\ActivityRebuilder;
use Chatom\Repair\Internal\Services\MemberCountRebuilder;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Repair\Internal\Services\PublicReadRebuilder;
use Chatom\Repair\Internal\Services\ReactionRebuilder;
use Chatom\Repair\Internal\Services\ThreadRootRebuilder;
use Chatom\Repair\Internal\Services\VerifyOnlyRebuilder;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Attributes\Internal;

/** Core PRJ-* rebuilders (tagged); plugin rebuilders come from the plugin graph. */
#[Internal]
final class RepairBindings
{
    public static function register(Application $app): void
    {
        $app->tag([
            MemberCountRebuilder::class,
            ActivityRebuilder::class,
            ReactionRebuilder::class,
            PublicReadRebuilder::class,
            ThreadRootRebuilder::class,
        ], 'chatom.repair.rebuilders');

        foreach ([
            ProjectionCode::Position,
            ProjectionCode::Revision,
            ProjectionCode::Receipt,
            ProjectionCode::Attempt,
        ] as $code) {
            $bound = $code;
            $abstract = 'chatom.repair.verify.'.$bound->value;
            $app->singleton($abstract, static fn (): VerifyOnlyRebuilder => new VerifyOnlyRebuilder($bound));
            $app->tag([$abstract], 'chatom.repair.rebuilders');
        }

        $app->singleton(
            ProjectionRepairRegistry::class,
            static fn (Application $app): ProjectionRepairRegistry => new ProjectionRepairRegistry([
                ...self::projectionRebuilders($app->tagged('chatom.repair.rebuilders')),
                ...$app->make(PluginContributions::class)->rebuilders(),
            ]),
        );
    }

    /**
     * @param  iterable<mixed>  $rebuilders
     * @return list<ProjectionRebuilder>
     */
    private static function projectionRebuilders(iterable $rebuilders): array
    {
        $result = [];

        foreach ($rebuilders as $rebuilder) {
            if (! $rebuilder instanceof ProjectionRebuilder) {
                throw new LogicException('Invalid tagged projection rebuilder.');
            }
            $result[] = $rebuilder;
        }

        return $result;
    }
}
