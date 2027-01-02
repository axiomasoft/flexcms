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
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Internal\OperationInput;
use Flex\Operations\Invocation\Internal\TypedOperationHandler;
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
