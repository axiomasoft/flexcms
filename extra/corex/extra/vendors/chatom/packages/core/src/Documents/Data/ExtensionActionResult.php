<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ExtensionActionResult
{
    /** @var array<string, mixed> */
    public array $responseState;

    /** @var array<string, mixed> */
    public array $sharedData;

    /** @var array<string, mixed>|null */
    public ?array $viewerState;

    /**
     * @param  array<string, mixed>  $responseState
     * @param  array<string, mixed>  $sharedData
     * @param  array<string, mixed>|null  $viewerState
     */
    public function __construct(public bool $changed, array $responseState, array $sharedData, ?array $viewerState)
    {
        $this->responseState = ImmutableJson::object($responseState);
        $this->sharedData = ImmutableJson::object($sharedData);
        $this->viewerState = $viewerState === null ? null : ImmutableJson::object($viewerState);
    }
}
