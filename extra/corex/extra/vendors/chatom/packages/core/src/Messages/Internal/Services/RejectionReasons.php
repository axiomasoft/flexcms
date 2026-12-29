<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Messages\Contracts\RejectionReason;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Internal\Data\ContentRejection;
use Packman\Attributes\Internal;

/**
 * Which rejection reasons may reach a caller. Core reasons always may; any other reason must carry a code
 * "<plugin id>.<reason>" of an enabled plugin that no core code already uses, so two owners never publish the same
 * machine string and an unowned string never reaches the wire.
 */
#[Internal]
final readonly class RejectionReasons
{
    private const string REASON = '/^[a-z0-9]+(?:[_.:-][a-z0-9]+)*$/';

    /** @param  list<string>  $pluginIds  ids of the enabled plugins */
    public function __construct(private array $pluginIds) {}

    /** Why the reason may not be published, or null when it may. */
    public function problem(RejectionReason $reason): ?string
    {
        if ($reason instanceof RejectionCode || $reason instanceof ContentRejection) {
            return null;
        }

        $code = $reason->code();

        if (RejectionCode::tryFrom($code) instanceof RejectionCode || str_starts_with($code, RejectionCode::ContentInvalid->value.':')) {
            return "REJECTION_REASON_UNREGISTERED reason [{$code}] of ".$reason::class.' collides with a core reason';
        }

        if ($this->owner($code) === null) {
            return "REJECTION_REASON_UNREGISTERED reason [{$code}] of ".$reason::class.' has no "<plugin id>." prefix of an enabled plugin';
        }

        return null;
    }

    /** The enabled plugin whose id prefixes the code (the longest one), when the rest is a valid reason. */
    private function owner(string $code): ?string
    {
        $owner = null;

        foreach ($this->pluginIds as $id) {
            $rest = str_starts_with($code, $id.'.') ? substr($code, strlen($id) + 1) : '';

            if ($rest !== '' && preg_match(self::REASON, $rest) === 1 && strlen($id) > strlen($owner ?? '')) {
                $owner = $id;
            }
        }

        return $owner;
    }
}
