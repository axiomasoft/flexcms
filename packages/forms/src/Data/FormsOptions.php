<?php

declare(strict_types=1);

namespace Flex\Forms\Data;

final readonly class FormsOptions
{
    /** @param list<string> $allowedReplyDomains */
    public function __construct(public array $allowedReplyDomains) {}

    /** Compare the complete domain so unrelated suffix matches cannot bypass an allowlist. */
    public function allowsReply(string $email): bool
    {
        if ($this->allowedReplyDomains === []) {
            return true;
        }

        $separator = strrpos($email, '@');

        return $separator !== false && in_array(strtolower(substr($email, $separator + 1)), $this->allowedReplyDomains, true);
    }
}
