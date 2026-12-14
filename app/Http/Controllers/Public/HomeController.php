<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class HomeController
{
    public function index(Request $request, string $locale = 'tr'): Response
    {
        $loc = in_array(strtolower($locale), ['tr', 'en', 'ar'], true) ? strtolower($locale) : 'tr';
        app()->setLocale($loc);

        return Inertia::render('Home', [
            'locale' => $loc,
            'stats' => [
                'verses' => '6.236+',
                'hadiths' => '715.000+',
                'works' => '425+',
            ],
        ]);
    }
}
