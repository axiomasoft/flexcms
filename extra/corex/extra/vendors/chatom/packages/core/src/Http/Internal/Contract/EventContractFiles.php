<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Events\EventFamily;
use Chatom\Plugins\Internal\PluginContributions;
use Packman\Attributes\Internal;
use RuntimeException;

/** Schemas belong to the resource root of the plugin registering the event family. */
#[Internal]
final class EventContractFiles
{
    public static function directory(): string
    {
        return dirname(__DIR__, 4).'/resources/contracts/events';
    }

    public static function schema(EventFamily|string $name): string
    {
        if (is_string($name)) {
            return self::directory().'/'.$name.'.json';
        }

        if ($name->owner === 'core') {
            return self::directory().'/'.$name->schema.'.json';
        }

        $root = resolve(PluginContributions::class)->graph()->resourceRoot($name->owner)
            ?? throw new RuntimeException('Unknown event schema owner: '.$name->owner);

        return $root.'/contracts/events/'.$name->schema.'.json';
    }
}
