<?php

namespace App\Http\Controllers\Next;

use App\Filament\App\Pages\HelpPage;
use App\LearningHub\LearningHub;
use App\Models\DocType;
use App\Models\Language;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A Learning Hub page inside Zanix (spec §9.2), opened by the help button on
 * any screen: in the user's language when the team has translated it, else in
 * English, with its video and which languages are done.
 */
final class HelpController
{
    public function show(LearningHub $hub, string $subdomain, string $page): Response
    {
        $content = $hub->page($page, app()->getLocale());
        abort_if($content === null, 404);

        $status = ['done' => __('translated'), 'outdated' => __('out of date'), 'missing' => __('not translated yet')];

        return Inertia::render('Help', [
            'page' => [
                'slug' => $content['slug'],
                'title' => $content['title'],
                'dir' => Language::directionOf($content['locale']),
                'note' => $content['note'],
                // Only YouTube (no-cookie) and Vimeo addresses get here: LearningHub::embed.
                'video' => $content['video'],
                // Our own Markdown, with HTML stripped when it was turned into HTML.
                'html' => $content['html'],
                'languages' => collect($content['statuses'])->map(fn (string $s, string $locale) => [
                    'name' => Language::enabled()->firstWhere('code', $locale)?->native_name ?? $locale,
                    'status' => $s,
                    'label' => $status[$s] ?? $s,
                ])->values()->all(),
            ],
            'contents' => collect($hub->index(app()->getLocale()))->map(fn (array $pages, string $module) => [
                'module' => DocType::moduleLabel($module === 'core' ? 'zanix' : $module),
                'pages' => array_map(fn (array $p) => [
                    'title' => $p['title'],
                    'url' => HelpPage::getUrl(['page' => $p['slug']], isAbsolute: false),
                    'current' => $p['slug'] === $content['slug'],
                ], $pages),
            ])->values()->all(),
        ]);
    }
}
