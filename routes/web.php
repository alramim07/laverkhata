<?php

use Illuminate\Support\Facades\Route;

Route::get('/{any}', function () {
    $index = public_path('build/index.html');

    abort_unless(is_file($index), 503, 'Frontend build is missing. Run npm run build from frontend/.');

    return response(
        file_get_contents($index),
        200,
        ['Content-Type' => 'text/html; charset=utf-8'],
    );
})->where('any', '.*');