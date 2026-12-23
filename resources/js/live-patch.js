// Brings part of a page up to date with new HTML from the server by changing only what the server changed. It compares the
// new HTML with the HTML the server sent last time, not with the page, so whatever the person has done since stays: open
// sections, chosen options, half-typed text, focus and scroll position.

// Same element in both versions? One that names itself must keep its name; the rest go by position.
const KEYS = ['id', 'data-message', 'data-plan', 'data-plan-version'];
const nameOf = (node) => (node.nodeType === Node.ELEMENT_NODE ? KEYS.map((key) => node.getAttribute(key) ?? '').join('|') : '');
const NAMELESS = KEYS.map(() => '').join('|');

// How well two nodes match: 0 not at all, 1 the same element with changes, 2 identical.
function likeness(before, after) {
    if (before.nodeName !== after.nodeName || nameOf(before) !== nameOf(after)) return 0;
    if (before.isEqualNode(after)) return 2;
    // A question card's script holds on to its parts, so a card that changed is swapped whole and set up again.
    return before.nodeType === Node.ELEMENT_NODE && before.hasAttribute('data-question-card') ? 0 : 1;
}

// Pairs up two lists of children in order, preferring identical ones: a longest common subsequence weighted by likeness.
function pairs(before, after) {
    const result = new Map();
    let start = 0;
    // Most of a conversation doesn't move between refreshes, so the settled beginning is matched without the table.
    while (start < before.length && start < after.length) {
        const like = likeness(before[start], after[start]);
        const named = like === 1 && nameOf(before[start]) !== '' && nameOf(before[start]) !== NAMELESS;
        if (like !== 2 && !named) break;
        result.set(after[start], before[start]);
        start += 1;
    }

    const old = before.slice(start);
    const fresh = after.slice(start);
    const like = old.map((a) => fresh.map((b) => likeness(a, b)));
    const best = Array.from({ length: old.length + 1 }, () => new Array(fresh.length + 1).fill(0));
    for (let i = old.length - 1; i >= 0; i -= 1) {
        for (let j = fresh.length - 1; j >= 0; j -= 1) {
            best[i][j] = Math.max(best[i + 1][j], best[i][j + 1], like[i][j] ? like[i][j] + best[i + 1][j + 1] : 0);
        }
    }
    for (let i = 0, j = 0; i < old.length && j < fresh.length;) {
        if (like[i][j] && best[i][j] === like[i][j] + best[i + 1][j + 1]) {
            result.set(fresh[j], old[i]);
            i += 1;
            j += 1;
        } else if (best[i][j] === best[i + 1][j]) i += 1;
        else j += 1;
    }
    return result;
}

// Returns a function that takes the server's new version of the element. Call this before any script changes the element.
export function livePatch(root) {
    // Each node of the server's last version, and the node on the page that shows it.
    const shown = new WeakMap();
    const link = (served, live) => {
        shown.set(served, live);
        served.childNodes.forEach((child, i) => link(child, live.childNodes[i]));
    };
    const carry = (before, after) => {
        shown.set(after, shown.get(before));
        after.childNodes.forEach((child, i) => carry(before.childNodes[i], child));
    };

    const patch = (before, after) => {
        if (before.isEqualNode(after)) return carry(before, after);
        const live = shown.get(before);
        shown.set(after, live);

        if (before.nodeType !== Node.ELEMENT_NODE) {
            live.data = after.data;
            return undefined;
        }

        for (const name of new Set([...before.getAttributeNames(), ...after.getAttributeNames()])) {
            // Once a section is on the page, whether it is open is up to the person.
            if (name === 'open' || before.getAttribute(name) === after.getAttribute(name)) continue;
            if (after.hasAttribute(name)) live.setAttribute(name, after.getAttribute(name));
            else live.removeAttribute(name);
        }

        const old = [...before.childNodes];
        const matched = pairs(old, [...after.childNodes]);
        const kept = new Set(matched.values());
        old.filter((child) => !kept.has(child)).forEach((child) => shown.get(child).remove());

        // From the end, so each new node goes in before one that is already in place. Nothing kept is moved, which would
        // drop its focus.
        let next = null;
        [...after.childNodes].reverse().forEach((child) => {
            if (matched.has(child)) {
                patch(matched.get(child), child);
            } else {
                const added = document.importNode(child, true);
                link(child, added);
                live.insertBefore(added, next?.parentNode === live ? next : null);
            }
            next = shown.get(child);
        });
        return undefined;
    };

    let served = root.cloneNode(true);
    link(served, root);

    return (html) => {
        patch(served, html);
        served = html;
    };
}
