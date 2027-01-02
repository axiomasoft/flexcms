<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Flex\Bundle\Exceptions\BundleException;
use Flex\Content\Documents\StrictJsonDecoder;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Support\Str;

/** A deliberately narrow input grammar. No raw draft envelope is ever applied at the destination. */
final readonly class PortablePage
{
    public const string FORMAT = 'flexcms.page-text.v1';

    /**
     * @param  array{slug:string,title:string,description:string,index:false}  $metadata
     * @param  list<array<string, mixed>>  $operations
     */
    private function __construct(public array $metadata, public array $operations) {}

    public static function decode(ExecutionContext $ctx, string $json): self
    {
        try {
            return self::validate($ctx, (new StrictJsonDecoder)->decodeObject($json));
        } catch (ContentException|\InvalidArgumentException|\ValueError $error) {
            throw new BundleException('invalid_page_transfer', previous: $error);
        }
    }

    /** @param array<string, mixed> $data */
    private static function validate(ExecutionContext $ctx, array $data): self
    {
        $fields = ['format', 'source', 'manifest', 'release', 'document', 'node', 'revision', 'slug', 'title', 'description', 'blocks'];
        if (array_diff(array_keys($data), $fields) !== [] || ($data['format'] ?? null) !== self::FORMAT
            || ! is_array($data['source'] ?? null) || ($data['source']['locale'] ?? null) !== $ctx->locale
            || ! is_string($data['manifest'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $data['manifest']) !== 1
            || ! is_int($data['release'] ?? null) || $data['release'] < 1
            || ! is_string($data['document'] ?? null) || ! Str::isUuid($data['document'])
            || ! is_string($data['node'] ?? null) || $data['node'] === ''
            || ! is_int($data['revision'] ?? null) || $data['revision'] < 1
            || ! is_string($data['slug'] ?? null) || ! is_string($data['title'] ?? null) || ! is_string($data['description'] ?? null)
            || ! is_array($data['blocks'] ?? null) || ! array_is_list($data['blocks'])) {
            throw new BundleException('invalid_page_transfer');
        }

        $source = StrictJsonDecoder::normalizeMap($data['source'], 'invalid_page_transfer', 'Invalid source.');
        $sourceContext = ExecutionContext::fromScalarProjection($source);
        if ($sourceContext->scope->scopeType !== 'site'
            || BundleManifestV2::canonicalJson($sourceContext->toScalarProjection()) !== BundleManifestV2::canonicalJson($source)) {
            throw new BundleException('invalid_page_transfer');
        }

        $operations = [];
        foreach ($data['blocks'] as $block) {
            if (! is_array($block) || count($block) !== 3 || ! is_string($block['instance'] ?? null)
                || ! is_string($block['heading'] ?? null) || ! is_string($block['text'] ?? null)) {
                throw new BundleException('invalid_page_block');
            }
            $operations[] = [
                'op' => 'add', 'slot' => 'main', 'type' => 'core.text-media', 'variant' => 'default',
                'instance' => $block['instance'], 'overrides' => ['heading' => $block['heading'], 'text' => $block['text']],
            ];
        }

        return new self([
            'slug' => $data['slug'], 'title' => $data['title'], 'description' => $data['description'], 'index' => false,
        ], $operations);
    }
}
