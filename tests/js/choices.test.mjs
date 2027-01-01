import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Choices, narrow } from '../../resources/js/inertia/lib/choices.ts';

/** The lists a form remembers (resources/js/inertia/lib/choices.ts). */
const options = (...labels) => labels.map((label, i) => ({ value: String(i + 1), label }));
const labels = (known) => known?.found.map((o) => o.label);

test('a search finds any part of the name, what starts with it first', () => {
    const all = options('CUST-0001: Azad Rent', 'CUST-0002: Rentals Co · Erbil', 'CUST-0003: Dana · Rental');
    assert.deepEqual(narrow(all, ' REN ').map((o) => o.value), ['2', '3', '1']);
    assert.equal(narrow(all, '').length, 3);
});

test('a loaded list is there at once, and asked for again once it is old', () => {
    let now = 0;
    const choices = new Choices(() => now);
    assert.equal(choices.known('customer', ''), null);
    choices.remember('customer', '', options('Azad', 'Dana'), false);
    assert.deepEqual([labels(choices.known('customer', '')), choices.known('customer', '').final], [['Azad', 'Dana'], true]);
    now = 11_000;
    assert.deepEqual([labels(choices.known('customer', '')), choices.known('customer', '').final], [['Azad', 'Dana'], false]);
    assert.equal(choices.known('another company', ''), null);
});

test('only a whole list answers a search without the server', () => {
    const choices = new Choices(() => 0);
    choices.remember('customer', '', options('Azad', 'Dana'), false);
    assert.deepEqual([labels(choices.known('customer', 'da')), choices.known('customer', 'da').final], [['Dana'], false], 'There may be more on the server');
    choices.remember('customer', 'da', options('Dana', 'Nadar'));
    assert.deepEqual([labels(choices.known('customer', 'DA')), choices.known('customer', 'da').final], [['Dana', 'Nadar'], true], 'The server\'s answer is remembered');

    choices.remember('warehouse', '', options('Main', 'Shop'), true);
    assert.deepEqual([labels(choices.known('warehouse', 'sh')), choices.known('warehouse', 'sh').final], [['Shop'], true]);
    assert.equal(choices.known('warehouse', 'new').final, false, 'Maybe added a moment ago');
    choices.remember('warehouse', '', options('Main', 'Shop'));
    assert.equal(choices.known('warehouse', 'sh').final, true, 'Asked again, as few as before: still whole');
    choices.remember('warehouse', '', options('Main', 'Shop', 'New'));
    assert.equal(choices.known('warehouse', 'sh').final, false, 'It grew: the server is asked');
});

test('many searches don\'t push the lists out', () => {
    const choices = new Choices(() => 0);
    choices.remember('customer', '', options('Azad'), false);
    for (let i = 0; i < 500; i++) choices.remember('customer', `q${i}`, []);
    assert.deepEqual(labels(choices.known('customer', '')), ['Azad']);
    assert.equal(choices.known('customer', 'q0').final, false, 'The oldest search is forgotten');
});
