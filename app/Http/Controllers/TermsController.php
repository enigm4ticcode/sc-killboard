<?php

namespace App\Http\Controllers;

use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The terms of use, to read. AgreementController asks people whether they agree to them.
 */
class TermsController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('Terms', [
            // Long, so no other page gets them.
            'pageMessages' => Arr::prependKeysWith([...trans('terms', locale: 'en'), ...(array) trans('terms')], 'terms.'),
        ]);
    }
}
