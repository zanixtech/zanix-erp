<?php

namespace App\Frontend;

/**
 * The words the React screens show themselves (buttons, menus, messages),
 * translated on the server like every other string (spec §4.3): written here
 * with __() so `zanix:translations:scan` and the translation editor see them,
 * and sent to the page in the user's language. The React side looks them up
 * by their English text with t(), which fills in :placeholders.
 *
 * Data the server already translates (sidebar labels, field labels, messages
 * from DocumentService) comes in the page's own props instead.
 */
final class UiStrings
{
    /** @return array<string, string> English => the user's language */
    public static function all(): array
    {
        return [
            'Loading' => __('Loading'),
            'Home' => __('Home'),
            'Menu' => __('Menu'),
            'Close menu' => __('Close menu'),
            'Close' => __('Close'),
            'Sign out' => __('Sign out'),
            'Language' => __('Language'),
            'Your profile' => __('Your profile'),
            'Help for this screen' => __('Help for this screen'),
            'Welcome, :name' => __('Welcome, :name'),
            'This is the new Zanix interface. It is being built screen by screen; until a screen is ready here, it opens in the current interface.' => __('This is the new Zanix interface. It is being built screen by screen; until a screen is ready here, it opens in the current interface.'),
            'Open the current interface' => __('Open the current interface'),
            'Your modules' => __('Your modules'),
            ':count screens' => __(':count screens'),
            'Choose…' => __('Choose…'),
            'Search…' => __('Search…'),
            'Clear' => __('Clear'),
            'No matches' => __('No matches'),
            'Filters' => __('Filters'),
            'Export CSV' => __('Export CSV'),
            'Download PDF' => __('Download PDF'),
            'Print language' => __('Print language'),
            'Download' => __('Download'),
            'Headings print in this language; account names print as they are in the chart.' => __('Headings print in this language; account names print as they are in the chart.'),
            'Open in the current interface' => __('Open in the current interface'),
            'Nothing to show for these filters.' => __('Nothing to show for these filters.'),
            'Amounts in :currency' => __('Amounts in :currency'),
            'Search :doctype' => __('Search :doctype'),
            'New :doctype' => __('New :doctype'),
            'Clear filters' => __('Clear filters'),
            'Nothing matches this search or these filters.' => __('Nothing matches this search or these filters.'),
            'No :doctype yet.' => __('No :doctype yet.'),
            'Yes' => __('Yes'),
            'No' => __('No'),
            'Pages' => __('Pages'),
            'Showing :first to :last of :total' => __('Showing :first to :last of :total'),
            'Per page' => __('Per page'),
            'Previous' => __('Previous'),
            'Next' => __('Next'),
            'Save' => __('Save'),
            'Save changes' => __('Save changes'),
            'Amended from :name' => __('Amended from :name'),
            'Some values need fixing. The fields are marked below.' => __('Some values need fixing. The fields are marked below.'),
            'Add row' => __('Add row'),
            'Move up' => __('Move up'),
            'Move down' => __('Move down'),
            'Remove row' => __('Remove row'),
            'Go back' => __('Go back'),
        ];
    }
}
