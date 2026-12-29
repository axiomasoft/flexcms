<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Packman\Attributes\Internal;

/**
 * Per-space reaction model for the forum space.
 *
 * A thin CONCRETE subclass: HasChatomSpace resolves getTable() to the forum
 * space's "reactions" table (forum_reactions) and the space's id strategy, so a
 * reaction on a forum post lands in the isolated table — never a runtime $table
 * footgun.
 */
#[Internal]
final class ForumReaction extends Reaction
{
    use HasChatomSpace;

    protected string $chatomEntity = 'reactions';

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
