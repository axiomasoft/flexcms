<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Content\Data\PageCreation;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Routes\RouteNormalizer;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class PageCreationTest extends TestCase
{
    public function test_retry_identity_and_public_route_share_unicode_normalization(): void
    {
        $scope = new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $validator = new PageMetadataInput;
        $input = ['title' => 'Cafe', 'operationKey' => 'first'];
        $original = PageCreation::fromArray($scope, $input + ['slug' => "cafe\u{0301}"], $validator);
        $retry = PageCreation::fromArray($scope, $input + ['slug' => 'café'], $validator);

        self::assertSame($original->inputHash, $retry->inputHash);
        self::assertSame($original->key->nodeId, $retry->key->nodeId);
        self::assertSame('ru', $original->key->locale);
        self::assertSame(RouteNormalizer::normalizeCmsSegment('café'), $original->body->slug);

        $this->expectException(ContentException::class);
        PageCreation::fromArray($scope, $input + ['slug' => 'path/to/page'], $validator);
    }
}
