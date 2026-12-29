<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\DocumentTesting;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Testkit\Internal\Support\StoredValue;
use Chatom\Testkit\PackageTestCase;
use Generator;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class NodeContractTestCase extends PackageTestCase
{
    abstract protected function definition(): NodeDefinition;

    /** @return iterable<string, array{array<string, mixed>}> */
    abstract public static function validPayloads(): iterable;

    /** @return iterable<string, array{array<string, mixed>, string}> */
    abstract public static function invalidPayloads(): iterable;

    /** @return iterable<string, array{int, array<string, mixed>, array<string, mixed>}> */
    public static function upgradeCases(): iterable
    {
        return [];
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    public function test_round_trip(): void
    {
        $definition = $this->definition();
        self::assertNotNull($definition->codec);
        $codec = new $definition->codec;
        $cases = iterator_to_array((static function (): Generator {
            yield from static::validPayloads();
        })());
        self::assertNotEmpty($cases, 'Supply at least one valid payload.');

        foreach ($cases as [$data]) {
            // Codecs run with new, without Laravel resolution. Compare the full wire data.
            self::assertEquals($data, $codec->encode($codec->decode($data)));
        }
    }

    public function test_invalid_rejected(): void
    {
        $cases = iterator_to_array((static function (): Generator {
            yield from static::invalidPayloads();
        })());
        self::assertNotEmpty($cases, 'Supply at least one invalid payload.');
        $definitions = [$this->definition()->slug => $this->definition()];

        foreach ($cases as [$data, $reason]) {
            try {
                DocumentTesting::validate($this->document($data), $definitions);
                self::fail('Invalid payload was accepted.');
            } catch (MessageRejectedException $exception) {
                self::assertSame($reason, $exception->reason()->code());
            }
        }
    }

    public function test_upgrade_chain(): void
    {
        $definition = $this->definition();
        self::assertCount($definition->version - 1, $definition->upgraders);
        $covered = [];

        foreach (static::upgradeCases() as [$from, $data, $expected]) {
            self::assertGreaterThanOrEqual(1, $from);
            self::assertLessThan($definition->version, $from);
            self::assertEquals($expected, DocumentTesting::upgrade($definition, $from, $data));
            $covered[] = $from;
        }
        $required = $definition->version > 1 ? range(1, $definition->version - 1) : [];
        self::assertEquals($required, array_values(array_unique($covered)), 'Cover every past version.');
    }

    public function test_unknown_safe(): void
    {
        $data = null;
        foreach (static::validPayloads() as [$payload]) {
            $data = $payload;

            break;
        }
        self::assertNotNull($data);
        $document = $this->document($data);
        // A non-empty registry models an installed core with this plugin disabled.
        $definitions = ['test.other' => NodeDefinition::make('test.other')];
        self::assertEquals($document->toArray(), MessageDocument::fromArray($document->toArray())->toArray());
        $standing = DocumentTesting::standing(StoredValue::map($document->content[0]['attrs']), $definitions);
        self::assertSame('unknown', $standing['status']);
        self::assertEquals($data, $standing['data']);
        self::assertSame($document, DocumentTesting::validateEdit($document, $document, $definitions));
        $changed = $document->toArray();
        self::assertIsArray($changed['content']);
        self::assertIsArray($changed['content'][0]);
        self::assertIsArray($changed['content'][0]['attrs']);
        $changed['content'][0]['attrs']['fallbackText'] = 'modified';
        $this->expectException(MessageRejectedException::class);
        DocumentTesting::validateEdit(MessageDocument::fromArray($changed), $document, $definitions);
    }

    /** @param array<string, mixed> $data */
    protected function document(array $data): MessageDocument
    {
        $definition = $this->definition();

        return MessageDocument::fromArray(['type' => 'doc', 'content' => [[
            'type' => 'extension', 'attrs' => ['ext' => $definition->slug, 'instanceId' => 'contract-node', 'version' => $definition->version, 'data' => $data, 'fallbackText' => '[contract node]'],
        ]]]);
    }
}
