<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Operations\Invocation\Data\OperationContext;
use FlexCMS\Operations\Invocation\LocalOperationExecutor;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Http\V1\PageMapper;
use FlexCMS\Publication\Http\V1\ReadPage;
use FlexCMS\Publication\Internal\ReleaseRows;
use FlexCMS\Publication\Queries\ResolvePage;

final class ChannelParityTest extends PublicationTestCase
{
    public function test_php_blade_and_http_v1_return_identical_data_and_enforce_default_deny(): void
    {
        $ctx = $this->makeContext();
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
                        'overrides' => ['heading' => 'Выдача заказов', 'text' => 'Ежедневно 09-21'],
                    ],
                ],
            ],
        ];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $doc, 'op-parity-1');
        $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'pub-parity-1');

        $principal = $this->makePrincipal();
        $opCtx = OperationContext::localFastRead($principal, $ctx->scope, 'ru', 'web');

        // Default-deny when no AccessChecker/policy grants allow
        $denyResolver = new ResolvePage(new ReleaseRows($this->conn()));
        $denyReadPage = new ReadPage($denyResolver, new PageMapper, new LocalOperationExecutor(null));

        $deniedPhp = $denyResolver->executeOperation($ctx, $opCtx, new PageRequest('/delivery', 'shop.test'));
        self::assertFalse($deniedPhp['decision']->isAllowed());
        self::assertSame(403, $deniedPhp['status']);
        self::assertNull($deniedPhp['data']);

        $deniedHttp = $denyReadPage->handle($ctx, $opCtx, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(403, $deniedHttp->getStatusCode());

        // Authorized parity across PHP, Blade-bound view projection, and HTTP v1 JSON
        $allowChecker = new class implements AccessChecker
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

        $executor = new LocalOperationExecutor($allowChecker);
        $resolver = new ResolvePage(new ReleaseRows($this->conn()), accessChecker: $allowChecker);
        $readPage = new ReadPage($resolver, new PageMapper, $executor);

        $phpResult = $resolver->executeOperation($ctx, $opCtx, new PageRequest('/delivery', 'shop.test'), $executor);
        self::assertTrue($phpResult['decision']->isAllowed());
        $phpView = $phpResult['view'];
        self::assertNotNull($phpView);
        self::assertSame(200, $phpView->status);
        self::assertSame(1, $phpView->releaseNo);

        $httpResponse = $readPage->handle($ctx, $opCtx, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(200, $httpResponse->getStatusCode());
        $json = json_decode((string) $httpResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($phpView->nodeId, $json['pageId']);
        self::assertSame($phpView->releaseNo, $json['releaseNo']);
        self::assertSame($phpView->releaseLabel, $json['releaseLabel']);
        self::assertSame($phpView->canonical, $json['canonical']);
        self::assertSame('Выдача заказов', $json['blocks'][0]['data']['heading']);
        self::assertSame('Выдача заказов', $phpView->blocks[0]['data']['heading']);
    }
}
