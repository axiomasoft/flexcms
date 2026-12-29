<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Testkit\PackageTestCase;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class StageContractTestCase extends PackageTestCase
{
    abstract protected function stage(): StageDefinition;

    abstract protected function context(): OperationContext;

    /** The fact the stage must put on the context. */
    abstract protected function expectedFact(): object;

    public function test_stage_handles_context(): void
    {
        $definition = $this->stage();
        self::assertEquals($definition, unserialize(serialize($definition)));
        self::assertNotNull($definition->handler);
        $handler = $this->application()->make($definition->handler);
        self::assertInstanceOf(Stage::class, $handler);
        $context = $this->context();
        $handler->handle($context);
        $expected = $this->expectedFact();
        self::assertTrue($context->has($expected::class));
        self::assertEquals($expected, $context->get($expected::class));
    }
}
