<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Tanpa cookie XSRF-TOKEN. Cookie berlaku untuk semua port di satu nama host, jadi cookie ini
 * bisa menimpa milik aplikasi Laravel lain di server yang sama. Panel memakai token di halaman.
 */
class Csrf extends PreventRequestForgery
{
    protected $addHttpCookie = false;
}
