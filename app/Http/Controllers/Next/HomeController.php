<?php

namespace App\Http\Controllers\Next;

use App\Dashboard\DashboardWidgets;
use App\Desktop\DesktopLinks;
use App\Filament\App\Pages\SetupPage;
use App\Frontend\Sidebar;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Notices\Notice;
use App\Setup\SetupWizard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The home page (the dashboard, spec §4.13) and the Desktop on the React
 * screens. Both are arranged by each person for themselves only.
 */
final class HomeController
{
    public function home(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);
        // A new customer's administrator is sent to the setup wizard first (spec §5.1).
        if ($user->is_admin && SetupWizard::pending()) {
            return redirect()->to(SetupPage::getUrl());
        }
        $widgets = new DashboardWidgets($user);

        return Inertia::render('Home', [
            'widgets' => $widgets->visible(),
            'arrangement' => $widgets->arrangement(),
        ]);
    }

    /** "Arrange": the order and which widgets show. */
    public function arrange(Request $request): RedirectResponse
    {
        (new DashboardWidgets($this->user($request)))->save(array_values((array) $request->input('widgets', [])));
        Notice::success(__('Dashboard saved.'))->send();

        return back();
    }

    public function resetDashboard(Request $request): RedirectResponse
    {
        (new DashboardWidgets($this->user($request)))->reset();
        Notice::success(__('Dashboard reset.'))->send();

        return back();
    }

    public function desktop(Request $request): Response
    {
        $links = new DesktopLinks($this->user($request));
        $choices = fn (array $options) => collect($options)->map(fn (array $o) => ['value' => $o['key'], 'label' => $o['label'], 'group' => $o['module']])->values()->all();

        return Inertia::render('Desktop', [
            'actions' => $links->actions(),
            'shortcuts' => array_map(fn (array $s) => ['icon' => Sidebar::icon($s['icon'])] + $s, $links->shortcuts()),
            'modules' => array_values(array_map(fn (array $m) => ['icon' => Sidebar::icon($m['icon'])] + $m, $links->modules())),
            'choices' => ['actions' => $choices($links->actionOptions()), 'shortcuts' => $choices($links->shortcutOptions())],
            'maxActions' => DesktopLinks::MAX_ACTIONS,
        ]);
    }

    /** "Customize": the user's quick actions and shortcuts, in order; only keys from the lists are kept. */
    public function saveDesktop(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $links = new DesktopLinks($user);
        $keep = fn (string $name, array $options) => array_values(array_unique(array_filter(
            array_values((array) $request->input($name, [])), fn ($key) => is_string($key) && isset($options[$key]))));

        $user->forceFill(['desktop' => [
            'actions' => array_slice($keep('actions', $links->actionOptions()), 0, DesktopLinks::MAX_ACTIONS),
            'shortcuts' => $keep('shortcuts', $links->shortcutOptions()),
        ]])->save();
        Notice::success(__('Desktop saved.'))->send();

        return back();
    }

    public function resetDesktop(Request $request): RedirectResponse
    {
        $this->user($request)->forceFill(['desktop' => null])->save();
        Notice::success(__('Desktop reset.'))->send();

        return back();
    }

    /** "Arrange sidebar": the modules in this user's order, most used at the top. */
    public function arrangeSidebar(Request $request): RedirectResponse
    {
        $keys = array_values(array_intersect(array_filter((array) $request->input('modules', []), 'is_string'), array_keys(SidebarLayout::MODULES)));
        $this->user($request)->forceFill(['sidebar' => ['order' => $keys]])->save();
        Notice::success(__('Sidebar saved.'))->send();

        return back();
    }

    public function resetSidebar(Request $request): RedirectResponse
    {
        $this->user($request)->forceFill(['sidebar' => null])->save();
        Notice::success(__('Sidebar reset.'))->send();

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
