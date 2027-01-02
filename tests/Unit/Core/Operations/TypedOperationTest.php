<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Contracts\OperationAcceptance;
use Flex\Operations\Invocation\Data\AcceptedOperation;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Internal\OperationInput;
use Flex\Operations\Invocation\Laravel\TypedOperationHandler;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TypedOperationTest extends TestCase
{
    public function test_the_signature_and_the_operation_are_the_only_declaration(): void
    {
        $binding = OperationBinding::read(ListNotes::class);
        $operation = OperationFactory::fromBinding(OperationBinding::fromArray($binding->toArray()), 'example/notes');

        self::assertSame([
            'type' => 'object',
            'required' => ['folder'],
            'properties' => [
                'folder' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'description' => 'Page size.', 'minimum' => 1, 'maximum' => 50],
                'state' => ['type' => ['string', 'null'], 'enum' => ['open', 'done', null]],
                'tags' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string']],
            ],
            'additionalProperties' => false,
        ], JsonDocuments::map($operation->requestSchema));
        self::assertTrue($operation->mcp);
        self::assertSame(['List notes.', true, false, true], [
            $operation->description, $operation->readOnlyHint, $operation->destructiveHint, $operation->idempotentHint,
        ]);

        $mutation = OperationFactory::fromBinding(OperationBinding::read(ArchiveNote::class), 'example/notes');
        self::assertSame([false, false, true], [$mutation->readOnlyHint, $mutation->destructiveHint, $mutation->idempotentHint]);
    }

    public function test_validated_input_the_caller_and_services_reach_the_handler(): void
    {
        $principal = self::createStub(Principal::class);
        $context = self::createStub(RequestContext::class);
        $context->method('principal')->willReturn($principal);
        $container = new Container;
        $container->instance(NoteStore::class, new NoteStore('main'));
        $handler = TypedOperationHandler::resolve($container, ListNotes::class);
        self::assertInstanceOf(OperationHandler::class, $handler);

        $input = self::normalize(['limit' => '5', 'state' => 'done']);
        self::assertSame(['main', $principal, 'inbox', 5, NoteState::Done, []], $handler->handle($context, $input, ['folder' => 'inbox']));
        self::assertSame(['main', $principal, 'inbox', 20, null, []], $handler->handle($context, self::normalize([]), ['folder' => 'inbox']));
    }

    public function test_untrusted_input_cannot_spoof_dependency_or_context_parameters(): void
    {
        $principal = self::createStub(Principal::class);
        $context = self::createStub(RequestContext::class);
        $context->method('principal')->willReturn($principal);
        $container = new Container;
        $container->instance(NoteStore::class, new NoteStore('real-store'));
        $handler = TypedOperationHandler::resolve($container, ListNotes::class);
        self::assertInstanceOf(OperationHandler::class, $handler);

        $result = $handler->handle($context, [
            'notes' => 'spoofed-store',
            'actor' => 'spoofed-actor',
            'limit' => 3,
        ], ['folder' => 'inbox']);

        self::assertSame(['real-store', $principal, 'inbox', 3, null, []], $result);
    }

    public function test_integral_float_enum_repeated_context_types_and_strict_int_rejection(): void
    {
        $principal = self::createStub(Principal::class);
        $context = self::createStub(RequestContext::class);
        $context->method('principal')->willReturn($principal);
        $handler = TypedOperationHandler::resolve(new Container, EdgeCaseTypedNote::class);
        self::assertInstanceOf(OperationHandler::class, $handler);

        $ok = $handler->handle($context, ['priority' => 2.0, 'limit' => 5.0], []);
        self::assertSame([
            'priority' => 2,
            'limit' => 5,
            'sameContext' => true,
            'samePrincipal' => true,
        ], $ok);

        foreach ([['priority' => 1, 'limit' => true], ['priority' => 1, 'limit' => '']] as $bad) {
            try {
                $handler->handle($context, $bad, []);
                self::fail('Expected 422 ApiError for '.json_encode($bad));
            } catch (ApiError $e) {
                self::assertSame(422, $e->status);
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function rejected(): iterable
    {
        yield 'below the minimum' => [['limit' => 0]];
        yield 'above the maximum' => [['limit' => 51]];
        yield 'outside the enum' => [['state' => 'deleted']];
        yield 'blank enum' => [['state' => '']];
        yield 'wrong item type' => [['tags' => [1]]];
        yield 'too many items' => [['tags' => ['a', 'b', 'c']]];
        yield 'undeclared field' => [['owner' => 'me']];
        yield 'dependency name' => [['notes' => 'spoofed']];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('rejected')]
    public function test_every_published_constraint_is_enforced(array $input): void
    {
        $this->expectException(ApiError::class);
        self::normalize($input);
    }

    public function test_two_declarations_of_the_input_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OperationBinding::read(AmbiguousNote::class);
    }

    public function test_a_path_parameter_must_be_an_input(): void
    {
        $this->expectExceptionMessage('Path parameter {note}');
        OperationBinding::read(MisspelledNote::class);
    }

    public function test_an_untyped_array_cannot_be_published(): void
    {
        $this->expectExceptionMessage('Parameter $items');
        OperationBinding::read(UntypedNote::class);
    }

    public function test_path_params_do_not_need_body_duplication_and_conflicts_fail(): void
    {
        $operation = OperationFactory::fromBinding(OperationBinding::read(ListNotes::class), 'example/notes');
        $normalizer = new OperationInput(new Factory(new Translator(new ArrayLoader, 'en')));

        // Valid: path param supplied only in parameters, not duplicated in input.
        $ok = $normalizer->normalize(new OperationInvocation(
            $operation,
            self::createStub(RequestContext::class),
            JsonDocuments::capture(['limit' => '5']),
            ['folder' => 'inbox'],
            null,
        ));
        self::assertSame(['limit' => 5], JsonDocuments::map($ok->input));

        // Conflict: path param in input disagrees with route parameter.
        $this->expectException(ApiError::class);
        $normalizer->normalize(new OperationInvocation(
            $operation,
            self::createStub(RequestContext::class),
            JsonDocuments::capture(['folder' => 'trash']),
            ['folder' => 'inbox'],
            null,
        ));
    }

    public function test_unsafe_operations_enforce_strict_json_int_and_bool(): void
    {
        $operation = OperationFactory::fromBinding(OperationBinding::read(UpdateNoteStrict::class), 'example/notes');
        $normalizer = new OperationInput(new Factory(new Translator(new ArrayLoader, 'en')));

        $ok = $normalizer->normalize(new OperationInvocation(
            $operation,
            self::createStub(RequestContext::class),
            JsonDocuments::capture(['version' => 2, 'pinned' => true, 'ratio' => 1.5]),
            ['id' => '42'],
            null,
        ));
        self::assertSame(['version' => 2, 'pinned' => true, 'ratio' => 1.5], JsonDocuments::map($ok->input));

        // Coercion on TypedOperationHandler turns string route param '42' into int 42.
        $handler = TypedOperationHandler::resolve(new Container, UpdateNoteStrict::class);
        self::assertInstanceOf(OperationHandler::class, $handler);
        self::assertSame(42, $handler->handle(self::createStub(RequestContext::class), JsonDocuments::map($ok->input), ['id' => '42'])['id']);

        foreach ([['version' => '2', 'pinned' => true, 'ratio' => 1.5], ['version' => 2, 'pinned' => 1, 'ratio' => 1.5], ['version' => 2, 'pinned' => true, 'ratio' => '1.5']] as $bad) {
            try {
                $normalizer->normalize(new OperationInvocation(
                    $operation,
                    self::createStub(RequestContext::class),
                    JsonDocuments::capture($bad),
                    ['id' => '42'],
                    null,
                ));
                self::fail('Expected strict type validation to reject '.json_encode($bad));
            } catch (ApiError $e) {
                self::assertSame(422, $e->status);
            }
        }
    }

    public function test_enum_subset_invalid_array_schema_empty_properties_and_202_acceptance(): void
    {
        // BackedEnum with #[Input(in: ...)] preserves subset.
        $subset = OperationFactory::fromBinding(OperationBinding::read(SubsetEnumNote::class), 'example/notes');
        $schema = JsonDocuments::map($subset->requestSchema);
        self::assertSame(['open', 'done'], $schema['properties']['state']['enum'] ?? null);

        // Invalid enum subset rejected.
        try {
            OperationBinding::read(BadEnumSubsetNote::class);
            self::fail('Expected invalid enum subset to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertNotSame('', $e->getMessage());
        }

        // Array parameter with non-array/object schema type rejected.
        try {
            OperationBinding::read(BadArrayTypeNote::class);
            self::fail('Expected non-array/object schema type to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertNotSame('', $e->getMessage());
        }

        // No-input operation omits empty properties array.
        $noInput = OperationFactory::fromBinding(OperationBinding::read(PingNote::class), 'example/notes');
        self::assertArrayNotHasKey('properties', JsonDocuments::map($noInput->requestSchema));

        // Typed 202 operation implementing OperationAcceptance preserves acceptance().
        $container = new Container;
        $handler = TypedOperationHandler::resolve($container, AsyncExportNote::class);
        self::assertInstanceOf(TypedOperationHandler::class, $handler);
        self::assertInstanceOf(OperationAcceptance::class, $handler->inner());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalize(array $input): array
    {
        $operation = OperationFactory::fromBinding(OperationBinding::read(ListNotes::class), 'example/notes');
        $invocation = new OperationInvocation($operation, self::createStub(RequestContext::class),
            JsonDocuments::capture($input + ['folder' => 'inbox']), ['folder' => 'inbox'], null);

        return JsonDocuments::map(new OperationInput(new Factory(new Translator(new ArrayLoader, 'en')))->normalize($invocation)->input);
    }
}

enum NoteState: string
{
    case Open = 'open';
    case Done = 'done';
}

final readonly class NoteStore
{
    public function __construct(public string $name) {}
}

#[Operation('notes.item.list', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/folders/{folder}/notes')]
#[RequiresPermission('notes.item.read')]
#[ExposeMcp('List notes.')]
final readonly class ListNotes
{
    /**
     * @param  list<string>  $tags
     * @return list<mixed>
     */
    public function handle(
        NoteStore $notes,
        Principal $actor,
        string $folder,
        #[Input('Page size.', min: 1, max: 50)] int $limit = 20,
        ?NoteState $state = null,
        #[Input(max: 2, schema: ['type' => 'array', 'items' => ['type' => 'string']])] array $tags = [],
    ): array {
        return [$notes->name, $actor, $folder, $limit, $state, $tags];
    }
}

#[Operation('notes.item.archive', true, IdempotencyPolicy::OPTIONAL, version: 'v2')]
#[ExposeRest(HttpMethod::POST, '/notes/{id}/archive')]
#[RequiresPermission('notes.item.edit')]
#[ExposeMcp('Archive a note.')]
#[OperationSchema(mcpCategory: 'draft')]
final readonly class ArchiveNote
{
    /** @return array<string, string> */
    public function handle(string $id): array
    {
        return ['id' => $id];
    }
}

#[Operation('notes.item.mixed', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/mixed')]
#[RequiresPermission('notes.item.read')]
#[OperationSchema(inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]])]
final readonly class AmbiguousNote
{
    /** @return array<string, string> */
    public function handle(string $id): array
    {
        return ['id' => $id];
    }
}

#[Operation('notes.item.untyped', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/untyped')]
#[RequiresPermission('notes.item.read')]
final readonly class UntypedNote
{
    /**
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    public function handle(array $items): array
    {
        return $items;
    }
}

#[Operation('notes.item.misspelled', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/{note}')]
#[RequiresPermission('notes.item.read')]
final readonly class MisspelledNote
{
    /** @return array<string, string> */
    public function handle(string $id): array
    {
        return ['id' => $id];
    }
}

enum TriState: string
{
    case Open = 'open';
    case Done = 'done';
    case Archived = 'archived';
}

#[Operation('notes.item.strict', true, IdempotencyPolicy::OPTIONAL, version: 'v2')]
#[ExposeRest(HttpMethod::POST, '/notes/{id}/strict')]
#[RequiresPermission('notes.item.edit')]
final readonly class UpdateNoteStrict
{
    /** @return array<string, mixed> */
    public function handle(int $id, int $version, bool $pinned, float $ratio = 1.0): array
    {
        return ['id' => $id, 'version' => $version, 'pinned' => $pinned, 'ratio' => $ratio];
    }
}

#[Operation('notes.item.subset', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/subset')]
#[RequiresPermission('notes.item.read')]
final readonly class SubsetEnumNote
{
    /** @return array<string, string> */
    public function handle(#[Input(in: ['open', 'done'])] TriState $state): array
    {
        return ['state' => $state->value];
    }
}

#[Operation('notes.item.bad_subset', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/bad-subset')]
#[RequiresPermission('notes.item.read')]
final readonly class BadEnumSubsetNote
{
    /** @return array<string, string> */
    public function handle(#[Input(in: ['nope'])] TriState $state): array
    {
        return ['state' => $state->value];
    }
}

#[Operation('notes.item.bad_array', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/bad-array')]
#[RequiresPermission('notes.item.read')]
final readonly class BadArrayTypeNote
{
    /**
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    public function handle(#[Input(schema: ['type' => 'string'])] array $items): array
    {
        return $items;
    }
}

#[Operation('notes.system.ping', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/notes/ping')]
#[RequiresPermission('notes.item.read')]
final readonly class PingNote
{
    /** @return array<string, bool> */
    public function handle(): array
    {
        return ['ok' => true];
    }
}

#[Operation('notes.item.export', true, IdempotencyPolicy::OPTIONAL, version: 'v2')]
#[ExposeRest(HttpMethod::POST, '/notes/export', successStatus: 202)]
#[RequiresPermission('notes.item.edit')]
final readonly class AsyncExportNote implements OperationAcceptance
{
    /** @return array<string, string> */
    public function handle(): array
    {
        return ['jobId' => 'job-1'];
    }

    public function acceptance(RequestContext $context, array $result): AcceptedOperation
    {
        return new AcceptedOperation(
            operationRef: 'job-1',
            statusUri: '/jobs/job-1',
        );
    }
}

enum NotePriority: int
{
    case Low = 1;
    case High = 2;
}

final readonly class EdgeCaseTypedNote
{
    /** @return array{priority: int, limit: int, sameContext: bool, samePrincipal: bool} */
    public function handle(
        RequestContext $firstContext,
        RequestContext $secondContext,
        Principal $firstPrincipal,
        Principal $secondPrincipal,
        NotePriority $priority,
        int $limit = 10,
    ): array {
        return [
            'priority' => $priority->value,
            'limit' => $limit,
            'sameContext' => $firstContext === $secondContext,
            'samePrincipal' => $firstPrincipal === $secondPrincipal,
        ];
    }
}
