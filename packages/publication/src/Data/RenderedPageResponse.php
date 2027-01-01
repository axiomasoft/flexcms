<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Publication\Enums\CacheEnvelope;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Render\Data\RenderedPage;
use Symfony\Component\HttpFoundation\Response;

/** A resolved route and its HTML result. Only explicit projections may leave this process. */
final readonly class RenderedPageResponse
{
    private const array SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'X-Frame-Options' => 'SAMEORIGIN',
    ];

    /** @param array<string, string> $headers */
    private function __construct(
        private PageView $page,
        public array $headers,
        public string $html,
        private ?RenderedPage $content = null,
        public ?CacheEnvelope $cacheEnvelope = null,
    ) {}

    /** Redirects and routes owned by another module have no CMS document. */
    public static function route(PageView $page): self
    {
        return new self($page, $page->headers, '');
    }

    public static function error(PageView $page, string $html): self
    {
        $headers = $page->headers + self::SECURITY_HEADERS + ['X-Robots-Tag' => 'noindex, nofollow'];

        return new self($page, $headers, $html);
    }

    public static function document(PageView $page, RenderedPage $content, string $html, CacheEnvelope $envelope): self
    {
        if ($page->privateResponse) {
            $envelope = CacheEnvelope::Interactive;
        }

        $headers = $page->headers + self::SECURITY_HEADERS;
        // Symfony merges case-insensitive header names in insertion order.
        foreach (array_keys($page->headers) as $name) {
            if ($name !== 'Cache-Control' && in_array(strtolower(str_replace('_', '-', $name)), ['cache-control', 'etag'], true)) {
                unset($headers[$name]);
            }
        }

        $headers['Cache-Control'] = $envelope->cacheControlHeader();
        if ($envelope->allowsSharedCache()) {
            $headers['ETag'] = self::computeEtag($page, $html);
            $headers['Vary'] = 'Accept-Encoding';
        }

        return new self($page, $headers, $html, $content, $envelope);
    }

    public function page(): PageView
    {
        return $this->page;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $page = $this->page;
        if ($page->isRedirect()) {
            return [
                'status' => $page->status,
                'code' => $page->code,
                'location' => $page->location,
                'headers' => $this->headers,
                'releaseNo' => $page->releaseNo,
                'releaseLabel' => $page->releaseLabel,
                'generation' => $page->generation,
                'generationLabel' => $page->generationLabel,
                'owner' => $page->owner,
                'target' => $page->target,
                'html' => $this->html,
            ];
        }

        if ($page->status !== 200) {
            $out = [
                'status' => $page->status,
                'code' => $page->code,
                'headers' => $this->headers,
                'releaseNo' => $page->releaseNo,
                'generation' => $page->generation,
                'html' => $this->html,
            ];
            if ($page->generationLabel !== null) {
                $out['generationLabel'] = $page->generationLabel;
            }

            return $out;
        }

        if (! $this->content instanceof RenderedPage) {
            return [
                'status' => 200,
                'code' => 'ok',
                'headers' => $this->headers,
                'releaseNo' => $page->releaseNo,
                'generation' => $page->generation,
                'generationLabel' => $page->generationLabel,
                'owner' => $page->owner,
                'target' => $page->target,
                'canonical' => $page->canonical,
                'html' => $this->html,
                'blocks' => [],
            ];
        }

        return [
            'status' => 200,
            'code' => 'ok',
            'headers' => $this->headers,
            'etag' => $this->headers['ETag'] ?? null,
            'cacheable' => $this->cacheEnvelope?->allowsSharedCache(),
            'cacheEnvelope' => $this->cacheEnvelope?->value,
            'generation' => $page->generation,
            'generationLabel' => $page->generationLabel,
            'manifestHash' => $page->manifestHash,
            'nodeId' => $page->nodeId,
            'locale' => $page->locale,
            'revision' => $page->revision,
            'revisionLabel' => $page->revisionLabel,
            'canonical' => $page->canonical,
            'seo' => $page->seo,
            'menu' => $page->menu,
            'globals' => $page->globals,
            'release' => $page->release,
            'theme' => $page->theme,
            'assets' => [
                'styles' => $this->content->assets->styles,
                'scripts' => $this->content->assets->scripts,
            ],
            'pinnedManifestAssets' => $page->pinnedManifestAssets,
            'blocks' => $page->blocks,
            'fragmentsHtml' => $this->content->html,
            'html' => $this->html,
            'cacheKey' => $page->cacheKey,
            'cacheHit' => $page->cacheHit,
        ];
    }

    public function toHttpResponse(?string $ifNoneMatch = null): Response
    {
        $headers = $this->headers;
        $status = $this->page->status;
        if (
            $status === 200
            && $this->cacheEnvelope?->allowsSharedCache() === true
            && $ifNoneMatch !== null
            && trim($ifNoneMatch) === ($headers['ETag'] ?? null)
        ) {
            return (new Response(headers: $headers))->setNotModified();
        }

        if (! isset($headers['Content-Type']) && ! $this->page->isRedirect()) {
            $headers['Content-Type'] = 'text/html; charset=UTF-8';
        }

        if ($this->content instanceof RenderedPage && $this->page->release !== '' && ! isset($headers['X-Release'])) {
            $headers['X-Release'] = $this->page->release;
        }

        return new Response($this->html, $status, $headers);
    }

    private static function computeEtag(PageView $view, string $fullHtml): string
    {
        $digest = substr(CanonicalJson::hash([
            'manifestHash' => $view->manifestHash,
            'nodeId' => $view->nodeId,
            'locale' => $view->locale,
            'revision' => $view->revision,
            'release' => $view->release,
            'theme' => $view->theme,
            'htmlSha256' => hash('sha256', $fullHtml),
        ]), 0, 16);

        return sprintf('W/"%d-%s"', (int) $view->generation, $digest);
    }
}
