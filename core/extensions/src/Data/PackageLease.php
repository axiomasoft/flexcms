<?php

declare(strict_types=1);

namespace Flex\Extensions\Data;

use Flex\Extensions\Enums\RequestStage;
use Flex\Kernel\Support\TypedValue;
use stdClass;

final readonly class PackageLease
{
    public function __construct(
        public PackageIntent $intent,
        public RequestStage $stage,
        public int $number,
        public string $owner,
    ) {}

    public static function fromRow(stdClass $row): self
    {
        return new self(
            PackageIntent::fromRow($row),
            RequestStage::from(TypedValue::text($row->stage, true)),
            TypedValue::integer($row->lease_no),
            TypedValue::text($row->lease_owner, true),
        );
    }
}
