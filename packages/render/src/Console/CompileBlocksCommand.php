<?php

declare(strict_types=1);

namespace Flex\Render\Console;

use DomainException;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Render\CompileBlocks;
use Flex\Render\Release\BlockReleases;
use Flex\Render\Release\BlockSources;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/** Builds the block release that the editor, publication and public rendering run on. Needs no database. */
final class CompileBlocksCommand extends Command
{
    protected $signature = 'flex:blocks:compile {release : Id of the new release} {--json : Emit a machine-readable result}';

    protected $description = 'Compile module blocks, themes and studio overrides into a new active block release.';

    public function handle(BlockReleases $releases, CompileBlocks $compiler, ModuleDiscoverer $modules): int
    {
        $themes = array_values(array_filter((array) Config::get('flex-render.themes', []), static fn (mixed $theme): bool => is_string($theme) && $theme !== ''));
        $path = Config::string('flex-render.themeply.path');

        try {
            $registry = $releases->compile(
                compiler: $compiler,
                sources: BlockSources::discover($modules->discover(), $this->laravel->basePath('studio'), Config::string('flex-render.themes_path'), $themes),
                releaseId: $this->argument('release'),
                profile: Config::string('flex-render.profile'),
                themeply: [
                    'packageJsonPath' => $path.'/package.json',
                    'distDir' => $path.'/dist',
                    'export' => Config::string('flex-render.themeply.export'),
                    'sourceSha256' => Config::string('flex-render.themeply.sha256'),
                    'commit' => Config::string('flex-render.themeply.commit'),
                    'lock' => Config::string('flex-render.themeply.lock'),
                    'variants' => Config::array('flex-render.themeply.accents'),
                ],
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
