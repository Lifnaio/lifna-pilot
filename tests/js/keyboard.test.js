import assert from 'node:assert/strict';
import test from 'node:test';
import { keyboardTracker } from '../../resources/js/keyboard.js';

const phone = (over = {}) => ({ width: 390, height: 664, scale: 1, pageTop: 0, ...over });

test('no keyboard, and browser toolbars coming and going, leave the page alone', () => {
    const read = keyboardTracker();
    assert.deepEqual(read(phone(), 664), { open: false });
    assert.deepEqual(read(phone({ height: 745 }), 745), { open: false });
    assert.deepEqual(read(phone(), 745), { open: false });
});

test('the keyboard is followed by however far iOS moved the page, each time it opens', () => {
    const read = keyboardTracker();
    read(phone(), 664);
    for (let i = 0; i < 3; i++) {
        assert.deepEqual(read(phone({ height: 330, pageTop: 334 }), 664), { open: true, short: false, height: 330, top: 334 });
        assert.deepEqual(read(phone({ height: 330, pageTop: 120 }), 664), { open: true, short: false, height: 330, top: 120 });
        assert.deepEqual(read(phone(), 664), { open: false });
    }
});

test('overscrolling past the top never pushes the page up', () => {
    assert.equal(keyboardTracker()(phone({ height: 330, pageTop: -40 }), 664).top, 0);
});

test('turning the phone with the keyboard open keeps it open, and says there is little room', () => {
    const read = keyboardTracker();
    read(phone(), 664);
    read(phone({ height: 330, pageTop: 334 }), 664);
    assert.deepEqual(read(phone({ width: 844, height: 130, pageTop: 210 }), 340), { open: true, short: true, height: 130, top: 210 });
    assert.deepEqual(read(phone({ width: 844, height: 340 }), 340), { open: false });
});

test('large text leaves little room sooner', () => {
    assert.equal(keyboardTracker()(phone({ height: 330 }), 664).short, false);
    assert.equal(keyboardTracker()(phone({ height: 330 }), 664, 32).short, true);
});

test('a phone turned without a keyboard is not mistaken for one with it', () => {
    const read = keyboardTracker();
    read(phone({ height: 745 }), 745);
    assert.deepEqual(read(phone({ width: 844, height: 340 }), 340), { open: false });
    assert.deepEqual(read(phone({ height: 745 }), 745), { open: false });
});

test('a browser that resizes the page for the keyboard is still recognised', () => {
    const read = keyboardTracker();
    read(phone(), 664);
    assert.equal(read(phone({ height: 330 }), 330).open, true);
});

test('zooming in is not a keyboard', () => {
    const read = keyboardTracker();
    read(phone(), 664);
    assert.deepEqual(read(phone({ width: 195, height: 332, scale: 2, pageTop: 100 }), 664), { open: false });
    assert.deepEqual(read(phone(), 664), { open: false });
});

test("Safari's page zoom doesn't hide the keyboard from it", () => {
    const read = keyboardTracker();
    assert.equal(read(phone({ width: 130, height: 221 }), 221).open, false);
    assert.equal(read(phone({ width: 130, height: 110, pageTop: 111 }), 221).open, true);
});
