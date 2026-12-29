<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Retention\Contracts\RetentionPruner;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
#[Internal]
final readonly class DiagnosticsCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{rebuilders: list<class-string>, healthChecks: list<class-string>, pruners: list<class-string>, purgeMembers: list<class-string>}
     */
    public function compile(array $enabled): array
    {
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['rebuilders'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'rebuilders', $class, ProjectionRebuilder::class);
            }

            foreach ($declarations['healthChecks'] ?? [] as $class) {
                $contract = match (true) {
                    is_a($class, PackmanHealthCheck::class, true) => PackmanHealthCheck::class,
                    is_a($class, DoctorCheck::class, true) => DoctorCheck::class,
                    default => HealthCheck::class,
                };
                $this->checks->checkClass($id, $node, 'healthChecks', $class, $contract);
            }

            foreach ($declarations['pruners'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'pruners', $class, RetentionPruner::class);
            }

            foreach ($declarations['purgeMembers'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'purgeMembers', $class, MessagePurgeMember::class);
            }
        }

        $rebuilders = [];
        $healthChecks = [];
        $pruners = [];
        $purgeMembers = [];

        foreach ($enabled as $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['rebuilders'] ?? [] as $value) {
                if (in_array($value, $rebuilders, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $rebuilders[] = $value;
                }
            }

            foreach ($declarations['healthChecks'] ?? [] as $value) {
                if (in_array($value, $healthChecks, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $healthChecks[] = $value;
                }
            }

            foreach ($declarations['pruners'] ?? [] as $value) {
                if (in_array($value, $pruners, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $pruners[] = $value;
                }
            }

            foreach ($declarations['purgeMembers'] ?? [] as $value) {
                if (in_array($value, $purgeMembers, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $purgeMembers[] = $value;
                }
            }
        }

        return [
            'rebuilders' => $rebuilders,
            'healthChecks' => $healthChecks,
            'pruners' => $pruners,
            'purgeMembers' => $purgeMembers,
        ];
    }
}
