<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ContentFilterSettings
{
    /**
     * @param  list<string>  $blocklist
     */
    public function __construct(
        public array $blocklist,
    ) {}

    public function forSpace(Space $space): self
    {
        $override = $space->settingValue('content_filters.blocklist');

        if (! is_array($override)) {
            return $this;
        }

        /** @var list<string> $terms */
        $terms = array_values(array_filter($override, is_string(...)));

        return new self($terms);
    }
}
