// Pilot pages are rendered on the server, so a click waits for the next page with nothing on
// screen to say it was heard. A bar at the top starts on the click itself, the way browsers
// show loading in their own tab.
export function initNavigation() {
    const bar = document.createElement('div');
    bar.dataset.navigationProgress = '';
    bar.setAttribute('aria-hidden', 'true');
    bar.className = 'pointer-events-none fixed inset-x-0 top-0 z-[100] h-0.5 origin-left scale-x-0 bg-accent opacity-0';
    document.body.append(bar);

    const start = () => {
        document.documentElement.setAttribute('aria-busy', 'true');
        bar.style.transition = 'none';
        bar.style.transform = 'scaleX(0)';
        bar.style.opacity = '1';
        // A reflow between the two transforms makes the bar grow from the left rather than appear full.
        void bar.offsetWidth;
        bar.style.transition = 'transform 8s cubic-bezier(0.1, 0.7, 0.2, 1)';
        bar.style.transform = 'scaleX(0.9)';
        // A link that downloads a file never leaves the page, so the bar mustn't run forever.
        clearTimeout(timer);
        timer = setTimeout(stop, 20000);
    };

    let timer;
    const stop = () => {
        clearTimeout(timer);
        document.documentElement.removeAttribute('aria-busy');
        bar.style.transition = 'opacity 150ms';
        bar.style.opacity = '0';
        document.querySelectorAll('iconify-icon[data-icon]').forEach((icon) => {
            icon.setAttribute('icon', icon.dataset.icon);
            icon.classList.remove('animate-spin');
            delete icon.dataset.icon;
        });
    };

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('a[href]');
        if (!link || link.target && link.target !== '_self' || link.hasAttribute('download')) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;
        // Jumping within the same page loads nothing.
        if (url.pathname === location.pathname && url.search === location.search && url.hash) return;
        start();
    });

    // Bubbling to the document runs after each form's own handlers, so a send they cancelled shows no bar.
    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        const form = event.target;
        if (form.target && form.target !== '_self') return;
        // Sign-in and other one-shot forms: a second press while the first is on its way does nothing.
        if (form.hasAttribute('data-busy-on-submit')) {
            if (form.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }
            form.setAttribute('aria-busy', 'true');
            if (event.submitter && !event.submitter.querySelector('iconify-icon')) {
                event.submitter.insertAdjacentHTML('afterbegin', '<iconify-icon icon="lucide:loader-circle" class="-ml-0.5 animate-spin text-base" aria-hidden="true"></iconify-icon>');
            }
        }
        start();
        // The button pressed turns into a spinner. It isn't disabled: a disabled button's own value,
        // such as Fix and push, would be left out of what the form sends.
        const icon = event.submitter?.querySelector('iconify-icon');
        if (icon) {
            icon.dataset.icon = icon.getAttribute('icon');
            icon.setAttribute('icon', 'lucide:loader-circle');
            icon.classList.add('animate-spin');
        }
    });

    // Back and Forward can restore the page from the browser's cache with the bar still running.
    window.addEventListener('pageshow', () => {
        stop();
        document.querySelectorAll('form[data-busy-on-submit][aria-busy]').forEach((form) => form.removeAttribute('aria-busy'));
    });
}

// Filters that are a single choice apply as soon as it's made; the form's own button covers browsers without scripts.
export function initSubmitOnChange() {
    document.addEventListener('change', (event) => {
        const field = event.target.closest?.('[data-submit-on-change]');
        if (field?.form) field.form.requestSubmit();
    });
    document.addEventListener('click', (event) => {
        const toggle = event.target.closest?.('[data-filters-toggle]');
        toggle?.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true'));
    });
}

// Search or jump to: a team switch is a POST, so the palette's action submits that team's hidden form.
document.addEventListener('lifna:command', (event) => {
    const action = event.detail?.action ?? '';
    if (!action.startsWith('switch-team:')) return;
    document.querySelector(`form[data-switch-team="${action.slice(12)}"]`)?.requestSubmit();
});

// A menu item can't be a submit button, so an item with data-submits sends the form it names (archive a task).
document.addEventListener('click', (event) => {
    const item = event.target.closest?.('[data-submits]');
    if (!item || item.disabled) return;
    document.getElementById(item.dataset.submits)?.requestSubmit();
});
