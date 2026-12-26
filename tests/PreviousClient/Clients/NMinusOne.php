<?php

declare(strict_types=1);

namespace Tests\PreviousClient\Clients;

use UnexpectedValueException;

/**
 * Independent N-1 v1 JSON client preserved separately from PageMapper (C6/J5/T13).
 * Knows only core.text-media, studio.pickup-points, and store.offer-grid (schemaVersion 1).
 * Ignores unknown variants and additive fields; requires safe canonical fallback for required unknown blocks.
 */
final class NMinusOne
{
    /**
     * @param  array<string, mixed>  $page
     * @param  list<string>  $requiredInstances
     * @param  list<string>  $allowedTargets
     * @return list<array<string, string|bool>>
     */
    public function read(array $page, array $requiredInstances = [], array $allowedTargets = ['/delivery']): array
    {
        $cards = [];
        foreach (($page['blocks'] ?? []) as $block) {
            $type = $block['type'] ?? '';
            $known = in_array($type, ['core.text-media', 'studio.pickup-points', 'store.offer-grid'], true);
            if (! $known || ($block['status'] ?? null) !== 'ok' || ($block['schemaVersion'] ?? null) !== 1) {
                if (in_array($block['instance'] ?? null, $requiredInstances, true)) {
                    $href = $block['fallback']['href'] ?? null;
                    if (! is_string($href) || ! in_array($href, $allowedTargets, true)) {
                        throw new UnexpectedValueException('missing_action_fallback');
                    }
                    $cards[] = ['kind' => 'link', 'href' => $href];
                }

                continue;
            }

            $data = $block['data'] ?? [];
            if ($type === 'core.text-media') {
                $cards[] = [
                    'kind' => 'text',
                    'heading' => (string) ($data['heading'] ?? ''),
                    'text' => (string) ($data['text'] ?? ''),
                ];

                continue;
            }

            foreach (($data['refs'] ?? []) as $ref) {
                $row = $page['entities'][$ref] ?? throw new UnexpectedValueException('unresolved_reference');
                if ($type === 'studio.pickup-points') {
                    if ($ref !== 'point:'.($row['id'] ?? '')) {
                        throw new UnexpectedValueException('wrong_point');
                    }
                    $cards[] = [
                        'kind' => 'point',
                        'title' => (string) $row['title'],
                        'address' => (string) $row['address'],
                    ];

                    continue;
                }

                $money = $row['price'] ?? [];
                if (
                    $ref !== 'offer:'.($row['variantId'] ?? '')
                    || ! is_string($money['minor'] ?? null)
                    || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $money['minor']) !== 1
                    || ($money['currency'] ?? null) !== 'RUB'
                    || ! is_bool($row['available'] ?? null)
                ) {
                    throw new UnexpectedValueException('invalid_offer');
                }
                $cards[] = [
                    'kind' => 'offer',
                    'variantId' => (string) $row['variantId'],
                    'title' => (string) $row['title'],
                    'minor' => $money['minor'],
                    'currency' => $money['currency'],
                    'available' => $row['available'],
                ];
            }
        }

        return $cards;
    }
}
