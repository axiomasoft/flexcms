<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use Flex\Publication\Contracts\PageCacheClassifier;
use Flex\Publication\Data\PageView;
use Flex\Publication\Enums\CacheEnvelope;

/**
 * Extensible registry classifying rendered PageViews into the 3-tier CacheEnvelope
 * (`ReleaseSnapshot`, `LiveTagged`, `Interactive`) without hardcoding third-party
 * block prefixes inside ReadPublishedPage.
 *
 * All registrations happen at boot time so singleton instances stay immutable and Octane-safe.
 */
final class CachePolicyRegistry implements PageCacheClassifier
{
    /** @var list<string> */
    public const array DEFAULT_INTERACTIVE_PREFIXES = [
        'forms.',
        'cart.',
        'checkout.',
        'chat.',
    ];

    /** @var list<string> */
    public const array DEFAULT_LIVE_PREFIXES = [
        'forms.',
        'store.',
        'shop.',
        'commerce.',
        'cart.',
        'checkout.',
        'chat.',
        'pickup.',
    ];

    /** @var list<string> */
    private array $interactivePrefixes;

    /** @var list<string> */
    private array $livePrefixes;

    /** @var list<PageCacheClassifier> */
    private array $classifiers = [];

    /**
     * @param  list<string>  $interactivePrefixes
     * @param  list<string>  $livePrefixes
     */
    public function __construct(
        array $interactivePrefixes = self::DEFAULT_INTERACTIVE_PREFIXES,
        array $livePrefixes = self::DEFAULT_LIVE_PREFIXES,
    ) {
        $this->interactivePrefixes = $interactivePrefixes;
        $this->livePrefixes = $livePrefixes;
    }

    public static function defaults(): self
    {
        return new self;
    }

    public function registerInteractivePrefix(string $prefix): self
    {
        $normalized = strtolower(trim($prefix));
        if ($normalized !== '' && ! in_array($normalized, $this->interactivePrefixes, true)) {
            $this->interactivePrefixes[] = $normalized;
        }

        return $this;
    }

    public function registerLivePrefix(string $prefix): self
    {
        $normalized = strtolower(trim($prefix));
        if ($normalized !== '' && ! in_array($normalized, $this->livePrefixes, true)) {
            $this->livePrefixes[] = $normalized;
        }

        return $this;
    }

    public function addClassifier(PageCacheClassifier $classifier): self
    {
        $this->classifiers[] = $classifier;

        return $this;
    }

    /** @return list<string> */
    public function interactivePrefixes(): array
    {
        return $this->interactivePrefixes;
    }

    /** @return list<string> */
    public function livePrefixes(): array
    {
        return $this->livePrefixes;
    }

    public function classify(PageView $view, string $fragmentsHtml): CacheEnvelope
    {
        if ($view->privateResponse || $view->status !== 200 || $view->generation === null || ($view->owner !== null && $view->owner !== 'cms.content')) {
            return CacheEnvelope::Interactive;
        }

        if ($view->closedFields !== []) {
            return CacheEnvelope::Interactive;
        }

        if (
            str_contains($fragmentsHtml, 'name="_token"')
            || str_contains($fragmentsHtml, 'csrf-token')
            || str_contains($fragmentsHtml, 'data-csrf')
        ) {
            return CacheEnvelope::Interactive;
        }

        $hasLiveTaggedBlock = false;

        foreach ($view->blocks as $block) {
            $status = (string) ($block['status'] ?? 'ok');
            if ($status !== 'ok' || ($block['fallbackActive'] ?? false) === true) {
                return CacheEnvelope::Interactive;
            }
            if (($block['revocable'] ?? false) === true || ($block['cacheable'] ?? true) === false) {
                return CacheEnvelope::Interactive;
            }

            $type = strtolower((string) ($block['type'] ?? ''));
            foreach ($this->interactivePrefixes as $prefix) {
                if (str_starts_with($type, $prefix)) {
                    return CacheEnvelope::Interactive;
                }
            }

            if (($block['dynamic'] ?? false) === true) {
                $hasLiveTaggedBlock = true;
            }

            foreach ($this->livePrefixes as $prefix) {
                if (str_starts_with($type, $prefix)) {
                    $hasLiveTaggedBlock = true;
                    break;
                }
            }

            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            if (is_array($data['items'] ?? null) && $data['items'] !== [] && $type !== '') {
                foreach ($data['items'] as $item) {
                    if (is_array($item) && (isset($item['price']) || isset($item['sku']) || isset($item['status']))) {
                        $hasLiveTaggedBlock = true;
                        break;
                    }
                }
            }
        }

        if (str_contains($fragmentsHtml, 'data-dynamic')) {
            $hasLiveTaggedBlock = true;
        }

        // Extensions can tighten the envelope, never undo a privacy or live-data restriction.
        foreach ($this->classifiers as $classifier) {
            $decision = $classifier->classify($view, $fragmentsHtml);
            if ($decision === CacheEnvelope::Interactive) {
                return $decision;
            }
            $hasLiveTaggedBlock = $hasLiveTaggedBlock || $decision === CacheEnvelope::LiveTagged;
        }

        return $hasLiveTaggedBlock ? CacheEnvelope::LiveTagged : CacheEnvelope::ReleaseSnapshot;
    }
}
