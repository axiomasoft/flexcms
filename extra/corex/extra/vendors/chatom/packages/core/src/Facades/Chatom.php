<?php

declare(strict_types=1);

namespace Chatom\Facades;

use Chatom\Channels\Contracts\Channels;
use Chatom\Documents\Contracts\Documents;
use Chatom\Members\Contracts\Members;
use Chatom\Mentions\Contracts\Mentions;
use Chatom\Messages\Contracts\Messages;
use Chatom\Pins\Contracts\Pins;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Spaces\Contracts\Spaces;
use Illuminate\Support\Facades\Facade;
use Packman\Attributes\Api;

/**
 * @method static Spaces spaces()
 * @method static Channels channels()
 * @method static Members members()
 * @method static Messages messages()
 * @method static Reactions reactions()
 * @method static Pins pins()
 * @method static Mentions mentions()
 * @method static ReadState readState()
 * @method static Documents documents()
 * @method static Realtime realtime()
 *
 * @see \Chatom\Chatom
 */
#[Api(since: '1.0')]
final class Chatom extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'chatom';
    }
}
