<?php

declare(strict_types=1);

if (! function_exists('fakeId')) {
    function fakeId(string $label): string
    {
        return \Chatom\Testkit\fakeId($label);
    }
}
