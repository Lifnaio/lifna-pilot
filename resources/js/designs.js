// Figma designs on a task: the viewer they open in, and asking Figma whether they have changed.
export function initDesigns() {
    // Delegated, because the chat and the Designs card are swapped out while the page is open.
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[data-design-view]');
        // Someone opening the picture in a new tab gets the picture.
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || !window.lifnaOpenDialog) return;
        const dialog = document.getElementById('design-view');
        if (!dialog) return;
        event.preventDefault();
        show(dialog, link);
        window.lifnaOpenDialog('design-view', link);
    });

    // An image's error doesn't bubble, so it is caught on the way down.
    document.addEventListener('error', (event) => missing(event.target, true), true);
    document.addEventListener('load', (event) => missing(event.target, false), true);
    // Those that failed before this script ran.
    document.querySelectorAll('img[data-design-thumb]').forEach((image) => image.complete && image.naturalWidth === 0 && missing(image, true));

    const form = document.querySelector('form[data-designs-check]');
    if (form) check(form);
}

function missing(image, isMissing) {
    if (!image.matches?.('img[data-design-thumb], img[data-design-picture]')) return;
    const note = image.parentElement.querySelector('[data-design-missing], [data-design-picture-missing]');
    if (!note) return;
    image.hidden = isMissing;
    note.hidden = !isMissing;
}

function show(dialog, link) {
    const picture = dialog.querySelector('[data-design-picture]');
    missing(picture, false);
    picture.src = link.href;
    picture.alt = link.dataset.name;
    // The copy is sharper than the frame is wide, so a phone's frame isn't blown up to fill the viewer.
    picture.style.maxWidth = `min(100%, ${Number(link.dataset.width)}px)`;
    document.getElementById('design-view-title').textContent = link.dataset.name;
    document.getElementById('design-view-description').textContent = link.dataset.about;
    dialog.querySelector('[data-design-figma]').href = link.dataset.figma;
    const remove = dialog.querySelector('[data-design-remove]');
    remove.hidden = !link.dataset.remove;
    remove.action = link.dataset.remove ?? '';

    // The other designs beside the one that was pressed: the rest of the plan's, the notice's or the card's.
    const group = link.closest('[data-plan-design], [data-design-changed], [data-task-designs], [data-message-designs]');
    const links = group ? [...group.querySelectorAll('a[data-design-view]')] : [link];
    const bar = dialog.querySelector('[data-design-switch]');
    bar.hidden = links.length < 2;
    bar.replaceChildren(...(bar.hidden ? [] : links.map((other) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'flex h-9 min-w-0 items-center rounded-[4px] px-3 text-sm text-fg-muted hover:text-fg aria-pressed:bg-surface aria-pressed:text-fg aria-pressed:shadow-surface sm:h-7';
        button.setAttribute('aria-pressed', String(other === link));
        const name = document.createElement('span');
        name.className = 'truncate';
        // In the notice both pictures are the same frame, so what tells them apart is which version each is.
        name.textContent = group.matches('[data-design-changed]') ? `${other.dataset.name}: ${other.dataset.about.split(' · ')[0]}` : other.dataset.name;
        button.append(name);
        button.addEventListener('click', () => {
            show(dialog, other);
            bar.querySelector('[aria-pressed="true"]')?.focus();
        });
        return button;
    })));
}

async function check(form) {
    try {
        const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        if (response.status !== 200) return;
        const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
        for (const part of ['[data-task-designs]', '[data-design-changed]']) {
            const now = document.querySelector(part);
            const next = fresh.querySelector(part);
            // Never under someone's hands: what they are using stays, and the next visit shows the change.
            if (now && next && !now.contains(document.activeElement)) now.replaceWith(next);
        }
    } catch {
        // Figma can be asked again on the next visit.
    }
}
