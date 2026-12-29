<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Packman\Attributes\Internal;

/** SQL tokens preserve quoted values and identifiers; whitespace alone may vary. */
#[Internal]
final class SqlTokens
{
    /** @return list<string>|null */
    public static function read(string $sql): ?array
    {
        $tokens = [];
        $length = strlen($sql);
        for ($i = 0; $i < $length;) {
            if (strspn($sql[$i], " \t\n\r\v\f") === 1) {
                $i++;

                continue;
            }
            $quote = $sql[$i];

            if (in_array($quote, ["'", '"', '`'], true)) {
                $value = '';
                $closed = false;
                for ($i++; $i < $length; $i++) {
                    if ($sql[$i] === '\\') {
                        return null;
                    }

                    if ($sql[$i] !== $quote) {
                        $value .= $sql[$i];
                    } elseif (($sql[$i + 1] ?? '') === $quote) {
                        $value .= $quote;
                        $i++;
                    } else {
                        $i++;
                        $closed = true;

                        break;
                    }
                }

                if (! $closed) {
                    return null;
                }
                $tokens[] = ($quote === "'" ? 's:' : 'q:').$value;

                continue;
            }

            if (preg_match('/\G([A-Za-z_][A-Za-z0-9_$]*|[0-9]+|::|:=|>=|<=|<>|!=|\|\||[()\[\],.;=<>+*\/:%-])/A', $sql, $m, 0, $i) !== 1) {
                return null;
            }
            $value = $m[1];

            if (in_array($value, ['-', '/'], true) && ($sql[$i + 1] ?? '') === ($value === '-' ? '-' : '*')) {
                return null;
            }
            $tokens[] = preg_match('/^[0-9]+$/', $value) === 1 ? 'n:'.$value : (preg_match('/^[A-Za-z_]/', $value) === 1 ? 'w:'.strtolower($value) : $value);
            $i += strlen($value);
        }

        return $tokens;
    }

    public static function identifier(?string $token): ?string
    {
        if ($token === null || ! in_array(substr($token, 0, 2), ['w:', 'q:'], true)) {
            return null;
        }
        $name = substr($token, 2);

        return preg_match('/^[a-z_][a-z0-9_]*$/D', $name) === 1 ? $name : null;
    }
}
