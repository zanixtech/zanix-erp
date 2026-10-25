<?php

namespace App\Http\Controllers;

use App\LearningHub\LearningHub;
use App\Models\Language;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The Learning Hub on the public website (spec §9.2): the same pages as inside Zanix, in any enabled language. */
class LearnController
{
    public function __invoke(Request $request, LearningHub $hub, ?string $page = null): View
    {
        $locale = Language::isEnabled($request->query('lang')) ? $request->query('lang') : 'en';
        app()->setLocale($locale);
        $page ??= array_key_first($hub->english());
        $content = $hub->page($page, $locale);
        abort_unless($content, 404);

        return view('learn', ['page' => $content, 'contents' => $hub->index($locale), 'locale' => $locale, 'languages' => Language::enabled()->pluck('native_name', 'code')->all()]);
    }
}
