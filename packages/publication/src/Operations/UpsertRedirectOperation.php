<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Publication\Redirects\RedirectManager;
use RuntimeException;

#[Operation(
    id: self::OPERATION_ID,
    method: 'POST',
    path: '/cms/redirects',
    ability: 'cms.document.write',
    mode: 'command',
    idempotency: 'optional',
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
    mcp: true,
    mcpCategory: 'draft',
    description: 'Creates or updates a site-scoped HTTP redirect (301/302/307/308/410), rejecting self-loops and multi-hop chains.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
final readonly class UpsertRedirectOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.redirect.upsert';

    public function __construct(
        private RedirectManager $redirects,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{ok: true, sourcePath: string, targetPath: ?string, statusCode: int, locale: string}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new RuntimeException('ExecutionContext is not bound for the active site.');
        }

        return $this->execute(
            ctx: app(ExecutionContext::class),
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
