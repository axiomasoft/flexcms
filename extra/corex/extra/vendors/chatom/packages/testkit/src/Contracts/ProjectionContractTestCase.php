<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Testkit\PackageTestCase;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class ProjectionContractTestCase extends PackageTestCase
{
    /** Seed two viewers with distinct private state. */
    abstract protected function prepareProjection(): void;

    /** @return array<string, mixed> */
    abstract protected function projection(string $viewer): array;

    /**
     * Expected public fields plus this viewer's own private state.
     *
     * @return array<string, mixed>
     */
    abstract protected function expectedProjection(string $viewer): array;

    /** @return array{string, string} */
    abstract protected function viewers(): array;

    public function test_viewer_projection_hides_foreign_state(): void
    {
        $this->prepareProjection();
        [$first, $second] = $this->viewers();
        self::assertNotSame($first, $second);
        self::assertNotEquals($this->expectedProjection($first), $this->expectedProjection($second), 'Use distinct private states.');

        foreach ([$first, $second] as $viewer) {
            self::assertEquals($this->expectedProjection($viewer), $this->projection($viewer));
        }
    }
}
