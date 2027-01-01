<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Publication\Enums\CacheEnvelope;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strongly typed response DTO produced by ReadPublishedPage and PublicationManager.
 * Converts losslessly to both legacy array payloads and Symfony HTTP Responses.
 */
final readonly class RenderedPageResponse
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $seo
     * @param  list<array<string, mixed>>  $menu
     * @param  array<string, array<string, mixed>>  $globals
     * @param  array{styles: list<array<string, mixed>|string>, scripts: list<array<string, mixed>|string>}  $assets
     * @param  array<string, mixed>  $pinnedManifestAssets
     * @param  list<array<string, mixed>>  $blocks
     */
    public function __construct(
        public int $status,
        public string $code,
        public array $headers,
        public string $html,
        public string $fragmentsHtml = '',
        public ?string $etag = null,
        public bool $cacheable = false,
        public ?CacheEnvelope $cacheEnvelope = null,
        public ?int $releaseNo = null,
        public ?string $releaseLabel = null,
        public ?int $generation = null,
        public ?string $generationLabel = null,
        public ?string $location = null,
        public ?string $owner = null,
        public ?string $target = null,
        public ?string $canonical = null,
        public ?string $manifestHash = null,
        public ?string $nodeId = null,
        public ?string $locale = null,
        public ?int $revision = null,
        public ?string $revisionLabel = null,
        public array $seo = [],
        public array $menu = [],
        public array $globals = [],
        public ?string $release = null,
        public ?string $theme = null,
        public array $assets = ['styles' => [], 'scripts' => []],
        public array $pinnedManifestAssets = [],
        public array $blocks = [],
        public ?string $cacheKey = null,
        public bool $cacheHit = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $headers = [];
        if (is_array($data['headers'] ?? null)) {
            foreach ($data['headers'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers[$name] = $value;
                }
            }
        }

        $styles = [];
        $scripts = [];
        if (is_array($data['assets'] ?? null)) {
            foreach ($data['assets']['styles'] ?? [] as $s) {
                if (is_string($s) || is_array($s)) {
                    /** @var array<string, mixed>|string $s */
                    $styles[] = $s;
                }
            }
            foreach ($data['assets']['scripts'] ?? [] as $s) {
                if (is_string($s) || is_array($s)) {
                    /** @var array<string, mixed>|string $s */
                    $scripts[] = $s;
                }
            }
        }

        $envelope = null;
        if (($data['cacheEnvelope'] ?? null) instanceof CacheEnvelope) {
            $envelope = $data['cacheEnvelope'];
        } elseif (is_string($data['cacheEnvelope'] ?? null)) {
            $envelope = CacheEnvelope::tryFrom($data['cacheEnvelope']);
        }

        /** @var array<string, mixed> $seo */
        $seo = is_array($data['seo'] ?? null) ? $data['seo'] : [];
        /** @var list<array<string, mixed>> $menu */
        $menu = is_array($data['menu'] ?? null) ? array_values(array_filter($data['menu'], is_array(...))) : [];
        /** @var array<string, array<string, mixed>> $globals */
        $globals = is_array($data['globals'] ?? null) ? $data['globals'] : [];
        /** @var array<string, mixed> $pinnedAssets */
        $pinnedAssets = is_array($data['pinnedManifestAssets'] ?? null) ? $data['pinnedManifestAssets'] : [];
        /** @var list<array<string, mixed>> $blocks */
        $blocks = is_array($data['blocks'] ?? null) ? array_values(array_filter($data['blocks'], is_array(...))) : [];

        return new self(
            status: is_int($data['status'] ?? null) ? $data['status'] : 404,
            code: is_string($data['code'] ?? null) ? $data['code'] : 'not_found',
            headers: $headers,
            html: is_string($data['html'] ?? null) ? $data['html'] : '',
            fragmentsHtml: is_string($data['fragmentsHtml'] ?? null) ? $data['fragmentsHtml'] : '',
            etag: is_string($data['etag'] ?? null) ? $data['etag'] : null,
            cacheable: (bool) ($data['cacheable'] ?? false),
            cacheEnvelope: $envelope,
            releaseNo: is_int($data['releaseNo'] ?? null) ? $data['releaseNo'] : null,
            releaseLabel: is_string($data['releaseLabel'] ?? null) ? $data['releaseLabel'] : null,
            generation: is_int($data['generation'] ?? null) ? $data['generation'] : null,
            generationLabel: is_string($data['generationLabel'] ?? null) ? $data['generationLabel'] : null,
            location: is_string($data['location'] ?? null) ? $data['location'] : null,
            owner: is_string($data['owner'] ?? null) ? $data['owner'] : null,
            target: is_string($data['target'] ?? null) ? $data['target'] : null,
            canonical: is_string($data['canonical'] ?? null) ? $data['canonical'] : null,
            manifestHash: is_string($data['manifestHash'] ?? null) ? $data['manifestHash'] : null,
            nodeId: is_string($data['nodeId'] ?? null) ? $data['nodeId'] : null,
            locale: is_string($data['locale'] ?? null) ? $data['locale'] : null,
            revision: is_int($data['revision'] ?? null) ? $data['revision'] : null,
            revisionLabel: is_string($data['revisionLabel'] ?? null) ? $data['revisionLabel'] : null,
            seo: $seo,
            menu: $menu,
            globals: $globals,
            release: is_string($data['release'] ?? null) ? $data['release'] : null,
            theme: is_string($data['theme'] ?? null) ? $data['theme'] : null,
            assets: ['styles' => $styles, 'scripts' => $scripts],
            pinnedManifestAssets: $pinnedAssets,
            blocks: $blocks,
            cacheKey: is_string($data['cacheKey'] ?? null) ? $data['cacheKey'] : null,
            cacheHit: (bool) ($data['cacheHit'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if (in_array($this->status, PageView::REDIRECT_STATUSES, true)) {
            return [
                'status' => $this->status,
                'code' => $this->code,
                'location' => $this->location,
                'headers' => $this->headers,
                'releaseNo' => $this->releaseNo,
                'releaseLabel' => $this->releaseLabel,
                'generation' => $this->generation,
                'generationLabel' => $this->generationLabel,
                'owner' => $this->owner,
                'target' => $this->target,
                'html' => $this->html,
            ];
        }

        if ($this->status !== 200) {
            $out = [
                'status' => $this->status,
                'code' => $this->code,
                'headers' => $this->headers,
                'releaseNo' => $this->releaseNo,
                'generation' => $this->generation,
                'html' => $this->html,
            ];
            if ($this->generationLabel !== null) {
                $out['generationLabel'] = $this->generationLabel;
            }

            return $out;
        }

        if ($this->owner !== null && $this->owner !== 'cms.content') {
            return [
                'status' => 200,
                'code' => $this->code,
                'headers' => $this->headers,
                'releaseNo' => $this->releaseNo,
                'generation' => $this->generation,
                'generationLabel' => $this->generationLabel,
                'owner' => $this->owner,
                'target' => $this->target,
                'canonical' => $this->canonical,
                'html' => $this->html,
                'blocks' => $this->blocks,
            ];
        }

        return [
            'status' => $this->status,
            'code' => $this->code,
            'headers' => $this->headers,
            'etag' => $this->etag,
            'cacheable' => $this->cacheable,
            'cacheEnvelope' => $this->cacheEnvelope?->value,
            'generation' => $this->generation,
            'generationLabel' => $this->generationLabel,
            'manifestHash' => $this->manifestHash,
            'nodeId' => $this->nodeId,
            'locale' => $this->locale,
            'revision' => $this->revision,
            'revisionLabel' => $this->revisionLabel,
            'canonical' => $this->canonical,
            'seo' => $this->seo,
            'menu' => $this->menu,
            'globals' => $this->globals,
            'release' => $this->release,
            'theme' => $this->theme,
            'assets' => $this->assets,
            'pinnedManifestAssets' => $this->pinnedManifestAssets,
            'blocks' => $this->blocks,
            'fragmentsHtml' => $this->fragmentsHtml,
            'html' => $this->html,
            'cacheKey' => $this->cacheKey,
            'cacheHit' => $this->cacheHit,
        ];
    }

    public function toHttpResponse(?string $ifNoneMatch = null): Response
    {
        $headers = $this->headers;
        $etag = $headers['ETag'] ?? $this->etag;

        if (
            $this->status === 200
            && is_string($etag)
            && $etag !== ''
            && is_string($ifNoneMatch)
            && trim($ifNoneMatch) === $etag
        ) {
            return new Response('', 304, $headers);
        }

        if (! isset($headers['Content-Type']) && ! in_array($this->status, [301, 302, 307, 308], true)) {
            $headers['Content-Type'] = 'text/html; charset=UTF-8';
        }

        if ($this->release !== null && $this->release !== '' && ! isset($headers['X-Release'])) {
            $headers['X-Release'] = $this->release;
        }

        return new Response($this->html, $this->status, $headers);
    }
}
