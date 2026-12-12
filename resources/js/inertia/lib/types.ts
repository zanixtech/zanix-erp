/** What the server shares with every React screen (App\Http\Middleware\HandleInertiaRequests). */
export type SidebarItem = { label: string; url: string; icon: string | null; active: boolean };
export type SidebarGroup = { key: string; label: string; icon: string | null; items: SidebarItem[] };

export type SharedProps = {
    app: { name: string; company: string | null; version: string | null; classicUrl: string };
    locale: { code: string; dir: 'ltr' | 'rtl'; languages: { code: string; name: string }[] };
    auth: { user: { name: string; email: string; isAdmin: boolean } | null };
    sidebar: SidebarGroup[];
    strings: Record<string, string>;
    errors: Record<string, string>;
};
