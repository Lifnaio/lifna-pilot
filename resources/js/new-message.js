// Takes people to a message that arrives while the conversation is open. Someone already at the latest message goes to the
// start of the new one; someone reading further up, or typing in a card, keeps their place and gets a "New message" button.
const GAP = 16;
const NEAR_END = 64;
const FIELDS = 'textarea, select, input';

export function initNewMessages() {
    const thread = document.querySelector('[data-task-thread]');
    const flag = document.querySelector('[data-new-message]');
    const status = document.querySelector('[data-new-message-status]');
    if (!thread || !flag || !status) return (refresh) => refresh();

    // Messages that arrived out of sight, by id: an element may be gone, or a finished reply pending again, by the time
    // someone presses the button.
    const unseen = new Set();
    let following = true;
    let announcing;

    const messages = () => [...thread.querySelectorAll('[data-message]')];
    const isPending = (message) => message.hasAttribute('data-message-pending');
    const offset = (element) => element.getBoundingClientRect().top - thread.getBoundingClientRect().top;
    const atEnd = () => thread.scrollHeight - thread.clientHeight - thread.scrollTop <= NEAR_END;

    const usedField = () => (thread.contains(document.activeElement) && document.activeElement.matches(FIELDS) ? document.activeElement : null);

    const nextUnseen = () => {
        const waiting = messages().filter((message) => unseen.has(message.dataset.message) && !isPending(message));
        unseen.clear();
        waiting.filter((message) => offset(message) >= thread.clientHeight).forEach((message) => unseen.add(message.dataset.message));
        return waiting.find((message) => unseen.has(message.dataset.message));
    };

    // Read as people scroll rather than when a message arrives: by then an opening keyboard may have covered the end of
    // the conversation for someone who never moved away from it.
    const track = () => {
        const last = messages().pop();
        const start = last ? offset(last) : -1;
        // The start of a reply being written counts too: a long list of build steps can reach past the end of the screen.
        following = atEnd() || Boolean(last && isPending(last) && start >= 0 && start < thread.clientHeight);
        flag.hidden = !nextUnseen();
    };

    // Moves the conversation only: scrollIntoView would also scroll the page. It goes in one step because the chat may
    // refresh again, or a phone's toolbar resize the page, part way through a smooth scroll.
    const goTo = (message) => {
        thread.scrollTop += offset(message) - GAP;
        track();
    };

    // Emptied first, so a second message in a row is announced as well.
    const announce = (text) => {
        clearTimeout(announcing);
        status.textContent = '';
        announcing = setTimeout(() => { status.textContent = text; }, 100);
    };

    // The parts of the conversation at the top of the screen, outermost first. Safari doesn't hold someone's place when
    // something above it changes height, so the innermost one still there afterwards is put back where it was.
    const place = () => {
        const parts = [];
        for (let part = thread; part; part = [...part.children].find((child) => child.getBoundingClientRect().height > 0 && offset(child) + child.getBoundingClientRect().height > 0)) {
            if (part !== thread) parts.unshift({ part, top: offset(part) });
        }
        const field = usedField();
        const fieldTop = field && offset(field);
        return () => {
            // Someone typing follows their field, which may now be in a card further down.
            const now = field && usedField();
            if (now) {
                thread.scrollTop += offset(now) - fieldTop;
                return;
            }
            const kept = parts.find(({ part }) => part.isConnected);
            if (kept) thread.scrollTop += offset(kept.part) - kept.top;
        };
    };

    thread.addEventListener('scroll', track, { passive: true });
    track();

    const button = flag.querySelector('button');
    // Pressing it mustn't take focus from the message box, which would close a phone's keyboard mid-sentence.
    button.addEventListener('mousedown', (event) => event.preventDefault());
    button.addEventListener('click', () => {
        const message = nextUnseen();
        const pressed = document.activeElement === button;
        if (message) goTo(message);
        else flag.hidden = true;
        // From the keyboard, focus moves to what the button led to, because the button has usually just gone.
        if (pressed && message) {
            message.tabIndex = -1;
            message.focus({ preventScroll: true });
        }
    });

    // Runs the refresh, then deals with whatever it brought.
    return (refresh) => {
        const before = new Map(messages().map((message) => [message.dataset.message, isPending(message)]));
        const follow = following && !usedField();
        const ended = atEnd();
        const putBack = place();

        refresh();

        // A reply that was being written and has finished is new; one that is only starting isn't worth interrupting for.
        const arrived = messages().filter((message) => !isPending(message) && before.get(message.dataset.message) !== false);
        const started = messages().filter((message) => isPending(message) && !before.has(message.dataset.message));

        if (follow && (arrived.length || started.length)) {
            // Any others that came with it count as unseen until they are on screen.
            arrived.forEach((message) => unseen.add(message.dataset.message));
            goTo(arrived[0] ?? started[0]);
        } else if (follow && ended) {
            thread.scrollTop = thread.scrollHeight;
        } else {
            putBack();
            arrived.forEach((message) => unseen.add(message.dataset.message));
            // Beside a form in use the button takes its own row, so it can't cover the form's Send. It keeps that row until it
            // goes: moving when the field loses focus would shift Send from under the finger pressing it.
            if (flag.hidden) flag.parentElement.toggleAttribute('data-docked', Boolean(usedField()));
            track();
        }
        if (arrived.length) {
            const what = arrived.length === 1 ? 'New message' : `${arrived.length} new messages`;
            announce(flag.hidden ? what : `${what} further down`);
        }
    };
}
