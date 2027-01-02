<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\ContentModule;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Editing\PageDraftMapper;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Operations\SavePageDraftOperation;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Internal\OperationInput;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class SavePageDraftOperationTest extends TestCase
{
    private const array EDIT = ['op' => 'set_page_metadata', 'title' => 'Home'];

    private const array BASE = ['nodeId' => 'home', 'expectedVersion' => 1, 'schemaRef' => 'page'];

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidInputs(): iterable
    {
        $key = ['operationKey' => 'save-1'];
        $edits = ['operations' => [self::EDIT]];

        yield 'empty list or decoded empty object' => [$key + ['operations' => []]];
        yield 'missing list' => [$key];
        yield 'scalar instead of list' => [$key + ['operations' => 'edit']];
        yield 'object instead of list' => [$key + ['operations' => ['a' => self::EDIT]]];
        yield 'only a scalar' => [$key + ['operations' => [0]]];
        yield 'mixed list' => [$key + ['operations' => [self::EDIT, false]]];
        yield 'null entry' => [$key + ['operations' => [null, self::EDIT]]];
        yield 'list instead of an edit' => [$key + ['operations' => [[self::EDIT]]]];
        yield 'missing operation name' => [$key + ['operations' => [['title' => 'Home']]]];
        yield 'empty operation name' => [$key + ['operations' => [['op' => '']]]];
        yield 'non-string operation name' => [$key + ['operations' => [['op' => 123]]]];
        yield 'negative version' => [$key + $edits + ['expectedVersion' => -1]];
        yield 'unknown field' => [$key + $edits + ['force' => true]];
        yield 'missing key' => [$edits];
        yield 'empty key' => [$edits + ['operationKey' => '']];
        yield 'non-string key' => [$edits + ['operationKey' => 0]];
        yield 'oversized key' => [$edits + ['operationKey' => str_repeat('a', 129)]];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('invalidInputs')]
    public function test_the_signature_rejects_an_invalid_patch_before_the_handler(array $input): void
    {
        $this->expectException(ApiError::class);
        $this->normalize($input);
    }

    public function test_the_signature_preserves_nested_values_of_valid_edits(): void
    {
        $edits = [self::EDIT, ['op' => 'set_field', 'field' => 'flags', 'value' => [0, false, null, []]]];
        $input = ['operationKey' => '0', 'operations' => $edits];
        self::assertSame($input + self::BASE, $this->normalize($input));
    }

    public function test_multibyte_key_over_the_byte_limit_is_rejected_by_the_patch(): void
    {
        $input = ['operationKey' => str_repeat('я', 65), 'operations' => [self::EDIT]];
        self::assertSame($input + self::BASE, $this->normalize($input));
        try {
            $this->invoke($input);
            self::fail('Expected an oversized key to be rejected.');
        } catch (ContentException $error) {
            self::assertSame('invalid_operation_key', $error->errorCode);
            self::assertSame(422, $error->httpStatus);
        }
    }

    public function test_multibyte_key_at_the_byte_limit_reaches_the_saver(): void
    {
        $input = ['operationKey' => str_repeat('я', 64), 'operations' => [self::EDIT]];
        self::assertSame($input + self::BASE, $this->normalize($input));
        $this->expectExceptionObject(new ContentException('forbidden', 403, "Action 'write' on 'home' is denied for principal."));
        $this->invoke($input);
    }

    public function test_object_list_with_maximum_length_key_reaches_the_saver(): void
    {
        $this->expectExceptionObject(new ContentException('forbidden', 403, "Action 'write' on 'home' is denied for principal."));
        $this->invoke(['operationKey' => str_repeat('a', 128), 'operations' => [self::EDIT]]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function invoke(array $input): void
    {
        // The stub denies every action, so SaveDraft stops before touching storage.
        $blocks = new BlockRegistry(
            releaseId: 'b1', baseRelease: 'b1', profile: 'cms', blocks: [], themes: [], projects: [],
            assets: new ReleaseAssets('b1', 'b1', 'cms', [], [], [], 'manifest.json', '/tmp', []),
            compiledViews: [], compatibility: [], rootMap: [], bladeCacheDir: '/tmp', checksum: str_repeat('a', 64),
        );
        $saver = new SaveDraft(
            new DocumentRows(self::createStub(ConnectionInterface::class)),
            new ContentAuthorizer(self::createStub(AccessChecker::class)),
            new ValidateDocument($blocks),
            new PageDraftMapper($blocks, new PageMetadataInput),
            $blocks,
        );
        $operation = new SavePageDraftOperation($saver);
        /** @var array{operationKey: string, operations: list<array<string, mixed>>} $input */
        $operation->handle(new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        ), self::createStub(Principal::class), ...$input + self::BASE);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        $operation = OperationFactory::fromBinding(OperationBinding::read(SavePageDraftOperation::class), ContentModule::NAME);
        $input += self::BASE;
        $invocation = new OperationInvocation($operation, self::createStub(RequestContext::class), JsonDocuments::capture($input),
            ['nodeId' => 'home'], null);

        return JsonDocuments::map(new OperationInput(new Factory(new Translator(new ArrayLoader, 'en')))->normalize($invocation)->input);
    }
}
