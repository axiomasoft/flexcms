<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class InternalLink
{
    public function __construct(
        public string $label,
        public ?string $targetNodeId,
        public ?string $href = null,
    ) {
        if (trim($label) === '' || mb_strlen($label) > 120) {
            throw new ContentException('invalid_link_label', 422, 'Link label must be 1..120 characters.');
        }
        if ($targetNodeId === null && $href === null) {
            throw new ContentException('invalid_link_target', 422, 'Link requires targetNodeId or allowed https href.');
        }
        if ($targetNodeId !== null && $href !== null) {
            throw new ContentException('invalid_link_target', 422, 'Link cannot specify both targetNodeId and href.');
        }
        if ($targetNodeId !== null && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,95}$/', $targetNodeId) !== 1) {
            throw new ContentException('invalid_link_target', 422, "Invalid targetNodeId '{$targetNodeId}'.");
        }
        // Preserve the stored BASE format; enforce new URL policy at validation boundaries.
        if ($href !== null && (! str_starts_with($href, 'https://') || strlen($href) > 512 || strpbrk($href, "<>\"\0\r\n") !== false)) {
            throw new ContentException('invalid_link_href', 422, 'External link must use an allowed https:// URL.');
        }
    }

    public static function isSafeHref(string $href): bool
    {
        return ! (! str_starts_with($href, 'https://') || strlen($href) > 512
            || preg_match('/[\\x00-\\x20\\x7f<>"\\\\]/', $href) === 1
            || filter_var($href, FILTER_VALIDATE_URL) === false
            || parse_url($href, PHP_URL_USER) !== null || parse_url($href, PHP_URL_PASS) !== null);
    }

    public function validateHref(): void
    {
        if ($this->href !== null && ! self::isSafeHref($this->href)) {
            throw new ContentException('invalid_link_href', 422, 'External link must use an allowed https:// URL.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $allowed = ['label', 'nodeId', 'targetNodeId', 'href'];
        foreach (array_keys($data) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new ContentException('unknown_field', 422, "Unknown link property '{$k}'.");
            }
        }
        $label = $data['label'] ?? null;
        if (! is_string($label)) {
            throw new ContentException('invalid_link_label', 422, 'Link label must be a string.');
        }
        $nodeId = $data['nodeId'] ?? ($data['targetNodeId'] ?? null);
        $href = $data['href'] ?? null;
        if ($nodeId !== null && ! is_string($nodeId)) {
            throw new ContentException('invalid_link_target', 422, 'nodeId must be a string.');
        }
        if ($href !== null && ! is_string($href)) {
            throw new ContentException('invalid_link_href', 422, 'href must be a string.');
        }

        return new self($label, $nodeId, $href);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        $out = ['label' => $this->label];
        if ($this->targetNodeId !== null) {
            $out['nodeId'] = $this->targetNodeId;
        }
        if ($this->href !== null) {
            $out['href'] = $this->href;
        }

        return $out;
    }
}
