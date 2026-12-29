const CONTROLS = 'input:not([type="hidden"]), select, textarea';

export function initFormErrors() {
    const data = document.getElementById('form-errors');
    if (!data) return;

    let errors;
    try {
        errors = JSON.parse(data.textContent);
    } catch {
        return;
    }

    // Wait a frame so layout (icons, sticky headers) has settled before measuring.
    requestAnimationFrame(() => scrollToFirstError(document, errors));
}

export function scrollToFirstError(root, { fields = [], messages = [] } = {}) {
    const target = findTarget(root, fields, messages);
    if (!target) return null;

    reveal(target);

    return target;
}

function findTarget(root, fields, messages) {
    // A field flagged invalid or an error message on screen marks exactly where the
    // error is, even when several forms on the page share field names.
    const precise = [
        ...[...root.querySelectorAll('[aria-invalid="true"]')].filter(isUsable),
        ...findMessageElements(root, messages).map(controlFor),
    ];
    if (precise.length) return first(precise);

    const named = fields.flatMap((field) => namesFor(field))
        .flatMap((name) => [...root.querySelectorAll(`[name="${CSS.escape(name)}"]`)])
        .filter(isUsable);

    return named.length ? first(named) : null;
}

function findMessageElements(root, messages) {
    const wanted = new Set(messages.map((message) => message.trim()).filter(Boolean));
    if (!wanted.size) return [];

    const found = [];
    const walker = document.createTreeWalker(root.body ?? root, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        if (wanted.has(node.nodeValue.trim()) && !node.parentElement.closest('script, template, [hidden]')) {
            // The summary at the top of a form repeats each message, and the first field under it is rarely the one at fault.
            if (node.parentElement.closest('[data-auth-errors]')) continue;
            found.push(node.parentElement.closest('[role="alert"]') ?? node.parentElement);
        }
    }

    return found;
}

// An error message sits beside its field, so focus the field it belongs to when
// there is one close by; otherwise the message itself (such as a page alert) is the target.
function controlFor(element) {
    let container = element.parentElement;
    for (let depth = 0; container && depth < 3 && container.tagName !== 'FORM'; depth++) {
        const control = [...container.querySelectorAll(CONTROLS)].find(isUsable);
        if (control) return control;
        container = container.parentElement;
    }

    return element;
}

// Laravel reports "labels.0" or "repo.name" for fields named "labels[]" or "repo[name]".
function namesFor(field) {
    const [head, ...rest] = field.split('.');
    const names = [field];
    if (rest.length) {
        names.push(head + rest.map((part) => `[${part}]`).join(''));
        names.push(head + rest.map((part) => (/^\d+$/.test(part) ? '[]' : `[${part}]`)).join(''));
    } else {
        names.push(`${field}[]`);
    }

    return names;
}

function isUsable(element) {
    return !element.disabled && element.type !== 'hidden' && !element.closest('[hidden], template');
}

function first(elements) {
    return elements.reduce((earliest, element) => (
        earliest.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_PRECEDING ? element : earliest
    ));
}

function reveal(element) {
    for (let details = element.closest('details'); details; details = details.parentElement?.closest('details')) {
        details.open = true;
    }

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    element.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'center' });

    if (!element.matches('input, select, textarea, button, a[href], [tabindex]')) {
        element.setAttribute('tabindex', '-1');
    }
    element.focus({ preventScroll: true });
}
