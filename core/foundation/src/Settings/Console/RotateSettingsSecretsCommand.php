<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Console;

use FlexCMS\Foundation\Settings\CascadeSettingsStore;
use FlexCMS\Foundation\Settings\SettingsSecretCipher;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Re-encrypts `sys_settings` XChaCha20-Poly1305 secret envelopes to a target key ID (ADR-006).
 */
final class RotateSettingsSecretsCommand extends Command
{
    protected $signature = 'flex:settings:rotate-secrets {--to-kid= : Target key id in keyring} {--dry-run : Report eligible rows without updating} {--json : Emit JSON report}';

    protected $description = 'Rotate XChaCha20-Poly1305 encrypted envelopes in sys_settings to a new key ID.';

    public function handle(DatabaseManager $db, SettingsSecretCipher $cipher): int
    {
        $toKidOption = $this->option('to-kid');
        $toKid = is_string($toKidOption) && $toKidOption !== '' ? $toKidOption : $cipher->activeKid();
        $dryRun = $this->option('dry-run') === true;

        $store = new CascadeSettingsStore($db->connection(), cipher: $cipher);
        $report = $store->rotateSecrets($toKid, $dryRun);

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'ok' => true,
                'toKid' => $toKid,
                'dryRun' => $dryRun,
                ...$report,
            ], JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf(
                'Scanned %d secret settings; %s %d to kid [%s].',
                $report['scanned'],
                $dryRun ? 'would rotate' : 'rotated',
                $report['rotated'],
                $toKid,
            ));
        }

        return self::SUCCESS;
    }
}
