<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Testkit\PackageTestCase;
use Illuminate\Testing\TestResponse;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Symfony\Component\HttpFoundation\Response;

/** Exercise a handler through its authorized action boundary, including receipts. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class HandlerContractTestCase extends PackageTestCase
{
    abstract protected function prepareAction(): void;

    /** @return TestResponse<Response> */
    abstract protected function performAction(string $key, bool $authorized): TestResponse;

    /**
     * DB rows, emitted effects and external spy calls that this action can change.
     *
     * @return array<string, mixed>
     */
    abstract protected function effects(): array;

    /**
     * Whether the unauthorized caller may still view the action's channel. A visible channel refuses the action with
     * 403; an invisible one answers like a missing one (404). Override with false when the fixture's refused caller
     * sits outside the channel.
     */
    protected function unauthorizedCallerCanViewChannel(): bool
    {
        return true;
    }

    public function test_same_action_key_replays(): void
    {
        $this->prepareAction();
        $before = $this->effects();
        $first = $this->performAction('contract-replay', true)->assertSuccessful()->json();
        $after = $this->effects();
        self::assertNotEquals($before, $after, 'The fixture must exercise a real write.');
        $second = $this->performAction('contract-replay', true)->assertSuccessful()->json();
        self::assertEquals($first, $second);
        self::assertEquals($after, $this->effects(), 'Replay wrote additional effects.');
    }

    public function test_unauthorized_writes_nothing(): void
    {
        $this->prepareAction();
        $before = $this->effects();
        // 403 when the caller may view the channel, 404 when it may not (the invisible channel answers like a missing
        // one): a handler that answers 404 for a visible channel hides a refusal behind "not found".
        self::assertSame($this->unauthorizedCallerCanViewChannel() ? 403 : 404, $this->performAction('contract-denied', false)->baseResponse->getStatusCode(), 'An unauthorized action was not refused with the status its channel visibility calls for.');
        self::assertEquals($before, $this->effects(), 'An unauthorized action produced effects.');
    }
}
