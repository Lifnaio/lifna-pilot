// Takes people to a message that arrives while the conversation is open. Someone already at the latest message goes to the
// start of the new one; someone who has scrolled up to read keeps their place and gets a "New message" button instead.
const GAP = 16;
const NEAR_END = 64;

export function initNewMessages() {
    const thread = document.querySelector('[data-task-thread]');
    const flag = document.querySelector('[data-new-message]');
    if (!thread || !flag) return null;

    // Held by key, not element, because the chat is replaced each time it refreshes.
    let waiting = null;
    let following = true;

    const messages = () => [...thread.querySelectorAll('[data-message]')];
    const find = (key) => messages().find((message) => message.dataset.message === key);
    const offset = (element) => element.getBoundingClientRect().top - thread.getBoundingClientRect().top;
    const inView = (element) => Boolean(element) && offset(element) >= 0 && offset(element) < thread.clientHeight;

    const show = (key) => {
        waiting = key;
        flag.hidden = key === null;
    };

    // Moves the conversation only: scrollIntoView would also scroll the page. It goes in one step because the chat may
    // refresh again, or a phone's toolbar resize the page, part way through a smooth scroll.
    const goTo = (message) => {
        thread.scrollTop += offset(message) - GAP;
        show(null);
    };

    // Read as people scroll rather than when a message arrives: by then an opening keyboard may have covered the end of
    // the conversation for someone who never moved away from it.
    const track = () => {
        const toEnd = thread.scrollHeight - thread.clientHeight - thread.scrollTop;
        following = toEnd <= NEAR_END || inView(document.getElementById('latest'));
        if (waiting && (toEnd <= NEAR_END || inView(find(waiting)))) show(null);
    };

    thread.addEventListener('scroll', track, { passive: true });
    track();

    flag.querySelector('button').addEventListener('click', () => {
        const message = find(waiting);
        if (!message) return show(null);
        goTo(message);
        // The button has just gone, so focus moves to what it led to instead of being lost.
        message.tabIndex = -1;
        message.focus({ preventScroll: true });
    });

    // Runs the refresh, then deals with whatever it brought.
    return (refresh) => {
        const seen = new Set(messages().map((message) => message.dataset.message));
        refresh();
        const arrived = messages().filter((message) => !seen.has(message.dataset.message));

        if (following) {
            if (arrived.length) goTo(arrived[0]);
            return;
        }
        // "Thinking…" is not worth interrupting someone for; the reply that replaces it is.
        const message = arrived.find((item) => !item.hasAttribute('data-message-pending'));
        if (message && !waiting) show(message.dataset.message);
    };
}
