<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Contracts\SchemaContributor;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationAudience;
use Flex\Operations\OpenApi\Internal\OpenApiDocumentGenerator;
use PHPUnit\Framework\TestCase;

final class OpenApiSplitAndParityTest extends TestCase
{
    public function test_openapi_splits_public_and_admin_with_zero_admin_leakage(): void
    {
        $handler = new class implements OperationHandler
        {
            public function handle(RequestContext $context, array $input, array $parameters): array
            {
                return [];
            }
        };

        $publicOp = new Operation(
            module: 'cms',
            id: 'pages.public.show',
            version: 'v1',
            method: 'GET',
            path: '/pages/{slug}',
            ability: 'pages.read_public',
            handler: $handler::class,
            requestSchema: new JsonDocument('{"type":"object","properties":{},"required":[]}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 200,
            audience: OperationAudience::Public,
        );

        $adminOp = new Operation(
            module: 'cms',
            id: 'roles.admin.manage',
            version: 'v1',
            method: 'POST',
            path: '/roles',
            ability: 'roles.manage',
            handler: $handler::class,
            requestSchema: new JsonDocument('{"type":"object","properties":{},"required":[]}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 201,
            // Default audience is fail-closed Admin.
        );

        $registry = new class([$publicOp, $adminOp]) implements OperationRegistry
        {
            /** @param list<Operation> $ops */
            public function __construct(private array $ops) {}

            public function fingerprint(): string
            {
                return hash('sha256', 'openapi-audience-test');
            }

            public function all(?string $version = null): array
            {
                return $this->ops;
            }

            public function match(string $version, string $method, string $path): array
            {
                return [$this->ops[0], []];
            }

            public function find(string $version, string $operationId): ?Operation
            {
                foreach ($this->ops as $op) {
                    if ($op->id === $operationId) {
                        return $op;
                    }
                }

                return null;
            }
        };

        $schemas = new class implements SchemaContributor
        {
            /** @return array<string, mixed> */
            public function request(Operation $operation): array
            {
                return ['type' => 'object'];
            }

            /** @return array<string, mixed> */
            public function response(Operation $operation): array
            {
                return ['type' => 'object'];
            }
        };

        $generator = new OpenApiDocumentGenerator($registry, $schemas);
        $publicDoc = $generator->publicDocument('v1', '/api/v1');
        $adminDoc = $generator->adminDocument('v1', '/api/admin/v1');

        $publicPaths = array_keys((array) $publicDoc['paths']);
        $adminPaths = array_keys((array) $adminDoc['paths']);

        self::assertSame(['/pages/{slug}'], $publicPaths);
        self::assertSame(['/roles'], $adminPaths);
        self::assertSame([], array_intersect($publicPaths, $adminPaths));
        self::assertSame([['url' => '/api/v1']], $publicDoc['servers']);
        self::assertSame([['url' => '/api/admin/v1']], $adminDoc['servers']);
    }
}
