<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateChannelType implements Stage
{
    public function __construct(
        private SpaceRegistry $spaces,
        private ChannelTypeRegistry $types,
    ) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof CreateChannelInput);

        if (! $this->types->has($input->type)) {
            throw InvalidChannelTypeException::forMessage("Unknown channel type [{$input->type}].");
        }

        $space = $this->spaces->get($context->space()->value);
        $allowed = $space->allowedChannelTypes();

        if ($allowed !== null && ! in_array($input->type, $allowed, true)) {
            throw InvalidChannelTypeException::forMessage("Channel type [{$input->type}] is not allowed on space [{$space->getId()}].");
        }
    }
}
