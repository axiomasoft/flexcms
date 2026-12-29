<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

use stdClass;

/**
 * Adapts a public `PointList` DTO returned by `ListPickupPoints` into the view contract
 * expected by `studio.pickup-points` Blade templates (`default.blade.php` and `compact.blade.php`).
 */
final readonly class PointListViewAdapter
{
    public static function toBlockView(
        PointList $list,
        string $label = 'Пункты выдачи',
        string $emptyText = 'Пока нет доступных пунктов.',
    ): stdClass {
        $view = new stdClass;
        $view->label = $label;
        $view->emptyText = $emptyText;
        $view->revision = $list->revision;
        $view->items = array_map(static function (array $row): object {
            $point = new stdClass;
            $point->id = (string) ($row['id'] ?? '');
            $point->title = (string) ($row['title'] ?? '');
            $point->address = isset($row['address']) && is_string($row['address']) ? $row['address'] : '';
            if (isset($row['district']) && is_string($row['district']) && $row['district'] !== '') {
                $point->district = $row['district'];
            }
            if (isset($row['hoursText']) && is_string($row['hoursText'])) {
                $point->hoursText = $row['hoursText'];
            }
            $point->mode = (string) ($row['mode'] ?? 'standalone');
            $point->status = (string) ($row['status'] ?? 'informational');
            $point->canSelect = (bool) ($row['canSelect'] ?? false);
            if (isset($row['message']) && is_string($row['message']) && $row['message'] !== '') {
                $point->message = $row['message'];
            }

            return $point;
        }, $list->items);

        return $view;
    }
}
