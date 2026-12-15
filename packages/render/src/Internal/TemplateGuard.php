<?php

declare(strict_types=1);

namespace FlexCMS\Render\Internal;

use DomainException;

/**
 * Enforces Blade template purity (no PHP execution, container/Eloquent access, or panel JS)
 * and single DOM root ownership on rendered block fragments.
 */
final class TemplateGuard
{
    /** @var list<string> */
    private const array FORBIDDEN_PATTERNS = [
        '/<\?(?:php|=)/i' => 'php_tag',
        '/@php\b/i' => 'blade_php_directive',
        '/@inject\b/i' => 'blade_inject_directive',
        '/@livewire\b/i' => 'livewire_directive',
        '/\bwire:[a-z0-9_.-]+/i' => 'livewire_attribute',
        '/\b(?:app|resolve)\s*\(/i' => 'container_lookup',
        '/\b(?:Illuminate\\\\|Eloquent\b|DB::)/' => 'framework_or_db_call',
        '/<script\b/i' => 'inline_script_forbidden',
    ];

    public static function assertSafeTemplate(string $source, string $templatePath): void
    {
        foreach (self::FORBIDDEN_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $source) === 1) {
                throw new DomainException("forbidden_template_construct:{$reason}:{$templatePath}");
            }
        }

        $widgetCount = preg_match_all('/\bdata-widget-root\b/i', $source);
        if ($widgetCount > 1) {
            throw new DomainException("second_dom_owner:{$templatePath}");
        }
    }

    /**
     * Checks rendered HTML of a page for panel JS markers or duplicate interactive DOM root owners.
     */
    public static function assertSingleDomOwnerInHtml(string $html): void
    {
        if (preg_match('/\bwire:id\b|<script\b/i', $html) === 1) {
            throw new DomainException('second_dom_owner:panel_or_script_marker');
        }

        if (preg_match_all('/\bdata-widget-root="([^"]+)"/i', $html, $matches) > 0) {
            $seen = [];
            foreach ($matches[1] as $rootId) {
                if (isset($seen[$rootId])) {
                    throw new DomainException("second_dom_owner:{$rootId}");
                }
                $seen[$rootId] = true;
            }
        }
    }

    /**
     * Checks whether a template declares all required placeholder tokens when a ViewContract requires them.
     *
     * @param list<string> $requiredSlots
     * @return list<string> Missing slot names
     */
    public static function missingRequiredSlots(string $source, array $requiredSlots): array
    {
        $missing = [];
        foreach ($requiredSlots as $slot) {
            if (!preg_match('/->' . preg_quote($slot, '/') . '\b/', $source)) {
                $missing[] = $slot;
            }
        }

        return $missing;
    }
}
