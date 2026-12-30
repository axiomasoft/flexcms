<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Locale;

use InvalidArgumentException;

/**
 * Lightweight eager LocaleContext carrying active locale and fallback chain without loading brick/money.
 */
final readonly class LocaleContext
{
    /**
     * @param  list<string>  $fallbacks
     */
    public function __construct(
        public string $locale,
        public array $fallbacks = [],
    ) {
        if (trim($locale) === '') {
            throw new InvalidArgumentException('LocaleContext locale must be non-empty.');
        }
    }

    /**
     * @return list<string>
     */
    public function chain(): array
    {
        $chain = [$this->locale];
        foreach ($this->fallbacks as $fallback) {
            if ($fallback !== '' && ! in_array($fallback, $chain, true)) {
                $chain[] = $fallback;
            }
        }

        return $chain;
    }
}
