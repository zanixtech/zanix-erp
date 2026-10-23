<?php

namespace App\Filament;

use Filament\Support\Contracts\LoadingIndicator;
use Illuminate\View\ComponentAttributeBag;

/**
 * Replaces Filament's default spinner (buttons, tables, fields) with the
 * Zanix loader kit's button spinner (spec §4.14).
 */
class ZanixLoadingIndicator implements LoadingIndicator
{
    public function toHtml(ComponentAttributeBag $attributes): string
    {
        $attributes = $attributes->class(['zx-btn-spin'])->merge([
            'viewBox' => '0 0 100 100',
            'aria-hidden' => 'true',
            'focusable' => 'false',
        ]);

        return '<svg '.$attributes->toHtml().'>'
            .'<circle class="zx-b-ring" cx="50" cy="50" r="44"/>'
            .'<line class="zx-b-arm" x1="33.03" y1="33.03" x2="70.5" y2="70.5"/>'
            .'<line class="zx-b-arm" x1="79.7" y1="20.3" x2="25.25" y2="74.75"/>'
            .'<circle class="zx-b-node zx-b-n1" cx="33.03" cy="33.03" r="9"/>'
            .'<circle class="zx-b-node zx-b-n2" cx="79.7" cy="20.3" r="9"/>'
            .'<circle class="zx-b-node zx-b-n3" cx="70.5" cy="70.5" r="9"/>'
            .'<circle class="zx-b-node zx-b-n4" cx="25.25" cy="74.75" r="9"/>'
            .'<circle class="zx-b-core" cx="50" cy="50" r="13"/>'
            .'</svg>';
    }
}
