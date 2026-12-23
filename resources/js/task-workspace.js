// The task page: a conversation that scrolls inside the viewport and a details panel that people can close on
// wide screens. The message box grows by itself (lifna-ui's composer).
const DETAILS_KEY = 'pilot-task-details';

export function initTaskWorkspace() {
    const thread = document.querySelector('[data-task-thread]');
    if (!thread) return;

    initDetails();
    initPlanCard();
    initTesting();
    initMentionButton();
    initKeyboard();

    // Open on what needs a decision; otherwise on the newest message, as a chat does.
    if (!location.hash) {
        const decision = thread.querySelector('#questions[data-question-card], [data-plan-status="proposed"] [data-plan-actions], [data-jira-comment="proposed"]');
        // Scrolls the conversation only: scrollIntoView would also scroll the page and hide the task header.
        if (decision) thread.scrollTop += (decision.closest('[data-plan]') ?? decision).getBoundingClientRect().top - thread.getBoundingClientRect().top - 16;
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

    // The panel's own close button, beside its title, does the same as the toggle in the task header.
    document.querySelector('[data-details-close]')?.addEventListener('click', () => {
        apply(true);
        try { localStorage.setItem(DETAILS_KEY, 'closed'); } catch { /* private mode */ }
        toggle.focus();
    });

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
// iOS also moves the page up to show the focused field, and leaves it there after the workspace gets
// shorter, which puts the message box at the top of the screen. --pilot-vv-top is how far it moved, so
// the workspace can follow what is on screen.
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
        // pageTop counts both ways iOS moves: scrolling the page, and sliding the visible area down it.
        document.documentElement.style.setProperty('--pilot-vv-top', keyboard ? `${Math.max(0, viewport.pageTop)}px` : '0px');
    };

    viewport.addEventListener('resize', update);
    viewport.addEventListener('scroll', update);
    window.addEventListener('scroll', update, { passive: true });
    update();
}

// The plan card: a version switcher that shows one version at a time, and Request changes or Ask someone to review
// opening their small form in place of the buttons, as designed. Without JavaScript every version stays readable in
// the thread and the forms are plain forms.
// Delegate testing opens the tester picker in the card; Cancel closes it and gives focus back.
function initTesting() {
    document.addEventListener('click', (event) => {
        const open = event.target.closest('[data-testing-delegate]');
        const cancel = event.target.closest('[data-testing-cancel]');
        if (!open && !cancel) return;
        const card = (open ?? cancel).closest('[data-testing-ready]');
        const picker = card?.querySelector('[data-testing-picker]');
        if (!picker) return;
        const opening = Boolean(open) && !picker.hasAttribute('data-open');
        picker.toggleAttribute('data-open', opening);
        card.querySelector('[data-testing-delegate]')?.setAttribute('aria-expanded', String(opening));
        if (opening) picker.querySelector('input:not([disabled])')?.focus();
        else card.querySelector('[data-testing-delegate]')?.focus();
    });
}

function initPlanCard() {
    // Delegated, because the chat (and the plan card in it) is replaced each time it refreshes.
    document.addEventListener('click', (event) => {
        const card = event.target.closest('[data-plan-card]');
        if (!card) return;
        const show = event.target.closest('[data-plan-show]');
        if (show) {
            card.querySelectorAll('[data-plan-version]').forEach((panel) => { panel.hidden = panel.dataset.planVersion !== show.dataset.planShow; });
            const latest = card.querySelector('[data-plan-version]:last-of-type')?.dataset.planVersion;
            card.querySelector('[data-plan-actions]')?.toggleAttribute('hidden', show.dataset.planShow !== latest);
            card.querySelector(`[data-plan-version="${show.dataset.planShow}"] [data-plan-show="${show.dataset.planShow}"]`)?.focus();
            return;
        }

        const mode = event.target.closest('[data-plan-mode]');
        if (!mode) return;
        const want = mode.dataset.planMode;
        card.querySelectorAll('[data-plan-panel]').forEach((panel) => { panel.hidden = panel.dataset.planPanel !== want; });
        const buttons = card.querySelector('[data-plan-buttons]');
        if (buttons) buttons.hidden = want !== '';
        card.querySelectorAll('[data-plan-buttons] [data-plan-mode]').forEach((b) => b.setAttribute('aria-expanded', String(b.dataset.planMode === want)));
        const panel = card.querySelector(`[data-plan-panel="${want}"]`);
        (panel?.querySelector('textarea, input:not([disabled])') ?? (want === '' ? card.querySelector(`[data-plan-buttons] [data-plan-mode]`) : null))?.focus();
        // On a phone the form opens under the fold: bring its buttons above the message box, not only the field that took focus.
        panel?.scrollIntoView({ block: 'nearest' });
    });
}
