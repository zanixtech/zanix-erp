import test from 'node:test';
import assert from 'node:assert/strict';
import { amount, equalParts, figure, monthsLater, rounded, typedNumber } from '../../resources/js/inertia/lib/numbers.ts';

test('amounts are grouped, and typed ones read back plain', () => {
    assert.equal(amount('1234567.500'), '1,234,567.50');
    assert.equal(amount('12500.000'), '12,500');
    assert.equal(typedNumber('1,234 567.5'), '1234567.5');
    assert.equal(figure('12,500'), 12500);
    assert.equal(figure(''), 0);
    assert.equal(rounded(0.1 + 0.2, 2), '0.3');
});

test('equal payments add up to the whole', () => {
    assert.deepEqual(equalParts(100000, 3, 0), ['33333', '33333', '33334']);
    assert.deepEqual(equalParts(10, 3, 2), ['3.33', '3.33', '3.34']);
    assert.deepEqual(equalParts(6, 1, 0), ['6']);
});

test('a month later keeps to the month', () => {
    assert.equal(monthsLater('2027-01-31', 1), '2027-02-28');
    assert.equal(monthsLater('2027-11-15', 3), '2028-02-15');
});
