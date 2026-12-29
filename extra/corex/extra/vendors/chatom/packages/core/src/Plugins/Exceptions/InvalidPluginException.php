<?php

declare(strict_types=1);

namespace Chatom\Plugins\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Errors\Internal\CompileErrorMessage;
use Packman\Attributes\Api;

/**
 * One plugin is malformed: not a Plugin class, a constructor with required arguments, or an invalid manifest.
 * Every problem line starts with its code, e.g. "PLUGIN_INVALID_ID [Acme] must be ...".
 */
#[Api(since: '1.0')]
final class InvalidPluginException extends ChatomException
{
    /** @var list<string> */
    private array $problems = [];

    public static function notAPlugin(string $class): self
    {
        return self::fromProblems(["PLUGIN_NOT_A_PLUGIN [{$class}] does not implement Packman\\Plugins\\Contracts\\Registry\\ExtensionPlugin"]);
    }

    public static function constructor(string $class): self
    {
        return self::fromProblems(["PLUGIN_CONSTRUCTOR [{$class}] must be instantiable without constructor arguments"]);
    }

    /** @param  non-empty-list<string>  $problems */
    public static function fromProblems(array $problems): self
    {
        $problems = array_values(array_unique($problems));
        sort($problems, SORT_STRING);
        $exception = new self(
            ErrorCode::InvalidPlugin->value,
            ErrorCode::InvalidPlugin->category(),
            CompileErrorMessage::format(
                'Invalid chatom plugin',
                $problems,
                'Fix the plugin class named on each line, or disable it with `chatom.plugins.disabled`.',
                'invalid-plugin',
            ),
            ['problems' => count($problems)],
        );
        $exception->problems = $problems;

        return $exception;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
