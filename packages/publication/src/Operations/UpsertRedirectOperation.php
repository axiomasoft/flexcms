<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/redirects', version: 'v2')]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Creates or updates a site-scoped HTTP redirect (301/302/307/308/410), rejecting self-loops and multi-hop chains.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    useOperationId: true,
)]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'required' => ['sourcePath'],
        'properties' => [
            'sourcePath' => ['type' => 'string'],
            'targetPath' => ['type' => ['string', 'null']],
            'statusCode' => ['type' => 'integer', 'enum' => [301, 302, 307, 308, 410]],
            'active' => ['type' => 'boolean'],
            'locale' => ['type' => 'string'],
        ],
        'additionalProperties' => false,
    ],
    mcpCategory: 'draft',
)]
final readonly class UpsertRedirectOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.redirect.upsert';

    public function __construct(
        private ContextStateHolder $contexts,
        private RedirectManager $redirects,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{ok: true, sourcePath: string, targetPath: ?string, statusCode: int, locale: string}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {

        return $this->execute(
            ctx: $this->contexts->require(),
            sourcePath: is_string($input['sourcePath'] ?? null) ? $input['sourcePath'] : '',
            targetPath: is_string($input['targetPath'] ?? null) ? $input['targetPath'] : null,
            statusCode: is_int($input['statusCode'] ?? null) ? $input['statusCode'] : 301,
            active: array_key_exists('active', $input) ? (bool) $input['active'] : true,
            locale: is_string($input['locale'] ?? null) ? $input['locale'] : null,
        );
    }

    /**
     * @return array{ok: true, sourcePath: string, targetPath: ?string, statusCode: int, locale: string}
     */
    public function execute(
        ExecutionContext $ctx,
        string $sourcePath,
        ?string $targetPath,
        int $statusCode = 301,
        bool $active = true,
        ?string $locale = null,
    ): array {
        $targetLocale = $locale !== null && $locale !== '' ? $locale : $ctx->locale;
        $this->redirects->save($ctx, $sourcePath, $targetPath, $statusCode, $active, $targetLocale);

        return [
            'ok' => true,
            'sourcePath' => $sourcePath,
            'targetPath' => $targetPath,
            'statusCode' => $statusCode,
            'locale' => $targetLocale,
        ];
    }
}
