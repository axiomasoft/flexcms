<?php

declare(strict_types=1);

if (getenv('DB_CONNECTION') === false) {
    putenv('DB_CONNECTION=pgsql');
    $_ENV['DB_CONNECTION'] = 'pgsql';
    $_SERVER['DB_CONNECTION'] = 'pgsql';
}

if (getenv('CHATOM_USER_MODEL') === false) {
    $model = 'Illuminate\\Foundation\\Auth\\User';
    putenv('CHATOM_USER_MODEL='.$model);
    $_ENV['CHATOM_USER_MODEL'] = $model;
    $_SERVER['CHATOM_USER_MODEL'] = $model;
}
