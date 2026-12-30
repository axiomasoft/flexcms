<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use FlexCMS\Panels\Widgets\SafeWidgetBoundary;

/**
 * Base AdminKit widget with AzGuard authorization and Degraded Card fault isolation.
 */
abstract class FlexWidget extends SafeWidgetBoundary {}
