<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminRole;
use App\Http\Controllers\Controller;
use App\Support\AdminText;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the admin pages have in common: their texts, which no other page gets, and what the last button did.
 */
abstract class AdminController extends Controller
{
    /**
     * @param  array<string, mixed>  $props
     */
    protected function page(string $name, array $props): Response
    {
        return Inertia::render("admin/{$name}", [
            ...$props,
            'adminMessages' => Inertia::once(fn (): array => AdminText::all(app()->getLocale()))->as('adminMessages.'.app()->getLocale()),
            // Whether to offer what only a full admin may do.
            'isFull' => request()->user()->admin_role === AdminRole::Full,
            // What the last press of a button did.
            'notice' => session('notice'),
            'problem' => session('problem'),
            // The part of the page it belongs to, or null for the page as a whole.
            'about' => session('about'),
        ]);
    }
}
