import { livePatch } from './live-patch';
import { initNewMessages } from './new-message';
import { initQuestionCards } from './question-card';

// Refreshes the chat while the agent is replying, and sends on Enter.
export function initTaskChat() {
    document.querySelectorAll('form[data-chat-composer] [data-lifna-composer-input]').forEach(sendOnEnter);

    const chat = document.getElementById('task-chat');
    if (!chat?.dataset.pollUrl) return;

    const keepPlace = initNewMessages();
    // The chat, and the parts of the header and the details that keep up with it.
    const parts = new Map(['task-chat', 'task-progress', 'task-status', 'task-next-action', 'task-repositories']
        .map((id) => [id, document.getElementById(id)])
        .filter(([, element]) => element)
        .map(([id, element]) => [id, livePatch(element)]));

    const refresh = (html) => {
        const page = new DOMParser().parseFromString(html, 'text/html');
        const fresh = page.getElementById('task-chat');
        // Not the chat, such as the sign-in page once a session has ended: keep what is on screen.
        if (!fresh) return;

        const extras = [...fresh.querySelectorAll('template[data-progress], template[data-task-status], template[data-next], template[data-repositories]')].map((template) => {
            template.remove();
            return template.content.firstElementChild;
        });
        const restore = keepWork(chat);
        [fresh, ...extras].forEach((element) => parts.get(element?.id)?.(element));
        initQuestionCards(chat);
        restore();
    };

    const poll = async () => {
        try {
            const response = await fetch(chat.dataset.pollUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const html = response.ok ? await response.text() : null;
            // A message on its way is already in the chat, and the page reloads once it is stored. Refreshing before then
            // would show it a second time.
            if (html !== null && !document.querySelector('[data-sending-message]')) {
                keepPlace(() => refresh(html));
                if (!chat.dataset.pollUrl) {
                    // The message box isn't refreshed, and Stop has nothing left to stop.
                    const stop = document.querySelector('[data-composer-stop]');
                    const input = stop?.closest('form')?.querySelector('[data-lifna-composer-input]');
                    stop?.remove();
                    input?.dispatchEvent(new Event('input', { bubbles: true }));
                    document.dispatchEvent(new Event('pilot:settled'));
                    return;
                }
            }
        } catch {
            // Network blip: try again on the next tick.
        }
        setTimeout(poll, 2500);
    };

    setTimeout(poll, 2500);
}

// For when the card someone is using is itself replaced, such as by a new version of the plan: what they had typed moves to
// the same form in the new card, and focus is never dropped at the top of the page.
function keepWork(chat) {
    const active = chat.contains(document.activeElement) ? document.activeElement : null;
    const message = active?.closest('[data-message]');
    const drafts = [...chat.querySelectorAll('[data-plan-panel]:not([hidden]) textarea')]
        .filter((field) => field.value !== field.defaultValue)
        .map((field) => ({ field, panel: field.closest('[data-plan-panel]').dataset.planPanel, value: field.value, selection: [field.selectionStart, field.selectionEnd] }));

    return () => {
        drafts.filter(({ field }) => !field.isConnected).forEach(({ field, panel, value, selection }) => {
            const form = [...chat.querySelectorAll(`[data-plan-panel="${panel}"]`)].find((candidate) => candidate.elements[field.name]);
            if (!form) return;
            form.hidden = false;
            const buttons = form.parentElement.querySelector('[data-plan-buttons]');
            if (buttons) buttons.hidden = true;
            form.elements[field.name].value = value;
            if (field === active) {
                form.elements[field.name].focus({ preventScroll: true });
                form.elements[field.name].setSelectionRange(...selection);
            }
        });

        if (!active || active.isConnected || chat.contains(document.activeElement)) return;
        // Not to the new card's own button: a press meant for the old plan would then approve the new one.
        const target = message?.isConnected ? message : chat.closest('[data-task-thread]');
        if (target === message) message.tabIndex = -1;
        target?.focus({ preventScroll: true });
    };
}

function sendOnEnter(field) {
    // Safari fires the Enter that confirms an IME candidate after compositionend, with
    // isComposing false, so track composition ourselves and also honour keyCode 229.
    let composing = false;
    field.addEventListener('compositionstart', () => { composing = true; });
    field.addEventListener('compositionend', () => { composing = false; });

    field.addEventListener('keydown', (event) => {
        // Ctrl+Enter and Cmd+Enter are the shared composer's own, so they aren't handled twice.
        if (event.key !== 'Enter' || event.shiftKey || event.altKey || event.ctrlKey || event.metaKey) return;
        if (event.isComposing || composing || event.keyCode === 229) return;
        event.preventDefault();

        const form = field.form;
        if (!form || 'sending' in form.dataset) return;

        // Clicking Send, rather than requestSubmit(), runs the same path as the button and
        // still works in browsers without requestSubmit(), where Enter used to do nothing.
        const send = form.querySelector('[data-lifna-composer-send]');
        if (send) send.click();
        else if (form.requestSubmit) form.requestSubmit();
        else form.submit();
    });
}
