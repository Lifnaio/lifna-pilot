// Keeps the task page on the part of the screen that a phone's keyboard leaves free. iOS and Android put the keyboard
// over the page without resizing it, and iOS also moves the page up to show the focused field.

// Browser toolbars and a tablet's shortcut bar also take height, but less than this share of it. A share, because Safari's
// page zoom makes everything measure smaller, the keyboard included.
const KEYBOARD = 0.22;
// Below this many rem the message box and the task header don't both fit: a phone on its side, or very large text.
const SHORT = 16.25;

// Reads a visual viewport and says what the keyboard leaves. Kept free of the page so tests can run it (tests/js).
export function keyboardTracker() {
    let width = 0;
    let tallest = 0;

    return (viewport, pageHeight, rem = 16) => {
        // Zooming in also makes the visible area smaller. The page stays as it is, so people can move around it as usual.
        if (viewport.scale > 1.01) return { open: false };

        if (Math.round(viewport.width) !== width) {
            width = Math.round(viewport.width);
            tallest = 0;
        }
        tallest = Math.max(tallest, viewport.height);
        // The page's own height tells a phone that was turned with its keyboard open from one that is simply shorter.
        const full = Math.max(tallest, pageHeight);
        if (full - viewport.height <= full * KEYBOARD) return { open: false };

        // pageTop counts both ways iOS moves: scrolling the page, and sliding the visible area down it.
        return { open: true, short: viewport.height < SHORT * rem, height: viewport.height, top: Math.max(0, viewport.pageTop) };
    };
}

export function initKeyboard() {
    const viewport = window.visualViewport;
    if (!viewport) return;

    const root = document.documentElement;
    const read = keyboardTracker();
    const dock = document.querySelector('[data-composer-dock]');
    const header = document.querySelector('[data-task-header]');
    let size = '';

    // Large text can make the task header and the message box taller together than what the keyboard leaves, or the message
    // box alone. The header gives way first, then the tools, so Send stays on screen. They come back when the room changes,
    // not while someone is typing.
    const fit = () => {
        if (!dock || !root.hasAttribute('data-keyboard')) return;
        if (dock.offsetHeight + (header?.offsetHeight ?? 0) > viewport.height) root.setAttribute('data-keyboard-short', '');
        if (dock.offsetHeight > viewport.height) root.setAttribute('data-keyboard-tight', '');
    };

    const update = () => {
        const area = read(viewport, root.clientHeight, parseFloat(getComputedStyle(root).fontSize));
        root.toggleAttribute('data-keyboard', area.open);
        if (area.open) {
            root.style.setProperty('--pilot-vh', `${area.height}px`);
            root.style.setProperty('--pilot-vv-top', `${area.top}px`);
        } else {
            root.style.removeProperty('--pilot-vh');
            root.style.removeProperty('--pilot-vv-top');
        }

        const now = area.open ? `${Math.round(viewport.width)}x${Math.round(area.height)}` : '';
        if (now === size) return;
        size = now;
        root.toggleAttribute('data-keyboard-short', Boolean(area.short));
        root.removeAttribute('data-keyboard-tight');
        fit();
    };

    viewport.addEventListener('resize', update);
    viewport.addEventListener('scroll', update);
    window.addEventListener('resize', update);
    window.addEventListener('scroll', update, { passive: true });
    if (dock) new ResizeObserver(fit).observe(dock);
    update();
}

// The conversation gets shorter when the keyboard opens or the message box grows, which would hide its end. Someone at the
// end stays there, a field being filled in stays in view, and anyone reading further up keeps their place.
export function keepPlaceOnResize(thread) {
    let atEnd = false;
    let height = thread.clientHeight;
    // A scroll event can arrive between the change of height and the observer below; what it would measure is the gap
    // the observer is about to close.
    const track = () => { if (thread.clientHeight === height) atEnd = thread.scrollHeight - thread.clientHeight - thread.scrollTop <= 8; };
    thread.addEventListener('scroll', track, { passive: true });
    track();

    new ResizeObserver(() => {
        height = thread.clientHeight;
        const field = document.activeElement?.closest('textarea, input, select');
        if (field && thread.contains(field)) {
            const box = field.getBoundingClientRect();
            const view = thread.getBoundingClientRect();
            if (box.bottom > view.bottom - 8) thread.scrollTop += Math.min(box.bottom - view.bottom + 8, box.top - view.top - 8);
            else if (box.top < view.top + 8) thread.scrollTop -= view.top + 8 - box.top;
        } else if (atEnd) {
            thread.scrollTop = thread.scrollHeight;
        }
    }).observe(thread);
}
