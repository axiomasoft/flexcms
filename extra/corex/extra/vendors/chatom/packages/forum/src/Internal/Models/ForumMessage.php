<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Packman\Attributes\Internal;

/**
 * Per-space message model for the forum space.
 *
 * A thin CONCRETE subclass: HasChatomSpace resolves getTable() to the forum
 * space's "messages" table (forum_messages) and the space's id strategy, so a
 * forum post rehydrates to the isolated table across jobs/broadcasts/Scout —
 * never a runtime $table footgun.
 */
#[Internal]
final class ForumMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomEntity = 'messages';

    /**
     * Read the space name from config('chatom-forum.space') — the single source the provider
     * and side-table migrations also read — so renaming the forum space re-points this
     * concrete model to the right {space}_* table. 'default' fails fast in the provider.
     */
    protected function chatomSpaceName(): string
    {
        return resolve(ForumSettings::class)->space;
    }
}
