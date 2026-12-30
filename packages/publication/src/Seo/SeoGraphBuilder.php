<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Seo;

/**
 * Deterministic Schema.org `@graph` JSON-LD generator emitting `Organization`, `WebSite`,
 * `WebPage`, `BreadcrumbList`, and `FAQPage` (when `core.faq-accordion` / `core.faq` blocks exist).
 * Pure stateless function with zero database or network calls.
 */
final readonly class SeoGraphBuilder
{
    /**
     * @param  array<string, mixed>  $seo
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, array<string, mixed>>  $globals
     * @return array<string, mixed>
     */
    public function build(
        string $canonicalUrl,
        string $locale,
        string $title,
        ?string $description = null,
        array $seo = [],
        array $blocks = [],
        array $globals = [],
    ): array {
        $origin = $this->extractOrigin($canonicalUrl);
        $siteName = $this->resolveSiteName($seo, $globals, $origin);
        $logoUrl = $this->resolveLogoUrl($seo, $globals);

        $orgId = $origin !== '' ? $origin.'/#organization' : '#organization';
        $websiteId = $origin !== '' ? $origin.'/#website' : '#website';
        $webpageId = $canonicalUrl !== '' ? $canonicalUrl.'#webpage' : '#webpage';

        $graph = [];

        if ($siteName !== '') {
            $org = [
                '@type' => 'Organization',
                '@id' => $orgId,
                'name' => $siteName,
            ];
            if ($origin !== '') {
                $org['url'] = $origin.'/';
            }
            if ($logoUrl !== null) {
                $org['logo'] = [
                    '@type' => 'ImageObject',
                    'url' => $logoUrl,
                ];
            }
            $sameAs = $this->resolveSameAs($seo, $globals);
            if ($sameAs !== []) {
                $org['sameAs'] = $sameAs;
            }
            $graph[] = $org;
        }

        $website = [
            '@type' => 'WebSite',
            '@id' => $websiteId,
            'inLanguage' => $locale,
        ];
        if ($origin !== '') {
            $website['url'] = $origin.'/';
        }
        if ($siteName !== '') {
            $website['name'] = $siteName;
            $website['publisher'] = ['@id' => $orgId];
        }
        $graph[] = $website;

        $webpage = [
            '@type' => is_string($seo['schemaType'] ?? null) && $seo['schemaType'] !== '' ? $seo['schemaType'] : 'WebPage',
            '@id' => $webpageId,
            'url' => $canonicalUrl,
            'name' => $title,
            'inLanguage' => $locale,
            'isPartOf' => ['@id' => $websiteId],
        ];
        if ($description !== null && $description !== '') {
            $webpage['description'] = $description;
        }
        if (is_string($seo['ogImage'] ?? null) && $seo['ogImage'] !== '') {
            $webpage['primaryImageOfPage'] = [
                '@type' => 'ImageObject',
                'url' => $seo['ogImage'],
            ];
        }

        $breadcrumbNode = $this->buildBreadcrumbList($canonicalUrl, $origin, $title, $seo);
        if ($breadcrumbNode !== null) {
            $webpage['breadcrumb'] = ['@id' => $breadcrumbNode['@id']];
        }

        $graph[] = $webpage;

        if ($breadcrumbNode !== null) {
            $graph[] = $breadcrumbNode;
        }

        $faqNode = $this->buildFaqPage($canonicalUrl, $blocks);
        if ($faqNode !== null) {
            $graph[] = $faqNode;
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * Encodes the `@graph` payload safely for inline `<script type="application/ld+json">` embedding.
     *
     * @param  array<string, mixed>  $graph
     */
    public function encode(array $graph): string
    {
        return json_encode(
            $graph,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param  array<string, mixed>  $seo
     * @return ?array<string, mixed>
     */
    private function buildBreadcrumbList(string $canonicalUrl, string $origin, string $title, array $seo): ?array
    {
        $items = [];

        $explicit = $seo['breadcrumbs'] ?? null;
        if (is_array($explicit) && $explicit !== []) {
            $pos = 1;
            foreach ($explicit as $crumb) {
                if (! is_array($crumb) || ! is_string($crumb['name'] ?? null) || trim($crumb['name']) === '') {
                    continue;
                }
                $entry = [
                    '@type' => 'ListItem',
                    'position' => $pos++,
                    'name' => trim($crumb['name']),
                ];
                if (is_string($crumb['url'] ?? null) && trim($crumb['url']) !== '') {
                    $entry['item'] = trim($crumb['url']);
                }
                $items[] = $entry;
            }
        } elseif ($origin !== '' && $canonicalUrl !== '') {
            $path = (string) parse_url($canonicalUrl, PHP_URL_PATH);
            $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $s): bool => $s !== ''));
            if ($segments !== []) {
                $items[] = [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => 'Home',
                    'item' => $origin.'/',
                ];
                $acc = '';
                $total = count($segments);
                foreach ($segments as $idx => $segment) {
                    $acc .= '/'.$segment;
                    $isLast = ($idx === $total - 1);
                    $name = $isLast && $title !== ''
                        ? $title
                        : ucwords(str_replace(['-', '_'], ' ', rawurldecode($segment)));
                    $items[] = [
                        '@type' => 'ListItem',
                        'position' => $idx + 2,
                        'name' => $name,
                        'item' => $origin.$acc,
                    ];
                }
            }
        }

        if ($items === []) {
            return null;
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => ($canonicalUrl !== '' ? $canonicalUrl : $origin).'#breadcrumb',
            'itemListElement' => $items,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return ?array<string, mixed>
     */
    private function buildFaqPage(string $canonicalUrl, array $blocks): ?array
    {
        $questions = [];
        foreach ($blocks as $block) {
            $type = strtolower(is_string($block['type'] ?? null) ? $block['type'] : '');
            if ($type !== 'core.faq-accordion' && $type !== 'core.faq') {
                continue;
            }
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $q = is_string($item['question'] ?? null) ? trim($item['question']) : '';
                $a = is_string($item['answer'] ?? null) ? trim($item['answer']) : '';
                if ($q === '' || $a === '') {
                    continue;
                }
                $questions[] = [
                    '@type' => 'Question',
                    'name' => $q,
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $a,
                    ],
                ];
            }
        }

        if ($questions === []) {
            return null;
        }

        return [
            '@type' => 'FAQPage',
            '@id' => $canonicalUrl.'#faq',
            'mainEntity' => $questions,
        ];
    }

    private function extractOrigin(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        if (! is_string($scheme) || ! is_string($host) || $host === '') {
            return '';
        }

        return strtolower($scheme).'://'.strtolower($host).(is_int($port) ? ':'.$port : '');
    }

    /**
     * @param  array<string, mixed>  $seo
     * @param  array<string, array<string, mixed>>  $globals
     */
    private function resolveSiteName(array $seo, array $globals, string $origin): string
    {
        foreach (['siteName', 'organizationName'] as $key) {
            if (is_string($seo[$key] ?? null) && trim($seo[$key]) !== '') {
                return trim($seo[$key]);
            }
        }
        foreach ($globals as $global) {
            $values = is_array($global['values'] ?? null) ? $global['values'] : $global;
            foreach (['siteName', 'organizationName', 'brandName'] as $key) {
                if (is_string($values[$key] ?? null) && trim($values[$key]) !== '') {
                    return trim($values[$key]);
                }
            }
        }
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * @param  array<string, mixed>  $seo
     * @param  array<string, array<string, mixed>>  $globals
     */
    private function resolveLogoUrl(array $seo, array $globals): ?string
    {
        if (is_string($seo['organizationLogo'] ?? null) && trim($seo['organizationLogo']) !== '') {
            return trim($seo['organizationLogo']);
        }
        foreach ($globals as $global) {
            $values = is_array($global['values'] ?? null) ? $global['values'] : $global;
            if (is_string($values['logoUrl'] ?? null) && trim($values['logoUrl']) !== '') {
                return trim($values['logoUrl']);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $seo
     * @param  array<string, array<string, mixed>>  $globals
     * @return list<string>
     */
    private function resolveSameAs(array $seo, array $globals): array
    {
        $raw = $seo['sameAs'] ?? null;
        if (! is_array($raw)) {
            foreach ($globals as $global) {
                $values = is_array($global['values'] ?? null) ? $global['values'] : $global;
                if (is_array($values['sameAs'] ?? null)) {
                    $raw = $values['sameAs'];
                    break;
                }
            }
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $out[] = trim($entry);
            }
        }

        return $out;
    }
}
