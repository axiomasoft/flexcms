<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\NodeKind;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\Enums\ExecutionMode;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Http\V1\PageMapper;
use Flex\Publication\Http\V1\ReadPage;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Queries\ResolvePage;
use Tests\Feature\Publication\PublicationTestCase;

final class OperationParityTest extends PublicationTestCase
{
    public function test_local_fast_read_and_http_v1_share_projection_and_default_deny(): void
    {
        $ctx = $this->makeContext();
        $principal = $this->makePrincipal();

        $doc = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'seo' => ['title' => 'Как получить заказ', 'index' => true],
            'slots' => [
                'main' => [
                    [
                        'instance' => 'intro-1',
                        'type' => 'core.text-media',
                        'schemaVersion' => 1,
                        'variant' => 'default',
                        'overrides' => ['heading' => 'Выдача заказов', 'text' => 'Пункты выдачи'],
                    ],
                ],
            ],
        ];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $doc, 'op-parity-doc');
        $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'op-parity-rel-1');

        $fastCtx = OperationContext::localFastRead($principal, $ctx->scope, 'ru', 'web');
        self::assertSame(ExecutionMode::LocalFastRead, $fastCtx->executionMode);

        $fullCtx = OperationContext::full($principal, $ctx->scope, 'ru', 'web');
        self::assertSame(ExecutionMode::Full, $fullCtx->executionMode);

        // Mutations forbidden under LocalFastRead
        $denyAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $noAuthExec = new LocalOperationExecutor($denyAll);
        $this->expectException(\InvalidArgumentException::class);
        $noAuthExec->assertMutationAllowed($fastCtx);
    }

    public function test_parity_between_local_fast_read_full_mode_and_http_v1_json(): void
    {
        $ctx = $this->makeContext();
        $principal = $this->makePrincipal();

        $doc = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'seo' => ['title' => 'Доставка', 'index' => true],
            'slots' => [
                'main' => [
                    [
                        'instance' => 'intro-1',
                        'type' => 'core.text-media',
                        'schemaVersion' => 1,
                        'variant' => 'default',
                        'overrides' => ['heading' => 'Выдача', 'text' => 'Ежедневно'],
                    ],
                ],
            ],
        ];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $doc, 'op-parity-2');
        $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'op-parity-rel-2');

        $checker = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return $entityKey === 'pub.page' && $action === 'read';
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };

        $executor = new LocalOperationExecutor($checker);
        $resolver = new ResolvePage(new ReleaseRows($this->conn()), authorizer: new PublicationAuthorizer($checker));
        $readPage = new ReadPage($resolver, new PageMapper, $executor);

        $fast = $resolver->executeOperation($ctx, OperationContext::localFastRead($principal, $ctx->scope, 'ru', 'web'), new PageRequest('/delivery', 'shop.test'), $executor);
        $full = $resolver->executeOperation($ctx, OperationContext::full($principal, $ctx->scope, 'ru', 'web'), new PageRequest('/delivery', 'shop.test'), $executor);
        $http = $readPage->handle($ctx, OperationContext::full($principal, $ctx->scope, 'ru', 'web'), new PageRequest('/delivery', 'shop.test'));

        self::assertSame(200, $fast->status());
        self::assertSame(200, $full->status());
        self::assertSame(200, $http->getStatusCode());
        self::assertSame($fast->read->data, $full->read->data);

        self::assertIsArray($fast->read->data);
        $json = json_decode((string) $http->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($fast->read->data['documentId'], $json['pageId']);
        self::assertSame($fast->read->data['releaseNo'], $json['releaseNo']);
        self::assertSame($fast->read->data['canonical'], $json['canonical']);
    }
}
