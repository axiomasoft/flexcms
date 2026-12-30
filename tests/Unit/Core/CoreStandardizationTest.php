<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use FlexCMS\CustomFields\Enums\FieldVisibility;
use FlexCMS\CustomFields\Schemas\JsonSchemaExporter;
use FlexCMS\ImportExport\Data\FieldVisibilityProfile;
use FlexCMS\Intl\IntlDeferredServiceProvider;
use FlexCMS\Intl\Locale\LocaleContext;
use FlexCMS\Search\Data\ScopedSearchDocument;
use FlexCMS\SearchMeilisearch\Security\TenantTokenSigner;
use FlexCMS\Webhooks\Internal\StandardWebhookVerifier;
use Illuminate\Contracts\Support\DeferrableProvider;
use PHPUnit\Framework\TestCase;

final class CoreStandardizationTest extends TestCase
{
    public function test_custom_fields_json_schema_exporter_filters_visibility(): void
    {
        $exporter = new JsonSchemaExporter;
        $fields = [
            ['key' => 'title', 'type' => 'string', 'required' => true, 'visibility' => FieldVisibility::Public],
            ['key' => 'notes', 'type' => 'string', 'visibility' => FieldVisibility::Internal],
            ['key' => 'token', 'type' => 'string', 'visibility' => FieldVisibility::Secret],
        ];

        $publicSchema = $exporter->export('page', $fields, publicOnly: true);
        self::assertSame(['title'], array_keys((array) $publicSchema['properties']));
        self::assertSame(['title'], $publicSchema['required']);

        $adminSchema = $exporter->export('page', $fields, publicOnly: false);
        self::assertSame(['title', 'notes'], array_keys((array) $adminSchema['properties']));
    }

    public function test_intl_splits_eager_locale_context_and_deferred_provider(): void
    {
        $locale = new LocaleContext('ru-RU', ['ru', 'en', 'ru']);
        self::assertSame(['ru-RU', 'ru', 'en'], $locale->chain());

        $ref = new \ReflectionClass(IntlDeferredServiceProvider::class);
        self::assertTrue($ref->implementsInterface(DeferrableProvider::class));
    }

    public function test_search_document_and_meilisearch_tenant_token_signer(): void
    {
        $doc = new ScopedSearchDocument('doc-1', '01950000-0000-7000-8000-000000000100', 'ru', 'public', ['title' => 'Hello']);
        self::assertSame('ru', $doc->toArray()['locale']);
        self::assertSame('public', $doc->toArray()['visibility']);

        $signer = new TenantTokenSigner;
        $now = 1700000000;
        $token = $signer->sign('key-uid', 'secret-123', 'pages_*', '01950000-0000-7000-8000-000000000100', 'ru', ['public'], 300, $now);
        $claims = $signer->verify($token, 'secret-123', $now + 10);
        self::assertSame('key-uid', $claims['apiKeyUid']);
        self::assertArrayHasKey('searchRules', $claims);
    }

    public function test_standard_webhook_verifier_and_import_export_visibility_profile(): void
    {
        $rawSecret = random_bytes(32);
        $secret = 'whsec_'.base64_encode($rawSecret);
        $deliveryId = 'msg_123';
        $timestamp = 1700000000;
        $body = '{"event":"page.published"}';
        $sig = 'v1,'.base64_encode(hash_hmac('sha256', "{$deliveryId}.{$timestamp}.{$body}", $rawSecret, binary: true));

        $verifier = new StandardWebhookVerifier(toleranceSeconds: 300);
        self::assertTrue($verifier->verify($deliveryId, $timestamp, $body, $sig, $secret, $timestamp + 10));
        self::assertFalse($verifier->verify($deliveryId, $timestamp, $body, $sig, $secret, $timestamp + 600));

        $profile = FieldVisibilityProfile::public();
        $row = ['title' => 'Hi', 'cost' => 99, 'api_key' => 'xyz'];
        $map = ['title' => 'public', 'cost' => 'admin_only', 'api_key' => 'secret'];
        self::assertSame(['title' => 'Hi'], $profile->filterRow($row, $map));
    }
}
