// The task page: a conversation that scrolls inside the viewport, a message box that grows with what
// is typed, and a details panel that people can close on wide screens.
const DETAILS_KEY = 'pilot-task-details';

export function initTaskWorkspace() {
    const thread = document.querySelector('[data-task-thread]');
    if (!thread) return;

    initDetails();
    initAutogrow();
    initMentionButton();
    initKeyboard();

    // Open on what needs a decision; otherwise on the newest message, as a chat does.
    if (!location.hash) {
        const decision = thread.querySelector('#questions[data-question-card], [data-plan-status="proposed"] [data-plan-actions], [data-jira-comment="proposed"]');
        if (decision) (decision.closest('[data-plan]') ?? decision).scrollIntoView({ block: 'start' });
        else thread.scrollTop = thread.scrollHeight;
    }
}

function initDetails() {
    const toggle = document.querySelector('[data-details-toggle]');
    if (!toggle) return;

    const apply = (closed) => {
        document.documentElement.toggleAttribute('data-details-closed', closed);
        toggle.setAttribute('aria-expanded', String(!closed));
    };
    apply(document.documentElement.hasAttribute('data-details-closed'));

    toggle.addEventListener('click', () => {
        const closed = !document.documentElement.hasAttribute('data-details-closed');
        apply(closed);
        try { localStorage.setItem(DETAILS_KEY, closed ? 'closed' : 'open'); } catch { /* private mode */ }
    });

    // Links that point into the panel, such as "Ask someone to review", bring it back first.
    document.addEventListener('click', (event) => {
        if (event.target.closest?.('[data-open-details]')) apply(false);
    });
}

function initAutogrow() {
    const grow = (field) => {
        field.style.height = 'auto';
        field.style.height = `${field.scrollHeight}px`;
    };
    document.querySelectorAll('textarea[data-autogrow]').forEach((field) => {
        grow(field);
        field.addEventListener('input', () => grow(field));
    });
}

function initMentionButton() {
    document.querySelectorAll('[data-insert-mention]').forEach((button) => {
        button.addEventListener('click', () => {
            const body = button.closest('form')?.querySelector('textarea[name="body"]');
            if (!body) return;
            const start = body.selectionStart ?? body.value.length;
            const before = body.value.slice(0, start);
            const insert = (before && !/\s$/.test(before) ? ' ' : '') + '@';
            body.setRangeText(insert, start, body.selectionEnd ?? start, 'end');
            body.focus();
            // The mention list listens for typing, so tell it the "@" arrived.
            body.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });
}

// A phone's on-screen keyboard covers the bottom of the page without resizing it. Sizing the workspace
// to what is actually visible keeps the message box above the keyboard, and the header gives its row
// back while someone is typing.
function initKeyboard() {
    const viewport = window.visualViewport;
    if (!viewport) return;

    let tallest = viewport.height;
    let width = viewport.width;

    const update = () => {
        if (viewport.width !== width) {
            width = viewport.width;
            tallest = viewport.height;
        }
        tallest = Math.max(tallest, viewport.height);
        const keyboard = tallest - viewport.height > 150;
        document.documentElement.toggleAttribute('data-keyboard', keyboard);
        document.documentElement.style.setProperty('--pilot-vh', `${viewport.height}px`);
    };

    viewport.addEventListener('resize', update);
    update();
}
