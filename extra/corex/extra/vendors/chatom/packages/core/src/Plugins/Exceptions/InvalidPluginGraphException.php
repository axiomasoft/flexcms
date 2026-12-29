<?php

declare(strict_types=1);

namespace Chatom\Plugins\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Errors\Internal\CompileErrorMessage;
use Packman\Attributes\Api;

/**
 * The registered plugins do not form a valid graph. Thrown at boot (or chatom:optimize) with every problem at once,
 * sorted; each problem starts with its code and names the plugin ids involved, e.g.
 * "PLUGIN_REQUIRES_DISABLED acme.b → acme.a".
 */
#[Api(since: '1.0')]
final class InvalidPluginGraphException extends ChatomException
{
    /** @var list<string> */
    private array $problems = [];

    /** @param  non-empty-list<string>  $problems */
    public static function fromProblems(array $problems): self
    {
        $problems = array_values(array_unique($problems));
        sort($problems, SORT_STRING);
        $exception = new self(
            ErrorCode::InvalidPluginGraph->value,
            ErrorCode::InvalidPluginGraph->category(),
            CompileErrorMessage::format(
                'Invalid chatom plugin graph',
                $problems,
                'Each line starts with a code (see the docs tables); disable a broken plugin with `chatom.plugins.disabled` until it is fixed.',
                'invalid-plugin-graph',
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

    /**
     * The codes of all problems, e.g. ['PLUGIN_CYCLE', 'PLUGIN_RESERVED_ID'].
     *
     * @return list<string>
     */
    public function codes(): array
    {
        $codes = array_map(static fn (string $problem): string => explode(' ', $problem, 2)[0], $this->problems);

        return array_values(array_unique($codes));
    }
}
