<?php

declare(strict_types=1);

namespace Flex\Kernel\Runtime;

/**
 * Identifies the active PHP execution runtime so worker lifecycle management
 * can adapt cleanly across PHP-FPM, Octane, FrankenPHP, RoadRunner, Swoole, and CLI.
 */
enum WorkerRuntimeKind: string
{
    case Fpm = 'fpm';
    case Octane = 'octane';
    case FrankenPhp = 'frankenphp';
    case RoadRunner = 'roadrunner';
    case Swoole = 'swoole';
    case Cli = 'cli';
    case Unknown = 'unknown';

    public function isLongRunning(): bool
    {
        return match ($this) {
            self::Octane, self::FrankenPhp, self::RoadRunner, self::Swoole => true,
            self::Fpm, self::Cli, self::Unknown => false,
        };
    }

    public static function detect(?bool $isOctaneBound = null): self
    {
        $octaneEnv = getenv('LARAVEL_OCTANE');
        if (extension_loaded('swoole') && PHP_SAPI === 'cli' && $octaneEnv !== false) {
            return self::Swoole;
        }

        if ($isOctaneBound === true || $octaneEnv !== false) {
            return self::Octane;
        }

        if (function_exists('frankenphp_handle_request') || getenv('FRANKENPHP_WORKER') !== false) {
            return self::FrankenPhp;
        }

        if (getenv('RR_MODE') !== false) {
            return self::RoadRunner;
        }

        if (PHP_SAPI === 'fpm-fcgi') {
            return self::Fpm;
        }

        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return self::Cli;
        }

        return self::Unknown;
    }
}
