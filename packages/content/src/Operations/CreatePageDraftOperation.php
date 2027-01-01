<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\CreatePage;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Illuminate\Support\Str;
use RuntimeException;

#[Operation(
    id: self::OPERATION_ID,
    method: 'POST',
    path: '/cms/pages',
    ability: 'cms.document.write',
    mode: 'command',
    idempotency: 'optional',
    successStatus: 201,
    inputSchema: [
        'type' => 'object',
        'required' => ['slug', 'title'],
        'properties' => [
            'slug' => ['type' => 'string'],
            'title' => ['type' => 'string'],
            'locale' => ['type' => 'string'],
            'operationKey' => ['type' => 'string'],
        ],
        'additionalProperties' => true,
    ],
    mcp: true,
    mcpCategory: 'draft',
    description: 'Creates a new page draft in the active site (never publishes directly; safe for AI agents under idempotency key).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
final readonly class CreatePageDraftOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.page.create_draft';

    public function __construct(
        private CreatePage $createPage,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{nodeId: string, locale: string, editorUrl: string}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new RuntimeException('ExecutionContext is not bound for the active site.');
        }
        $ctx = app(ExecutionContext::class);
        if (! isset($input['operationKey']) || ! is_string($input['operationKey']) || $input['operationKey'] === '') {
            $input['operationKey'] = (string) Str::uuid7();
        }

        return $this->execute($ctx, $context->principal(), $input);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{nodeId: string, locale: string, editorUrl: string}
     */
    public function execute(ExecutionContext $ctx, Principal $actor, array $input): array
    {
        $locale = is_string($input['locale'] ?? null) && $input['locale'] !== ''
            ? $input['locale']
            : $ctx->locale;

        $nodeId = $this->createPage->handle($ctx, $actor, static fn (): array => $input);

        return [
            'nodeId' => $nodeId,
            'locale' => $locale,
            'editorUrl' => '/admin/pages/'.rawurlencode($nodeId).'/edit?locale='.rawurlencode($locale),
        ];
    }
}
