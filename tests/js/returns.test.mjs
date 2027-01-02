import assert from 'node:assert/strict';
import { test } from 'node:test';
import { freeShare, spreadDamaged } from '../../resources/js/inertia/lib/returns.ts';

test('the free ones that go with what came back', () => {
    assert.equal(freeShare(100, 720, 36, 36), '5');
    assert.equal(freeShare(720, 720, 36, 36), '36');
    assert.equal(freeShare(50, 720, 36, 36), null); // 2.5: staff type it
    assert.equal(freeShare(0, 720, 36, 36), null);
    assert.equal(freeShare(100, 720, 36, 3), '3'); // the others came back before
});

test('damaged ones fill the paid row first, and too many stay visible', () => {
    assert.deepEqual(spreadDamaged(3, [100, 5]), ['3', '0']);
    assert.deepEqual(spreadDamaged(102, [100, 5]), ['100', '2']);
    assert.deepEqual(spreadDamaged(200, [100, 5]), ['100', '100']);
    assert.deepEqual(spreadDamaged(4, [2]), ['4']);
});
