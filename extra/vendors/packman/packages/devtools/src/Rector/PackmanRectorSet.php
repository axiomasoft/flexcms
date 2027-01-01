<?php

declare(strict_types=1);

namespace Packman\DevTools\Rector;

use Packman\Attributes\Api;
use Packman\DevTools\Internal\Rector\ArrayDimFetchContextNodeVisitor;
use Packman\DevTools\Rector\Rules\Boundaries\BoundarySafeStringClassRector;
use Packman\DevTools\Rector\Rules\Laravel\DispatchToHelperFunctionsRector;
use Packman\DevTools\Rector\Rules\Laravel\ServerVariableToRequestFacadeRector;
use Rector\Config\RectorConfig;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Set\ValueObject\SetList;

/**
 * Reusable Packman Rector configuration bundling PHP 8.5 quality sets and boundary-safe custom rules.
 */
#[Api(since: '1.0')]
final class PackmanRectorSet
{
    /** @param list<string> $skipPaths */
    public static function configure(RectorConfig $rectorConfig, array $skipPaths = []): void
    {
        $sets = RectorConfig::configure()
            ->withPhpSets(php85: true)
            ->withSets([
                SetList::CODE_QUALITY,
                SetList::DEAD_CODE,
                SetList::TYPE_DECLARATION,
            ]);
        $sets($rectorConfig);

        $rectorConfig->singleton(ArrayDimFetchContextNodeVisitor::class);

        $rectorConfig->rules([
            ServerVariableToRequestFacadeRector::class,
            DispatchToHelperFunctionsRector::class,
            BoundarySafeStringClassRector::class,
        ]);

        // The PHP 5.5 set in some Rector releases rewrites optional package probes
        // before our boundary-aware rule sees them. Keep the override version-aware.
        if (class_exists(StringClassNameToClassConstantRector::class)) {
            $skipPaths[] = StringClassNameToClassConstantRector::class;
        }

        if ($skipPaths !== []) {
            $rectorConfig->skip($skipPaths);
        }
    }
}
