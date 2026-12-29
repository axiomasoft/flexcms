<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Contributions;

use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Packman\Attributes\Internal;

/** Shared typed stage factories. It registers nothing and is not a registry. */
#[Internal]
final class ForumOperationStages
{
    /** @param class-string<Stage> $handler */
    public static function authorize(string $id, string $handler, string ...$operations): StageDefinition
    {
        return StageDefinition::make($id)->for(...$operations)->in(Phase::Authorize)->handledBy($handler);
    }

    /**
     * The same Authorize stage again inside the space transaction: it locks the channel row, then the actor's seat,
     * and repeats its decision on those rows (ForumActorGuard).
     *
     * @param  class-string<Stage>  $handler
     */
    public static function reauthorize(string $id, string $handler, string ...$operations): StageDefinition
    {
        return StageDefinition::make($id)->for(...$operations)->in(Phase::Reauthorize)->handledBy($handler);
    }

    /** @param class-string<Stage> $handler */
    public static function persist(string $id, string $handler, string $operation): StageDefinition
    {
        return StageDefinition::make($id)->for($operation)->in(Phase::Persist)->effects(Effects::Db)->handledBy($handler);
    }
}
