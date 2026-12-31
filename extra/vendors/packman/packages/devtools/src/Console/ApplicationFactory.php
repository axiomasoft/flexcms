<?php

declare(strict_types=1);

namespace Packman\DevTools\Console;

use Composer\InstalledVersions;
use Packman\Attributes\Api;
use Packman\DevTools\Commands\Contracts\ConfigSchemaCommand;
use Packman\DevTools\Commands\Contracts\ErrorCodesCommand;
use Packman\DevTools\Commands\Contracts\PhpApiCommand;
use Packman\DevTools\Commands\Distribution\SplitCommand;
use Packman\DevTools\Commands\Gates\GateRunnerCommand;
use Packman\DevTools\Commands\Make\MakeCommand;
use Packman\DevTools\Commands\Sync\AiSyncCommand;
use Packman\DevTools\Gates\Runner\GateRunner;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;

/** Wires the Symfony Console Application for the bin/packman engineering CLI. */
#[Api(since: '1.0')]
final class ApplicationFactory
{
    /** @param  list<Command>  $extraCommands */
    public static function create(?string $rootPath = null, array $extraCommands = [], ?GateRunner $gateRunner = null): Application
    {
        $resolvedRoot = $rootPath ?? self::detectRootPath();
        $version = InstalledVersions::isInstalled('axiomasoft/packman-devtools')
            ? InstalledVersions::getPrettyVersion('axiomasoft/packman-devtools')
            : null;
        $application = new Application('Packman DevTools', $version ?? 'UNKNOWN');

        $application->addCommands([
            new GateRunnerCommand($resolvedRoot, $gateRunner),
            new PhpApiCommand($resolvedRoot),
            new ErrorCodesCommand($resolvedRoot),
            new ConfigSchemaCommand($resolvedRoot),
            new MakeCommand($resolvedRoot),
            new SplitCommand($resolvedRoot),
            new AiSyncCommand($resolvedRoot),
            ...$extraCommands,
        ]);

        return $application;
    }

    public static function detectRootPath(): string
    {
        $cwd = getcwd();

        if (is_string($cwd) && (is_file($cwd.'/packman.json') || is_file($cwd.'/composer.json'))) {
            return $cwd;
        }

        return dirname(__DIR__, 4);
    }
}
