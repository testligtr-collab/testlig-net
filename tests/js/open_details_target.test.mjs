import assert from 'node:assert/strict';
import { test } from 'node:test';
import { openDetailsAround } from '../../assets/open_details_target.js';

const node = (tagName, parentElement = null, open = false) => ({ tagName, parentElement, open });

test('opens every closed <details> around the link target', () => {
    const outer = node('DETAILS');
    const inner = node('DETAILS', node('DIV', outer));
    const target = node('DIV', inner);
    assert.equal(openDetailsAround(target), true);
    assert.equal(inner.open, true);
    assert.equal(outer.open, true);
});

test('does nothing when the target is already visible', () => {
    const open = node('DETAILS', null, true);
    assert.equal(openDetailsAround(node('DIV', open)), false);
    assert.equal(openDetailsAround(node('DIV', node('SECTION'))), false);
});
