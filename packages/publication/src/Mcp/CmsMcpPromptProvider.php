<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Mcp;

use FlexCMS\Tools\Contracts\McpPromptProvider;

/**
 * Provides reusable MCP Prompts guiding AI agents through schema-safe page authoring
 * and SEO/redirect auditing on FlexCMS.
 */
final readonly class CmsMcpPromptProvider implements McpPromptProvider
{
    public function listPrompts(): array
    {
        return [
            [
                'name' => 'create-landing-page',
                'description' => 'Drafts a schema-valid FlexCMS landing page using registered blocks and requests human release approval.',
                'arguments' => [
                    ['name' => 'topic', 'description' => 'Subject or campaign goal of the landing page', 'required' => true],
                    ['name' => 'locale', 'description' => 'Target locale (e.g. en, ru)', 'required' => false],
                ],
            ],
            [
                'name' => 'audit-site-seo',
                'description' => 'Runs a read-only SEO and redirect chain audit on the active site and proposes concrete remediations.',
                'arguments' => [
                    ['name' => 'locale', 'description' => 'Optional locale filter', 'required' => false],
                ],
            ],
        ];
    }

    public function getPrompt(string $name, array $arguments = []): ?array
    {
        return match ($name) {
            'create-landing-page' => [
                'description' => 'Draft a schema-compliant landing page and submit it for human approval.',
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        'type' => 'text',
                        'text' => sprintf(
                            "Inspect `flexcms://schema/blocks` and `flexcms://schema/blueprints` first. Then create a draft page for topic '%s' (locale: '%s') using `cms.page.create_draft` and `cms.page.save_draft` with strictly valid block schemas. Never publish directly; invoke `cms.release.request_approval` to return an admin approval link.",
                            $arguments['topic'] ?? 'Product Launch',
                            $arguments['locale'] ?? 'en',
                        ),
                    ],
                ]],
            ],
            'audit-site-seo' => [
                'description' => 'Inspect active routes and run `cms.seo.audit` to report issues and propose fixes.',
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        'type' => 'text',
                        'text' => sprintf(
                            "Read `flexcms://site/routes` and execute `cms.seo.audit` (locale filter: '%s'). Summarize all missing titles, duplicate titles, missing descriptions, and redirect chains, then suggest safe draft patches or redirect updates.",
                            $arguments['locale'] ?? 'all',
                        ),
                    ],
                ]],
            ],
            default => null,
        };
    }
}
