<?php

declare(strict_types=1);

namespace Flex\Dam\Enums;

enum ImageDriver: string
{
    case Gd = 'gd';
    case Vips = 'vips';
    case Imgproxy = 'imgproxy';
}
