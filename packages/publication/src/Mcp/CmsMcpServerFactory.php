<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Mcp;

use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Access\Principal as AccessPrincipal;
use FlexCMS\Content\Operations\CreatePageDraftOperation;
use FlexCMS\Content\Operations\GetPageOperation;
use FlexCMS\Content\Operations\InspectBlueprintsOperation;
use FlexCMS\Content\Operations\ListPagesOperation;
use FlexCMS\Content\Operations\SavePageDraftOperation;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Operations\AuditSeoOperation;
use FlexCMS\Publication\Operations\InspectBlockCatalogOperation;
use FlexCMS\Publication\Operations\InspectReleaseImpactOperation;
use FlexCMS\Publication\Operations\InspectSiteOperation;
use FlexCMS\Publication\Operations\PublishReleaseToolOperation;
use FlexCMS\Publication\Operations\RequestReleaseApprovalOperation;
use FlexCMS\Publication\Operations\UpsertRedirectOperation;
use FlexCMS\Tools\Mcp\McpServer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the canonical FlexCMS {@see McpServer} wired to opt-in `#[McpExposure]` CMS Operations,
 * MCP Resources (`flexcms://schema/*`, `flexcms://site/routes`), and MCP Prompts.
 */
final readonly class CmsMcpServerFactory
{
    public function __construct(
        private Application $app,
    ) {}

    public function build(?Connection $auditConnection = null): McpServer
    {
        $server = new McpServer(
            serverName: 'FlexCMS MCP',
            serverVersion: '2.0.0',
            auditConnection: $auditConnection,
        );

        $resolveCtx = function (): ExecutionContext {
            if (! $this->app->bound(ExecutionContext::class)) {
                throw new RuntimeException('ExecutionContext is not bound for the active site.');
            }

            return $this->app->make(ExecutionContext::class);
        };

        $server->registerHandler(
            InspectBlueprintsOperation::class,
            [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'description' => 'Filter by ContentKind (single|collection|structure|taxonomy|global)'],
                    'includeJsonSchema' => ['type' => 'boolean', 'default' => false],
                ],
                'additionalProperties' => false,
            ],
            fn (array $args): array => $this->app->make(InspectBlueprintsOperation::class)->handle(
                kind: is_string($args['kind'] ?? null) ? $args['kind'] : null,
                includeJsonSchema: (bool) ($args['includeJsonSchema'] ?? false),
            ),
        );

        $server->registerHandler(
            InspectBlockCatalogOperation::class,
            [
                'type' => 'object',
                'properties' => [
                    'slot' => ['type' => 'string', 'description' => 'Optional slot filter (e.g. main)'],
                ],
                'additionalProperties' => false,
            ],
            fn (array $args): array => $this->app->make(InspectBlockCatalogOperation::class)->handle(
                slot: is_string($args['slot'] ?? null) ? $args['slot'] : null,
            ),
        );

        $server->registerHandler(
            InspectSiteOperation::class,
            ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
            fn (): array => $this->app->make(InspectSiteOperation::class)->handle($resolveCtx()),
        );

        $server->registerHandler(
            ListPagesOperation::class,
            [
                'type' => 'object',
                'properties' => [
                    'locale' => ['type' => 'string'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                ],
                'additionalProperties' => false,
            ],
            fn (array $args): array => $this->app->make(ListPagesOperation::class)->handle(
                ctx: $resolveCtx(),
                locale: is_string($args['locale'] ?? null) ? $args['locale'] : null,
                limit: is_int($args['limit'] ?? null) ? $args['limit'] : 100,
            ),
        );

        $server->registerHandler(
            GetPageOperation::class,
            [
                'type' => 'object',
                'required' => ['nodeId'],
                'properties' => [
                    'nodeId' => ['type' => 'string'],
                    'locale' => ['type' => 'string'],
                    'revision' => ['type' => 'integer', 'minimum' => 1],
                ],
                'additionalProperties' => false,
            ],
            fn (array $args): array => $this->app->make(GetPageOperation::class)->handle(
                ctx: $resolveCtx(),
                nodeId: is_string($args['nodeId'] ?? null) ? $args['nodeId'] : '',
                locale: is_string($args['locale'] ?? null) ? $args['locale'] : null,
                revision: is_int($args['revision'] ?? null) ? $args['revision'] : null,
            ),
        );

        $server->registerHandler(
            CreatePageDraftOperation::class,
            [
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
            function (array $args, PrincipalKind $kind, string $principalId) use ($resolveCtx): array {
                $ctx = $resolveCtx();
                if (! isset($args['operationKey']) || ! is_string($args['operationKey']) || $args['operationKey'] === '') {
                    $args['operationKey'] = (string) Str::uuid7();
                }
                $actor = AccessPrincipal::staff($principalId, $ctx->tenantId);

                return $this->app->make(CreatePageDraftOperation::class)->handle($ctx, $actor, $args);
            },
        );

        $server->registerHandler(
            SavePageDraftOperation::class,
            [
                'type' => 'object',
                'required' => ['nodeId', 'expectedVersion', 'schemaRef', 'operationKey', 'operations'],
                'properties' => [
                    'nodeId' => ['type' => 'string'],
                    'locale' => ['type' => 'string'],
                    'expectedVersion' => ['type' => 'integer', 'minimum' => 0],
                    'schemaRef' => ['type' => 'string'],
                    'operationKey' => ['type' => 'string'],
                    'operations' => ['type' => 'array'],
                ],
                'additionalProperties' => false,
            ],
            function (array $args, PrincipalKind $kind, string $principalId) use ($resolveCtx): array {
                $ctx = $resolveCtx();
                $actor = AccessPrincipal::staff($principalId, $ctx->tenantId);
                $rawOps = is_array($args['operations'] ?? null) ? $args['operations'] : [];
                /** @var list<array<string, mixed>> $ops */
                $ops = [];
                foreach ($rawOps as $op) {
                    if (is_array($op)) {
                        /** @var array<string, mixed> $op */
                        $ops[] = $op;
                    }
                }

                return $this->app->make(SavePageDraftOperation::class)->handle(
                    ctx: $ctx,
                    actor: $actor,
                    nodeId: is_string($args['nodeId'] ?? null) ? $args['nodeId'] : '',
                    locale: is_string($args['locale'] ?? null) ? $args['locale'] : $ctx->locale,
                    expectedVersion: is_int($args['expectedVersion'] ?? null) ? $args['expectedVersion'] : 0,
                    schemaRef: is_string($args['schemaRef'] ?? null) ? $args['schemaRef'] : '',
                    operationKey: is_string($args['operationKey'] ?? null) ? $args['operationKey'] : (string) Str::uuid7(),
                    operations: $ops,
                );
            },
        );

        $server->registerHandler(
            InspectReleaseImpactOperation::class,
            ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
            fn (): array => $this->app->make(InspectReleaseImpactOperation::class)->handle($resolveCtx()),
        );

        $server->registerHandler(
            AuditSeoOperation::class,
            ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
            fn (): array => $this->app->make(AuditSeoOperation::class)->handle($resolveCtx()),
        );

        $server->registerHandler(
            UpsertRedirectOperation::class,
            [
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
            fn (array $args): array => $this->app->make(UpsertRedirectOperation::class)->handle(
                ctx: $resolveCtx(),
                sourcePath: is_string($args['sourcePath'] ?? null) ? $args['sourcePath'] : '',
                targetPath: is_string($args['targetPath'] ?? null) ? $args['targetPath'] : null,
                statusCode: is_int($args['statusCode'] ?? null) ? $args['statusCode'] : 301,
                active: array_key_exists('active', $args) ? (bool) $args['active'] : true,
                locale: is_string($args['locale'] ?? null) ? $args['locale'] : null,
            ),
        );

        $server->registerHandler(
            RequestReleaseApprovalOperation::class,
            [
                'type' => 'object',
                'properties' => [
                    'summaryNote' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            fn (array $args, PrincipalKind $kind, string $principalId, ?string $agentClientId): array => $this->app->make(RequestReleaseApprovalOperation::class)->handle(
                ctx: $resolveCtx(),
                requestedBy: $principalId,
                agentClientId: $agentClientId,
                summaryNote: is_string($args['summaryNote'] ?? null) ? $args['summaryNote'] : '',
            ),
        );

        $server->registerHandler(
            PublishReleaseToolOperation::class,
            [
                'type' => 'object',
                'properties' => [
                    'theme' => ['type' => 'string'],
                    'releaseId' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            function (array $args, PrincipalKind $kind, string $principalId) use ($resolveCtx): array {
                $ctx = $resolveCtx();
                $actor = AccessPrincipal::staff($principalId, $ctx->tenantId);

                return $this->app->make(PublishReleaseToolOperation::class)->handle(
                    ctx: $ctx,
                    actor: $actor,
                    theme: is_string($args['theme'] ?? null) && $args['theme'] !== '' ? $args['theme'] : 'agency',
                    releaseId: is_string($args['releaseId'] ?? null) && $args['releaseId'] !== '' ? $args['releaseId'] : 'b1',
                );
            },
        );

        $server->addResourceProvider($this->app->make(CmsMcpResourceProvider::class));
        $server->addPromptProvider($this->app->make(CmsMcpPromptProvider::class));

        return $server;
    }
}
