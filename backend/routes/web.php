<?php

use Illuminate\Support\Facades\Route;

// Single Cloudways application (ADR-057): the business web app lives under /app/, the admin web app under /admin/.
// The web server hands out real files (assets) itself; every other path under those prefixes is a client-side route and
// gets the app's index.html here, so it works on Nginx-only servers where .htaccess is ignored.
Route::redirect('/', '/app/');

// Public legal pages for the store listings (privacy policy URL and account deletion URL).
Route::view('/privacy', 'legal.privacy', ['updated' => '2026-12-12', 'email' => 'rafgoapp@gmail.com']);
Route::view('/delete-account', 'legal.delete-account', ['email' => 'rafgoapp@gmail.com']);

foreach (['app', 'admin'] as $spa) {
    Route::get("/{$spa}/{path?}", function () use ($spa) {
        $index = public_path("{$spa}/index.html");
        abort_unless(is_file($index), 404);

        return response()->file($index, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-cache',
            // The map tiles of the task form (ADR-074). Keep in step with infra/cloudways/spa.htaccess, which Nginx-only servers ignore.
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https://tile.openstreetmap.org; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'",
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(self), payment=()',
        ]);
    })->where('path', '^(?!assets/).*$');
}
