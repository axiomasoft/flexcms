<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Outbox;

use Flex\Forms\Events\SubmissionReceived;
use Flex\Forms\FormsModule;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Messaging\StoredEvent;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\PublicationModule;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class StoredEventTest extends TestCase
{
    public function test_modules_keep_the_event_and_consumer_names_of_the_stored_rows(): void
    {
        $events = [];
        foreach ((new ModuleDiscoverer)->discover(['core' => [FormsModule::class, PublicationModule::class]]) as $module) {
            $events[$module->name] = $module->events;
        }

        self::assertSame(['forms.submission.received.v1'], $events[FormsModule::PACKAGE]['publishes'] ?? null);
        self::assertSame(['publication.released.v1'], $events[PublicationModule::PACKAGE]['publishes'] ?? null);
        self::assertSame(
            [['forms.submission.received', 1, 'flexcms/forms:deliver_submission']],
            array_map(static fn (array $consumer): array => [$consumer['event'], $consumer['version'], $consumer['consumer'] ?? null], $events[FormsModule::PACKAGE]['consumers'] ?? []),
        );
        self::assertSame(
            ['flexcms/publication:warm_published_page', 'flexcms/publication:index_published_pages'],
            array_column($events[PublicationModule::PACKAGE]['consumers'] ?? [], 'consumer'),
        );
    }

    public function test_a_payload_restores_the_event_and_a_damaged_one_is_an_error(): void
    {
        $payload = ['previousReleaseNo' => null, 'releaseNo' => 2, 'manifestHash' => 'h', 'restoreEpoch' => 'e', 'siteId' => 's', '_context' => []];

        self::assertEquals(new PublicationReleased(null, 2, 'h', 'e'), StoredEvent::restore(PublicationReleased::class, $payload));

        foreach ([['releaseNo' => '2'] + $payload, array_diff_key($payload, ['manifestHash' => 1])] as $damaged) {
            try {
                StoredEvent::restore(PublicationReleased::class, $damaged);
                self::fail('A damaged payload must not look like a processed event.');
            } catch (\TypeError $error) {
                self::assertStringContainsString(PublicationReleased::class, $error->getMessage());
            }
        }
    }

    /** @return iterable<string, array{array<array-key, class-string>}> */
    public static function invalidConsumers(): iterable
    {
        yield 'no handle' => [['c' => stdClass::class]];
        yield 'event without a contract' => [['c' => HandlesPlainObject::class]];
        yield 'event with an object property' => [['c' => HandlesObjectProperty::class]];
        yield 'event with private promoted property' => [['c' => HandlesPrivateProperty::class]];
        yield 'consumer with non-public handle' => [['c' => NonPublicHandle::class]];
        yield 'consumer with extra required param' => [['c' => ExtraParamHandle::class]];
    }

    public function test_event_dto_constructors_validate_invariants(): void
    {
        foreach ([
            static fn (): mixed => new PublicationReleased(null, 0, 'h', 'e'),
            static fn (): mixed => new PublicationReleased(0, 1, 'h', 'e'),
            static fn (): mixed => new PublicationReleased(null, 1, ' ', 'e'),
            static fn (): mixed => new PublicationReleased(null, 1, 'h', ''),
            static fn (): mixed => new SubmissionReceived('', 'f1', 'contact', '2026-01-01T00:00:00Z'),
            static fn (): mixed => new SubmissionReceived('s1', 'f1', 'contact', 'not-a-date'),
        ] as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException for invalid event DTO.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    /** @param array<array-key, class-string> $consumers */
    #[DataProvider('invalidConsumers')]
    public function test_an_invalid_declaration_fails_when_modules_are_compiled(array $consumers): void
    {
        $this->expectException(LogicException::class);

        StoredEvent::expand(['consumers' => $consumers]);
    }
}

final class HandlesPlainObject {}

#[StoredEvent('test.object')]
final readonly class ObjectProperty
{
    public function __construct(public stdClass $value) {}
}

final class HandlesObjectProperty {}

#[StoredEvent('test.private')]
final readonly class PrivateProperty
{
    public function __construct(private string $secret) {}

    public function read(): string
    {
        return $this->secret;
    }
}

final class HandlesPrivateProperty
{
    public function handle(ExecutionContext $ctx, PrivateProperty $event): void
    {
        $ctx->locale === '' && $event->read() === '';
    }
}

final class NonPublicHandle
{
    public function invoke(ExecutionContext $ctx, PublicationReleased $event): void
    {
        $this->handle($ctx, $event);
    }

    private function handle(ExecutionContext $ctx, PublicationReleased $event): void
    {
        $ctx->locale === '' && $event->releaseNo === 0;
    }
}

final class ExtraParamHandle
{
    public function handle(ExecutionContext $ctx, PublicationReleased $event, string $extra): void
    {
        $ctx->locale === '' && $event->releaseNo === 0 && $extra === '';
    }
}
