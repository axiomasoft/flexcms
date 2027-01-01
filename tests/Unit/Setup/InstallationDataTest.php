<?php

declare(strict_types=1);

namespace Tests\Unit\Setup;

use Flex\Setup\Data\PublishedHome;
use Flex\Setup\Data\SetupProbeExpectation;
use Flex\Setup\InstallFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstallationDataTest extends TestCase
{
    /** @return iterable<string, array{string, int, int}> */
    public static function invalidPublications(): iterable
    {
        yield 'missing page' => ['', 1, 1];
        yield 'invalid revision' => ['home', 0, 1];
        yield 'invalid generation' => ['home', 1, -1];
    }

    #[DataProvider('invalidPublications')]
    public function test_a_probe_needs_a_complete_release_identity(string $node, int $revision, int $generation): void
    {
        $this->expectException(InstallFailure::class);
        $this->expectExceptionMessage('publication_conflict');

        new PublishedHome($node, $revision, $generation);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidExpectations(): iterable
    {
        yield 'absolute URI' => ['https://foreign.invalid', 'ok', 'status'];
        yield 'network path reference' => ['//foreign.invalid', 'ok', 'status'];
        yield 'backslash' => ['/\\foreign.invalid', 'ok', 'status'];
        yield 'line break' => ["/path\nHost: foreign.invalid", 'ok', 'status'];
        yield 'empty assertion' => ['/health', '', 'status'];
        yield 'missing failure code' => ['/health', 'ok', ''];
    }

    #[DataProvider('invalidExpectations')]
    public function test_module_probes_cannot_change_host_or_skip_the_assertion(string $path, string $contains, string $code): void
    {
        $this->expectException(InstallFailure::class);
        $this->expectExceptionMessage('invalid_probe_expectation');

        new SetupProbeExpectation($path, $contains, $code);
    }
}
