<?php

declare(strict_types=1);

namespace FlexCMS\Render\Internal;

use Dom\HTMLDocument;
use DomainException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PhpToken;

/**
 * Enforces Blade template purity (no PHP execution, container/Eloquent access, includes, or panel JS)
 * and single DOM root ownership on templates and rendered HTML.
 */
final class TemplateGuard
{
    /** @var array<string, string> */
    private const array RAW_FORBIDDEN_PATTERNS = [
        '/<\?(?:php|=)/i' => 'php_tag',
    ];

    /** @var array<string, string> */
    private const array FORBIDDEN_PATTERNS = [
        '/@php\b/i' => 'blade_php_directive',
        '/@inject\b/i' => 'blade_inject_directive',
        '/@include(?:If|When|Unless|First)?\b/i' => 'blade_include_forbidden',
        '/@each\b/i' => 'blade_each_forbidden',
        '/@livewire\b/i' => 'livewire_directive',
        '/\bwire:[a-z0-9_.-]+/i' => 'livewire_attribute',
        '/\b(?:app|resolve)\s*\(/i' => 'container_lookup',
        '/\b(?:Illuminate\\\\|Eloquent\b|DB::)/' => 'framework_or_db_call',
        '/<script\b/i' => 'inline_script_forbidden',
    ];

    public static function stripBladeComments(string $source): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }

    public static function stripAllComments(string $source): string
    {
        $withoutBlade = self::stripBladeComments($source);

        return (string) preg_replace('/<!--.*?-->/s', '', $withoutBlade);
    }

    public static function assertSafeTemplate(string $source, string $templatePath): void
    {
        foreach (self::RAW_FORBIDDEN_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $source) === 1) {
                throw new DomainException("forbidden_template_construct:{$reason}:{$templatePath}");
            }
        }

        $stripped = self::stripBladeComments($source);
        foreach (self::FORBIDDEN_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $stripped) === 1) {
                throw new DomainException("forbidden_template_construct:{$reason}:{$templatePath}");
            }
        }

        $doc = self::parseHtmlFragment($stripped);
        $widgetElements = $doc->querySelectorAll('[data-widget-root]');
        if (count($widgetElements) > 1) {
            throw new DomainException("second_dom_owner:{$templatePath}");
        }
    }

    /**
     * Checks rendered HTML of a page for panel JS markers or duplicate interactive DOM root owners.
     */
    public static function assertSingleDomOwnerInHtml(string $html): void
    {
        $doc = self::parseHtmlFragment($html);

        if (count($doc->querySelectorAll('script')) > 0) {
            throw new DomainException('second_dom_owner:panel_or_script_marker');
        }

        $seen = [];
        foreach ($doc->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->name);
                if (str_starts_with($name, 'wire:')) {
                    throw new DomainException('second_dom_owner:panel_or_script_marker');
                }
                if ($name === 'data-widget-root') {
                    $rootId = trim($attribute->value);
                    $key = $rootId === '' ? '__empty__' : $rootId;
                    if (isset($seen[$key])) {
                        throw new DomainException("second_dom_owner:{$key}");
                    }
                    $seen[$key] = true;
                }
            }
        }

        // Defense in depth for raw markers that could appear outside valid element parsing.
        if (preg_match('/\bwire:id\b|<script\b/i', $html) === 1) {
            throw new DomainException('second_dom_owner:panel_or_script_marker');
        }
    }

    /**
     * Checks whether a template accesses all required slots on the contract variables in active (non-comment) Blade expressions.
     *
     * @param  list<string>  $requiredSlots
     * @param  list<string>  $contractVariables  Variable names (without leading '$') owning the required slots
     * @return list<string> Missing slot names
     */
    public static function missingRequiredSlots(string $source, array $requiredSlots, array $contractVariables = ['view']): array
    {
        if ($requiredSlots === []) {
            return [];
        }

        $used = array_flip(self::extractPropertiesForVariables($source, $contractVariables));
        $missing = [];
        foreach ($requiredSlots as $slot) {
            if (! isset($used[$slot])) {
                $missing[] = $slot;
            }
        }

        return $missing;
    }

    /**
     * Extracts object property names accessed in active (non-comment) Blade expressions.
     *
     * @return list<string>
     */
    public static function extractAccessedProperties(string $source): array
    {
        $clean = self::stripAllComments($source);
        $compiler = new BladeCompiler(new Filesystem, sys_get_temp_dir());
        $compiledPhp = $compiler->compileString($clean);

        return self::extractPropertyTokens($compiledPhp);
    }

    /**
     * Extracts property names accessed on specific variable names (e.g., $point, $view) in active Blade expressions.
     *
     * @param  list<string>  $variableNames  Without leading '$'
     * @return list<string>
     */
    public static function extractPropertiesForVariables(string $source, array $variableNames): array
    {
        $clean = self::stripAllComments($source);
        $compiler = new BladeCompiler(new Filesystem, sys_get_temp_dir());
        $compiledPhp = $compiler->compileString($clean);
        $targets = array_flip($variableNames);

        return self::extractPropertyTokens($compiledPhp, $targets);
    }

    /**
     * @param  array<string, int>|null  $targetVariables
     * @return list<string>
     */
    private static function extractPropertyTokens(string $compiledPhp, ?array $targetVariables = null): array
    {
        $tokens = PhpToken::tokenize($compiledPhp);
        $count = count($tokens);
        $found = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->id !== T_VARIABLE) {
                continue;
            }
            $varName = ltrim($token->text, '$');
            if ($targetVariables !== null && ! isset($targetVariables[$varName])) {
                continue;
            }

            $j = $i + 1;
            while ($j < $count && $tokens[$j]->isIgnorable()) {
                $j++;
            }
            if ($j >= $count || ! in_array($tokens[$j]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }

            $k = $j + 1;
            while ($k < $count && $tokens[$k]->isIgnorable()) {
                $k++;
            }
            if ($k < $count && $tokens[$k]->id === T_STRING) {
                $found[$tokens[$k]->text] = true;
            }
        }

        return array_keys($found);
    }

    private static function parseHtmlFragment(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
    }
}
