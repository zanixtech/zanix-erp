<?php

namespace App\Frontend;

use Illuminate\Http\Request;

/**
 * The three parts of Zanix a React screen can belong to, each with its own
 * kind of user and sign-in (spec §3): the ERP on a company's subdomain, the
 * Zanix owner portal on the main domain, and the customer portal.
 */
enum Area: string
{
    case App = 'app';
    case Owner = 'owner';
    case Portal = 'portal';

    public static function of(Request $request): self
    {
        if ($request->is('portal', 'portal/*', 'next/portal', 'next/portal/*')) {
            return self::Portal;
        }

        $owner = 'next/'.config('zanix.owner_path');

        return $request->getHost() === config('zanix.domain') && $request->is($owner, $owner.'/*') ? self::Owner : self::App;
    }

    /** The auth guard its people sign in with. */
    public function guard(): string
    {
        return match ($this) {
            self::App => 'web',
            self::Owner => 'owner',
            self::Portal => 'portal',
        };
    }

    /** Where its React screens start. */
    public function base(): string
    {
        return match ($this) {
            self::App => '/next',
            self::Owner => '/next/'.config('zanix.owner_path'),
            self::Portal => '/next/portal',
        };
    }

    public function url(string $path = ''): string
    {
        return rtrim($this->base().'/'.ltrim($path, '/'), '/');
    }
}
