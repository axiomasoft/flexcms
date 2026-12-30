<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Declarative specification for a derived image conversion preset (dimensions, fit mode,
 * output format, quality, collection scoping, responsive widths, and queue flag).
 */
#[Api(since: '1.0')]
final class ConversionSpec
{
    private ?int $width = null;

    private ?int $height = null;

    private ConversionFit $fit = ConversionFit::Contain;

    private ImageFormat $format = ImageFormat::Original;

    private int $quality = 82;

    /** @var list<string> */
    private array $collections = [];

    /** @var list<int> */
    private array $responsiveWidths = [];

    private bool $queued = false;

    public function __construct(private readonly string $name)
    {
        if ($name === '' || strlen($name) > 64 || preg_match('/^[a-z0-9][a-z0-9_.-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid media conversion name [%s].', $name));
        }
    }

    public function width(?int $width): self
    {
        if ($width !== null && $width < 1) {
            throw new InvalidArgumentException('Conversion width must be positive or null.');
        }

        $this->width = $width;

        return $this;
    }

    public function height(?int $height): self
    {
        if ($height !== null && $height < 1) {
            throw new InvalidArgumentException('Conversion height must be positive or null.');
        }

        $this->height = $height;

        return $this;
    }

    public function fit(ConversionFit $fit): self
    {
        $this->fit = $fit;

        return $this;
    }

    public function format(ImageFormat $format): self
    {
        $this->format = $format;

        return $this;
    }

    public function quality(int $quality): self
    {
        if ($quality < 1 || $quality > 100) {
            throw new InvalidArgumentException('Conversion quality must be between 1 and 100.');
        }

        $this->quality = $quality;

        return $this;
    }

    /** @param list<string> $collections */
    public function onlyCollections(array $collections): self
    {
        $this->collections = array_values(array_unique(array_filter(
            $collections,
            static fn (string $name): bool => $name !== '',
        )));

        return $this;
    }

    /** @param list<int> $widths Positive pixel widths for responsive srcset variants */
    public function responsiveWidths(array $widths): self
    {
        $clean = [];
        foreach ($widths as $width) {
            if ($width < 1) {
                throw new InvalidArgumentException('Responsive widths must be positive integers.');
            }
            $clean[] = $width;
        }
        $clean = array_values(array_unique($clean));
        sort($clean);
        $this->responsiveWidths = $clean;

        return $this;
    }

    public function queued(bool $queued = true): self
    {
        $this->queued = $queued;

        return $this;
    }

    public function nonQueued(): self
    {
        return $this->queued(false);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function targetWidth(): ?int
    {
        return $this->width;
    }

    public function targetHeight(): ?int
    {
        return $this->height;
    }

    public function fitMode(): ConversionFit
    {
        return $this->fit;
    }

    public function outputFormat(): ImageFormat
    {
        return $this->format;
    }

    public function qualityValue(): int
    {
        return $this->quality;
    }

    /** @return list<string> */
    public function collections(): array
    {
        return $this->collections;
    }

    public function appliesToCollection(string $collection): bool
    {
        return $this->collections === [] || in_array($collection, $this->collections, true);
    }

    /** @return list<int> */
    public function responsiveWidthList(): array
    {
        return $this->responsiveWidths;
    }

    public function isQueued(): bool
    {
        return $this->queued;
    }

    public function usesFocalPoint(): bool
    {
        return $this->fit === ConversionFit::Crop || $this->fit === ConversionFit::Cover;
    }

    /**
     * Build a deterministic width-specific responsive variant spec derived from this conversion.
     */
    public function forResponsiveWidth(int $width): self
    {
        $variantName = self::responsiveVariantName($this->name, $width);
        $variant = (new self($variantName))
            ->width($width)
            ->fit($this->fit)
            ->format($this->format)
            ->quality($this->quality)
            ->onlyCollections($this->collections)
            ->queued($this->queued);

        if ($this->width !== null && $this->height !== null && $this->width > 0) {
            $scaledHeight = max(1, (int) round(($this->height / $this->width) * $width));
            $variant->height($scaledHeight);
        }

        return $variant;
    }

    public static function responsiveVariantName(string $conversion, int $width): string
    {
        return $conversion.'__w'.$width;
    }

    /**
     * Deterministic scope-isolated hash of conversion parameters + source digest + focal point
     * (when fit uses focal point). Used for CAS conversion deduplication and staleness detection.
     */
    public function specHash(string $scopeKey, string $sourceSha256, ?FocalPoint $focalPoint = null): string
    {
        $payload = [
            'scope' => $scopeKey,
            'source' => strtolower($sourceSha256),
            'width' => $this->width,
            'height' => $this->height,
            'fit' => $this->fit->value,
            'format' => $this->format->value,
            'quality' => $this->quality,
            'focal' => $this->usesFocalPoint() ? ($focalPoint ?? FocalPoint::center())->canonicalKey() : null,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
