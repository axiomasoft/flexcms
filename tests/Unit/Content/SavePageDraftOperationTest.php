<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\ContentModule;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Operations\SavePageDraftOperation;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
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
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidInputs(): iterable
    {
        $key = ['operationKey' => 'save-1'];
        $edits = ['operations' => [self::EDIT]];

        yield 'empty list or decoded empty object' => [$key + ['operations' => []], 'invalid_input'];
        yield 'multibyte key over byte limit' => [$edits + ['operationKey' => str_repeat('я', 65)], 'invalid_operation_key'];
        yield 'missing list' => [$key, 'invalid_input'];
        yield 'scalar instead of list' => [$key + ['operations' => 'edit'], 'invalid_input'];
        yield 'object instead of list' => [$key + ['operations' => ['a' => self::EDIT]], 'invalid_input'];
        yield 'only a scalar' => [$key + ['operations' => [0]], 'invalid_input'];
        yield 'mixed list' => [$key + ['operations' => [self::EDIT, false]], 'invalid_input'];
        yield 'null entry' => [$key + ['operations' => [null, self::EDIT]], 'invalid_input'];
        yield 'list instead of an edit' => [$key + ['operations' => [[self::EDIT]]], 'invalid_input'];
        yield 'missing operation name' => [$key + ['operations' => [['title' => 'Home']]], 'invalid_input'];
        yield 'empty operation name' => [$key + ['operations' => [['op' => '']]], 'invalid_input'];
        yield 'non-string operation name' => [$key + ['operations' => [['op' => 123]]], 'invalid_input'];
        yield 'string version' => [$key + $edits + ['expectedVersion' => '1'], 'invalid_expected_version'];
        yield 'missing key' => [$edits, 'invalid_operation_key'];
        yield 'empty key' => [$edits + ['operationKey' => ''], 'invalid_operation_key'];
        yield 'non-string key' => [$edits + ['operationKey' => 0], 'invalid_operation_key'];
        yield 'oversized key' => [$edits + ['operationKey' => str_repeat('a', 129)], 'invalid_operation_key'];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_patch_is_rejected_in_full_before_saving(array $input, string $code): void
    {
        $api = OperationBinding::read(SavePageDraftOperation::class)->declaration(ContentModule::NAME);
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        self::assertTrue($factory->make($input + self::BASE, $api->inputRules)->fails());

        try {
            $this->invoke($input);
            self::fail('Expected invalid draft input to be rejected.');
        } catch (ContentException $error) {
            self::assertSame($code, $error->errorCode);
            self::assertSame(422, $error->httpStatus);
        }
    }

    public function test_compiled_rules_preserve_nested_values_of_valid_edits(): void
    {
        $api = OperationBinding::read(SavePageDraftOperation::class)->declaration(ContentModule::NAME);
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $edits = [self::EDIT, ['op' => 'set_field', 'field' => 'flags', 'value' => [0, false, null, []]]];
        $input = self::BASE + ['operationKey' => '0', 'operations' => $edits];
        self::assertSame($input, $factory->make($input, $api->inputRules)->validated());
    }

    public function test_multibyte_key_at_the_byte_limit_reaches_the_saver(): void
    {
        $input = ['operationKey' => str_repeat('я', 64), 'operations' => [self::EDIT]];
        $api = OperationBinding::read(SavePageDraftOperation::class)->declaration(ContentModule::NAME);
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        self::assertSame(self::BASE + $input, $factory->make($input + self::BASE, $api->inputRules)->validated());
        $this->expectException(BlockReleaseUnavailableException::class);
        $this->invoke($input);
    }

    public function test_object_list_with_maximum_length_key_reaches_the_saver(): void
    {
        $this->expectException(BlockReleaseUnavailableException::class);
        $this->invoke(['operationKey' => str_repeat('a', 128), 'operations' => [self::EDIT]]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function invoke(array $input): void
    {
        $contexts = new ContextStateHolder;
        $contexts->bind(new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        ));

        // Without a block registry, SaveDraft stops at its first guard before touching storage.
        $saver = SaveDraft::forConnection(self::createStub(ConnectionInterface::class), self::createStub(AccessChecker::class));
        $operation = new SavePageDraftOperation($contexts, $saver);
        $operation->handle(self::createStub(RequestContext::class), $input + self::BASE);
    }
}
