<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

/**
 * Typed document body for site-wide Global documents (`NodeKind::Global`),
 * e.g. site header/footer settings, contact info, announcement banners, and brand tokens
 * injected into every published layout without per-request database queries.
 */
final readonly class GlobalBody
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        public array $values,
        public string $handle = '',
        public ?string $blueprintKey = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $values = StrictJsonDecoder::normalizeMap(
            $data['values'] ?? null,
            'invalid_global_body',
            'Global document requires values object.',
        );
        $handle = is_string($data['handle'] ?? null) ? trim($data['handle']) : '';
        $blueprintKey = is_string($data['blueprintKey'] ?? null) && trim($data['blueprintKey']) !== ''
            ? trim($data['blueprintKey'])
            : null;

        if ($handle !== '' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $handle) !== 1) {
            throw new ContentException('invalid_global_handle', 422, "Invalid global handle '{$handle}'.");
        }

        return new self(
            values: $values,
            handle: $handle,
            blueprintKey: $blueprintKey,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'values' => $this->values === [] ? new \stdClass : $this->values,
        ];
        if ($this->handle !== '') {
            $out['handle'] = $this->handle;
        }
        if ($this->blueprintKey !== null) {
            $out['blueprintKey'] = $this->blueprintKey;
        }

        return $out;
    }
}
