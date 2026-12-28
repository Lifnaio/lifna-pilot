import assert from 'node:assert/strict';
import test from 'node:test';
import { matcher } from '../../resources/js/sidebar-search.js';

const basket = 'Basket Add On Adjustment (Flyout) With Robin · testing WEB-5418';

test('finds a task by its title, its ticket or who has it, whatever the case', () => {
    for (const query of ['basket', 'FLYOUT', 'web-5418', '5418', 'robin', ' testing ']) assert.equal(matcher(query)(basket), true, query);
    assert.equal(matcher('checkout')(basket), false);
});

test('every word has to match, in any order', () => {
    assert.equal(matcher('robin basket')(basket), true);
    assert.equal(matcher('robin checkout')(basket), false);
});

test('accents do not matter, and symbols are only text', () => {
    assert.equal(matcher('cafe')('Café menu'), true);
    assert.equal(matcher('café')('Cafe menu'), true);
    assert.equal(matcher('.*')(basket), false);
    assert.equal(matcher('(flyout)')(basket), true);
});

test('an empty search matches everything', () => {
    assert.equal(matcher('  ')(basket), true);
});
