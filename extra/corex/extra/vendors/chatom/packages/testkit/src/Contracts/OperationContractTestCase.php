<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Testkit\PackageTestCase;
use Illuminate\Testing\TestResponse;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Symfony\Component\HttpFoundation\Response;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class OperationContractTestCase extends PackageTestCase
{
    abstract protected function prepareOperation(): void;

    /** @return TestResponse<Response> */
    abstract protected function performUnauthorizedOperation(): TestResponse;

    /** @return array<string, mixed> */
    abstract protected function effects(): array;

    public function test_unauthorized_writes_nothing(): void
    {
        $this->prepareOperation();
        $before = $this->effects();
        $this->performUnauthorizedOperation()->assertForbidden();
        self::assertEquals($before, $this->effects(), 'An unauthorized operation produced effects.');
    }
}
