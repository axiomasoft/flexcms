<?php

declare(strict_types=1);

namespace Flex\Site\Data;

use Flex\Site\Exceptions\InvalidSegmentException;
use Normalizer;

/** Editorial slug validation and release routing must agree on the same Unicode form. */
final readonly class CmsSegment
{
    public string $value;

    public function __construct(string $segment)
    {
        if ($segment === '') {
            throw new InvalidSegmentException('invalid_cms_segment', 'CMS segment cannot be empty.');
        }
        if (! mb_check_encoding($segment, 'UTF-8')) {
            throw new InvalidSegmentException('invalid_utf8', 'Invalid UTF-8 in CMS slug.');
        }
        $nfc = Normalizer::normalize($segment, Normalizer::FORM_C);
        if (! is_string($nfc) || $nfc === '') {
            throw new InvalidSegmentException('nfc_normalization_failed', 'NFC normalization failed.');
        }
        if (preg_match('/\A[\p{L}\p{N}-]+\z/u', $nfc) !== 1) {
            throw new InvalidSegmentException('invalid_cms_segment', "Invalid CMS segment '{$segment}'.");
        }

        $this->value = $nfc;
    }
}
