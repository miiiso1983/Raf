<?php

use Illuminate\Support\Facades\Route;

// Single Cloudways application (ADR-057): the business web app lives under /app/, the admin web app under /admin/.
Route::redirect('/', '/app/');
