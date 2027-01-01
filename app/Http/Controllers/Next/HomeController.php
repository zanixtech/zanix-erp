<?php

namespace App\Http\Controllers\Next;

use App\Dashboard\CashForecast;
use App\Dashboard\DashboardWidgets;
use App\Dashboard\HomeFigures;
use App\Desktop\DesktopLinks;
use App\Documents\DocumentUrls;
use App\Frontend\ReactUrl;
use App\Frontend\Sidebar;
use App\Models\User;
use App\Navigation\GlobalSearch;
use App\Navigation\SidebarLayout;
use App\Notices\Notice;
use App\Permissions\PermissionType;
use App\Setup\SetupWizard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The home page (spec §4.13) and All apps (the Desktop) on the React
 * screens. Both are arranged by each person for themselves only.
 */
final class HomeController
{
    public function home(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);
        // A new customer's administrator is sent to the setup wizard first (spec §5.1).
        if ($user->is_admin && SetupWizard::pending()) {
            return redirect()->to(ReactUrl::to('setup'));
        }
        $widgets = new DashboardWidgets($user);
        $figures = new HomeFigures($user);
        $make = ['payment_entry' => __('Record payment'), 'purchase_invoice' => __('New purchase'), 'sales_invoice' => __('New invoice')];

        return Inertia::render('Home', [
            'today' => now()->locale(app()->getLocale())->translatedFormat('l, j F'),
            // The last is the main one.
            'actions' => collect($make)->filter(fn (string $label, string $doctype) => $figures->can($doctype, PermissionType::Create))
                ->map(fn (string $label, string $doctype) => ['label' => $label, 'url' => DocumentUrls::create($doctype)])->values()->all(),
            'widgets' => $widgets->visible(),
            'arrangement' => $widgets->arrangement(),
        ]);
    }

    /** "Customise home and menu": which cards show and their order, and the sidebar's modules in this user's order. */
    public function arrange(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        (new DashboardWidgets($user))->save(array_values((array) $request->input('widgets', [])));
        if ($request->has('modules')) {
            $keys = array_values(array_intersect(array_filter((array) $request->input('modules'), 'is_string'), array_keys(SidebarLayout::MODULES)));
            $user->forceFill(['sidebar' => ['order' => $keys]])->save();
        }
        Notice::success(__('Home and menu saved.'))->send();

        return back();
    }

    public function resetDashboard(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        (new DashboardWidgets($user))->reset();
        $user->forceFill(['sidebar' => null])->save();
        Notice::success(__('Home and menu are back to the standard.'))->send();

        return back();
    }

    /** "See every payment": what the cash forecast counts, asked for when it is opened. */
    public function forecast(Request $request): JsonResponse
    {
        $figures = new HomeFigures($this->user($request));
        $forecast = new CashForecast($figures);
        abort_unless($forecast->canSee(), 403);

        return response()->json(array_map(fn (array $e) => ['date' => HomeFigures::day($e['day']), 'party' => $e['party'], 'name' => $e['name'],
            'url' => $figures->can($e['doctype']) ? DocumentUrls::edit($e['doctype'], $e['id']) : null, 'in' => ! str_starts_with($e['amount'], '-'), 'amount' => $figures->amount($e['amount'])], $forecast->entries()));
    }

    /** "Your safe level": the least the company wants in cash and bank; empty removes it. */
    public function safeLevel(Request $request): RedirectResponse
    {
        $forecast = new CashForecast(new HomeFigures($this->user($request)));
        abort_unless($forecast->canSetSafeLevel(), 403);
        $amount = $request->validate(['amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999999', 'decimal:0,3']])['amount'] ?? null;
        $forecast->setSafeLevel($amount === null ? null : (string) $amount);
        Notice::success(__('Safe level saved.'))->send();

        return back();
    }

    /** The search box on top of every screen. */
    public function search(Request $request): JsonResponse
    {
        return response()->json(app(GlobalSearch::class, ['user' => $this->user($request)])->find((string) $request->query('q')));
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
        Notice::success(__('All apps saved.'))->send();

        return back();
    }

    public function resetDesktop(Request $request): RedirectResponse
    {
        $this->user($request)->forceFill(['desktop' => null])->save();
        Notice::success(__('All apps is back to the standard.'))->send();

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
