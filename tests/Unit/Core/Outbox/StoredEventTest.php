<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Outbox;

use Flex\Forms\FormsModule;
use Flex\Foundation\Messaging\StoredEvent;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\PublicationModule;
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
