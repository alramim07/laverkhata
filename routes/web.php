<?php

use Illuminate\Support\Facades\Route;

Route::get('/{any}', function () {
    $index = public_path('build/index.html');

    abort_unless(is_file($index), 503, 'Frontend build is missing. Run npm run build from frontend/.');

    // The shell must never be cached: it points at hashed build
    // assets, and a stale shell would keep clients on old code
    // (including old security fixes) after an update.
    return response(
        file_get_contents($index),
        200,
        [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ],
    );
})->where('any', '.*');