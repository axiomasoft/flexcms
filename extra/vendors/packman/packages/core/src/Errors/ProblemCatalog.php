<?php

declare(strict_types=1);

namespace Packman\Errors;

use Packman\Attributes\Api;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Data\ProblemSource;
use Packman\Errors\Exceptions\ProblemRegistryException;
use Packman\Errors\Internal\CompiledProblemRegistry;
use Packman\Errors\Internal\PackageProblemDefinitions;
use Packman\Errors\Internal\ProblemContribution;

/**
 * Pure-PHP compiler facade producing an immutable {@see ProblemRegistry} from explicit {@see ProblemSource} inputs.
 */
#[Api(since: '1.1')]
final class ProblemCatalog
{
    /**
     * Built-in Packman core error definitions as a {@see ProblemSource}.
     */
    public static function coreSource(string $urnPrefix = 'urn:packman:problem:'): ProblemSource
    {
        return new ProblemSource(
            owner: 'packman',
            provider: new PackageProblemDefinitions($urnPrefix),
            package: 'axiomasoft/packman',
        );
    }

    /**
     * @param  iterable<ProblemSource>  $sources
     *
     * @throws ProblemRegistryException
     */
    public static function compile(iterable $sources, string $urnPrefix = 'urn:packman:problem:'): ProblemRegistry
    {
        $contributions = [];

        foreach ($sources as $source) {
            $contributions[] = new ProblemContribution(
                owner: $source->owner,
                provider: $source->provider,
                package: $source->package,
                sourceRoots: $source->sourceRoots,
            );
        }

        return new CompiledProblemRegistry($contributions, $urnPrefix);
    }
}
