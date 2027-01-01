<?php

declare(strict_types=1);

namespace Flex\Render\Console;

use DomainException;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\RenderOptions;
use Flex\Render\Data\ThemeplyOptions;
use Flex\Render\Release\BlockReleases;
use Flex\Render\Release\BlockSources;
use Illuminate\Console\Command;

/** Builds the block release that the editor, publication and public rendering run on. Needs no database. */
final class CompileBlocksCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:blocks:compile {release : Id of the new release} {--json : Emit a machine-readable result}';

    #[\Override]
    protected $description = 'Compile module blocks, themes and studio overrides into a new active block release.';

    public function handle(
        BlockReleases $releases,
        CompileBlocks $compiler,
        ModuleDiscoverer $modules,
        RenderOptions $render,
        ThemeplyOptions $themeply,
    ): int {
        try {
            $registry = $releases->compile(
                compiler: $compiler,
                sources: BlockSources::discover($modules->discover(), $this->laravel->basePath('studio'), $render->themesPath, $render->themes),
                releaseId: $this->argument('release'),
                profile: $render->profile,
                themeply: $themeply,
            );
        } catch (DomainException $error) {
            return $this->finish(['ok' => false, 'error' => $error->getMessage()], 'Block release was not built: '.$error->getMessage());
        }

        return $this->finish(
            ['ok' => true, 'release' => $registry->releaseId, 'checksum' => $registry->checksum, 'blocks' => array_keys($registry->blocks), 'themes' => array_keys($registry->themes)],
            sprintf('Block release %s is active: %d block(s), %d theme(s).', $registry->releaseId, count($registry->blocks), count($registry->themes)),
        );
    }

    /** @param array{ok: bool, ...<string, mixed>} $result */
    private function finish(array $result, string $message): int
    {
        if ($this->option('json') === true) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } elseif ($result['ok']) {
            $this->info($message);
        } else {
            $this->error($message);
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
