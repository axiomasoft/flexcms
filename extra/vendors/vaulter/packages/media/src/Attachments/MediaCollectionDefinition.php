<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Declarative rules for a named media collection slot on a host model (cardinality, MIME allowlist,
 * byte limit, optional disk override, and fallback URLs).
 */
#[Api(since: '1.0')]
final class MediaCollectionDefinition
{
    private bool $single = false;

    private ?int $maxFiles = null;

    /** @var list<string> */
    private array $acceptedMimeTypes = [];

    private ?int $maxFileSize = null;

    private ?string $disk = null;

    private ?string $fallbackUrl = null;

    /** @var array<string, string> */
    private array $conversionFallbacks = [];

    public function __construct(private readonly string $name)
    {
        if ($name === '' || strlen($name) > 64 || preg_match('/^[a-z0-9][a-z0-9_.-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid media collection name [%s].', $name));
        }
    }

    public function singleFile(bool $single = true): self
    {
        $this->single = $single;
        if ($single) {
            $this->maxFiles = 1;
        } elseif ($this->maxFiles === 1) {
            $this->maxFiles = null;
        }

        return $this;
    }

    public function maxFiles(?int $max): self
    {
        if ($max !== null && $max < 1) {
            throw new InvalidArgumentException('Collection maxFiles must be at least 1 or null.');
        }

        $this->maxFiles = $max;
        if ($max !== null && $max > 1) {
            $this->single = false;
        }

        return $this;
    }

    /** @param list<string> $mimeTypes Exact types (`image/webp`) or wildcards (`image/*`) */
    public function acceptsMimeTypes(array $mimeTypes): self
    {
        $normalized = [];
        foreach ($mimeTypes as $mime) {
            $trimmed = strtolower(trim($mime));
            if ($trimmed !== '') {
                $normalized[] = $trimmed === 'image/jpg' ? 'image/jpeg' : $trimmed;
            }
        }

        $this->acceptedMimeTypes = array_values(array_unique($normalized));

        return $this;
    }

    public function maxFileSize(?int $bytes): self
    {
        if ($bytes !== null && $bytes < 1) {
            throw new InvalidArgumentException('Collection maxFileSize must be positive or null.');
        }

        $this->maxFileSize = $bytes;

        return $this;
    }

    public function disk(?string $disk): self
    {
        $this->disk = $disk !== null && trim($disk) !== '' ? trim($disk) : null;

        return $this;
    }

    public function fallbackUrl(?string $url): self
    {
        $this->fallbackUrl = $url !== null && trim($url) !== '' ? trim($url) : null;

        return $this;
    }

    public function fallbackForConversion(string $conversion, string $url): self
    {
        if ($conversion === '' || $url === '') {
            throw new InvalidArgumentException('Conversion name and fallback URL must be non-empty.');
        }

        $this->conversionFallbacks[$conversion] = $url;

        return $this;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isSingleFile(): bool
    {
        return $this->single;
    }

    public function maxFilesLimit(): ?int
    {
        return $this->maxFiles;
    }

    /** @return list<string> */
    public function acceptedMimeTypes(): array
    {
        return $this->acceptedMimeTypes;
    }

    public function maxFileSizeBytes(): ?int
    {
        return $this->maxFileSize;
    }

    public function diskName(): ?string
    {
        return $this->disk;
    }

    public function fallbackUrlFor(?string $conversion = null): ?string
    {
        if ($conversion !== null && $conversion !== '' && isset($this->conversionFallbacks[$conversion])) {
            return $this->conversionFallbacks[$conversion];
        }

        return $this->fallbackUrl;
    }

    public function acceptsMime(string $mimeType): bool
    {
        if ($this->acceptedMimeTypes === []) {
            return true;
        }

        $candidate = strtolower(trim(explode(';', $mimeType, 2)[0]));
        if ($candidate === 'image/jpg') {
            $candidate = 'image/jpeg';
        }

        foreach ($this->acceptedMimeTypes as $allowed) {
            if ($allowed === '*/*' || $allowed === $candidate) {
                return true;
            }
            if (str_ends_with($allowed, '/*') && str_starts_with($candidate, substr($allowed, 0, -1))) {
                return true;
            }
        }

        return false;
    }
}
