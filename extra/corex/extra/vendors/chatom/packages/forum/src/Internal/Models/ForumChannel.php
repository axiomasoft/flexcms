<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Packman\Attributes\Internal;

/**
 * Per-space channel model for the forum space.
 *
 * A thin CONCRETE subclass — never a runtime $table footgun: HasChatomSpace
 * resolves getTable() to the forum space's "channels" table (forum_channels) and
 * uses the space's id strategy, so queued jobs, broadcasts and Scout rehydrate to
 * the right table. The forum space binds this model to the 'channel' entity key so
 * the core channel repository instantiates it for forum_* rows.
 */
#[Internal]
final class ForumChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomEntity = 'channels';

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
