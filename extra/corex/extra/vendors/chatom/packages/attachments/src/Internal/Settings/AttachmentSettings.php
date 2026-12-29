<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Settings;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Storage\Enums\MediaKind;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AttachmentSettings
{
    /**
     * @param  list<string>  $allowedTypes
     * @param  array<string, int>  $maxSize
     */
    public function __construct(
        public ?string $disk,
        public array $allowedTypes,
        public array $maxSize,
        public bool $unbounded,
    ) {}

    public function maxSizeFor(mixed $override, string $type, string $spaceId = 'default'): ?int
    {
        $sizes = $override ?? $this->maxSize;
        $path = "spaces.{$spaceId}.settings.attachments.max_size";
        $problems = [];

        if (! is_array($sizes) || ($sizes !== [] && array_is_list($sizes))) {
            throw InvalidConfigurationException::fromProblems(["{$path}: must be a map of integers"]);
        }
        $validated = [];
        $allowed = ['default', ...array_column(MediaKind::cases(), 'value')];
        foreach ($sizes as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                $problems[] = "{$path}.{$key}: unknown attachment type";
            }

            if (is_string($key) && is_int($value)) {
                $validated[$key] = $value;
            }

            if (! is_int($value)) {
                $problems[] = "{$path}.{$key}: must be an integer, got ".get_debug_type($value);
            } elseif ($value < 1 || $value > 10_737_418_240) {
                $problems[] = "{$path}.{$key}: must be between 1 and 10737418240, got {$value}";
            }
        }

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }

        return $this->unbounded ? null : ($validated[$type] ?? $validated['default'] ?? $this->maxSize['default']);
    }

    /** @return list<string> */
    public function allowedTypesFor(mixed $override, string $spaceId = 'default'): array
    {
        $types = $override ?? $this->allowedTypes;
        $path = "spaces.{$spaceId}.settings.attachments.allowed_types";

        if (! is_array($types) || ! array_is_list($types)) {
            throw InvalidConfigurationException::fromProblems(["{$path}: must be a list of attachment types"]);
        }
        $allowed = array_column(MediaKind::cases(), 'value');
        $problems = [];
        $validated = [];
        foreach ($types as $index => $type) {
            if (! is_string($type) || ! in_array($type, $allowed, true)) {
                $problems[] = "{$path}.{$index}: must be one of ".implode(', ', $allowed);
            } else {
                $validated[] = $type;
            }
        }

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }

        return $validated;
    }
}
