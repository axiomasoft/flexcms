<?php

declare(strict_types=1);

namespace Flex\Dam\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use enshrined\svgSanitize\Sanitizer;
use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Exceptions\MediaSecurityException;
use Flex\Foundation\Context\Contracts\Principal;

/**
 * 5-layer SVG security guard (K06 / CVE-2026-107380):
 * 1. Explicit AzGuard permission `media.upload_svg`
 * 2. ImageMagick processing ban for SVG
 * 3. Pre-XML-parser rejection of <!DOCTYPE / <!ENTITY / <!ELEMENT / <!ATTLIST
 * 4. enshrined/svg-sanitize >= 1.1.1 + strict DOM post-pass (<style>, <foreignObject>, href/xlink:href, download, on*)
 * 5. CSP sandbox header for delivery via <img src>
 */
final class SvgSanitizer
{
    public const string PERMISSION_ENTITY = 'media.asset';

    public const string PERMISSION_ACTION = 'upload_svg';

    public const string CSP_HEADER = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    public const string MIME_TYPE = 'image/svg+xml';

    /**
     * Layer 1 + Layers 3–4 using an explicit AccessChecker principal check.
     */
    public function authorizeAndSanitize(
        string $rawSvg,
        Principal $principal,
        AccessChecker $accessChecker,
    ): string {
        $allowed = $accessChecker->allowed($principal, self::PERMISSION_ENTITY, self::PERMISSION_ACTION);

        return $this->sanitize($rawSvg, hasUploadSvgPermission: $allowed);
    }

    /**
     * Layer 2: refuse routing SVG to ImageMagick / Imagick.
     */
    public static function assertNotRoutedToImageMagick(string $mimeType, string $driver): void
    {
        $normalizedMime = strtolower(trim($mimeType));
        $normalizedDriver = strtolower(trim($driver));
        if (
            ($normalizedMime === self::MIME_TYPE || str_contains($normalizedMime, 'svg'))
            && (str_contains($normalizedDriver, 'imagick') || str_contains($normalizedDriver, 'imagemagick'))
        ) {
            throw new MediaSecurityException(
                'svg_imagemagick_forbidden',
                422,
                'SVG assets must never be processed through ImageMagick.',
            );
        }
    }

    /**
     * Layers 1, 3, and 4.
     */
    public function sanitize(string $rawSvg, bool $hasUploadSvgPermission = true): string
    {
        // Layer 1: explicit AzGuard permission `media.upload_svg`.
        if (! $hasUploadSvgPermission) {
            throw new MediaSecurityException(
                'svg_permission_required',
                403,
                'Permission media.upload_svg is required to upload SVG assets.',
            );
        }

        // Layer 3: raw-byte check strictly BEFORE any XML parser is invoked (CVE-2026-107380).
        $this->rejectDangerousDeclarationsBeforeParsing($rawSvg);

        // Layer 4a: enshrined/svg-sanitize >= 1.1.1.
        $sanitizer = new Sanitizer;
        $sanitizer->removeRemoteReferences(true);
        $sanitizer->removeXMLTag(false);
        $clean = $sanitizer->sanitize($rawSvg);
        if (! is_string($clean) || trim($clean) === '') {
            throw new MediaSecurityException('svg_invalid', 422, 'SVG payload failed sanitization.');
        }

        // Layer 4b: strict DOM post-pass (<style>, <foreignObject>, <script>, on*, download, unsafe href/xlink:href).
        return $this->postPassStrip($clean);
    }

    /**
     * Layer 3: reject <!DOCTYPE / <!ENTITY / <!ELEMENT / <!ATTLIST / NUL bytes prior to XML parsing.
     */
    public function rejectDangerousDeclarationsBeforeParsing(string $rawSvg): void
    {
        if (trim($rawSvg) === '') {
            throw new MediaSecurityException('svg_empty', 422, 'SVG payload must not be empty.');
        }

        if (str_contains($rawSvg, "\0")) {
            throw new MediaSecurityException('svg_xxe_blocked', 422, 'SVG payload contains NUL bytes.');
        }

        // Strip UTF-8 / UTF-16 BOM and normalize UTF-16 encodings before scanning declarations.
        $scan = $rawSvg;
        if (str_starts_with($scan, "\xEF\xBB\xBF")) {
            $scan = substr($scan, 3);
        } elseif (str_starts_with($scan, "\xFF\xFE")) {
            $scan = mb_convert_encoding(substr($scan, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($scan, "\xFE\xFF")) {
            $scan = mb_convert_encoding(substr($scan, 2), 'UTF-8', 'UTF-16BE');
        }

        if (preg_match('/<!\s*(DOCTYPE|ENTITY|ELEMENT|ATTLIST)\b/i', $scan) === 1) {
            throw new MediaSecurityException(
                'svg_xxe_blocked',
                422,
                'SVG declarations (<!DOCTYPE, <!ENTITY, <!ELEMENT, <!ATTLIST) are blocked before XML parsing.',
            );
        }
    }

    private function postPassStrip(string $sanitizedSvg): string
    {
        $prevErrors = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $loaded = $dom->loadXML($sanitizedSvg, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOCDATA);
            if (! $loaded || ! $dom->documentElement instanceof DOMElement) {
                throw new MediaSecurityException('svg_invalid', 422, 'Sanitized SVG could not be parsed.');
            }

            if (strtolower((string) $dom->documentElement->localName) !== 'svg') {
                throw new MediaSecurityException('svg_invalid', 422, 'SVG root element must be <svg>.');
            }

            $this->stripNodeRecursively($dom->documentElement);
            $output = $dom->saveXML($dom->documentElement);
            if (! is_string($output) || trim($output) === '') {
                throw new MediaSecurityException('svg_invalid', 422, 'Unable to serialize sanitized SVG.');
            }

            return $output;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
    }

    private function stripNodeRecursively(DOMNode $node): void
    {
        $forbiddenElements = [
            'script', 'style', 'foreignobject', 'iframe', 'object', 'embed', 'applet', 'link', 'meta', 'base',
            'animate', 'animatemotion', 'animatetransform', 'set', 'handler', 'listener',
        ];

        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                $localName = strtolower((string) $child->localName);
                if (in_array($localName, $forbiddenElements, true)) {
                    $node->removeChild($child);

                    continue;
                }
                $this->stripUnsafeAttributes($child);
                $this->stripNodeRecursively($child);
            }
        }

        if ($node instanceof DOMElement) {
            $this->stripUnsafeAttributes($node);
        }
    }

    private function stripUnsafeAttributes(DOMElement $element): void
    {
        $toRemove = [];
        foreach ($element->attributes as $attr) {
            $name = strtolower($attr->nodeName);
            $localName = strtolower($attr->localName ?? $name);
            $value = trim($attr->nodeValue ?? '');

            if (str_starts_with($localName, 'on') || $localName === 'download') {
                $toRemove[] = $attr->nodeName;

                continue;
            }

            if ($localName === 'style' && ! $this->isSafeStyleAttribute($value)) {
                $toRemove[] = $attr->nodeName;

                continue;
            }

            if ($localName === 'href' || $name === 'xlink:href' || $localName === 'formaction' || $localName === 'src') {
                if (! $this->isSafeHref($value)) {
                    $toRemove[] = $attr->nodeName;
                }
            }
        }

        foreach ($toRemove as $attrName) {
            $element->removeAttribute($attrName);
        }
    }

    private function isSafeStyleAttribute(string $value): bool
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $withoutComments = preg_replace('#/\*.*?\*/#s', '', $decoded) ?? $decoded;
        $normalized = preg_replace('/[\x00-\x1F\x7F]+/', '', $withoutComments) ?? $withoutComments;

        if (preg_match('/(@import|expression\s*\(|javascript\s*:|vbscript\s*:|data\s*:|behavior\s*:|-moz-binding\s*:)/i', $normalized) === 1) {
            return false;
        }

        if (preg_match_all('/url\s*\(([^)]*)\)/i', $normalized, $matches) > 0) {
            foreach ($matches[1] as $target) {
                $clean = trim($target, " \t\n\r\0\x0B\"'");
                if ($clean === '' || ! str_starts_with($clean, '#')) {
                    return false;
                }
            }
        }

        return true;
    }

    private function isSafeHref(string $value): bool
    {
        if ($value === '') {
            return true;
        }

        // Only allow same-document fragment references (e.g. #gradient-1) inside sanitized SVGs.
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $trimmed = trim(preg_replace('/[\x00-\x20]+/', '', $decoded) ?? '');

        return str_starts_with($trimmed, '#');
    }
}
