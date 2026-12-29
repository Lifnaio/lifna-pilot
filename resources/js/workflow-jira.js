// A workflow step's Jira projects, set once for all of them with the exceptions listed. Only the way it is filled in: every
// project's own field is still what is sent, holding that project's own status, so nothing is guessed when it is saved.
export function initWorkflowJira(root = document) {
    root.querySelectorAll('[data-jira-group]').forEach((group) => {
        const shared = group.querySelector('[data-jira-shared]');
        if (!shared) return;
        const window = root.defaultView;
        const [status, comment, pick] = ['[data-shared-status]', '[data-shared-comment]', '[data-shared-pick]'].map((part) => shared.querySelector(part));
        const rows = [...group.querySelectorAll('[data-jira-project]')].map((row) => ({
            row, key: row.dataset.jiraProject, field: row.querySelector('select'), note: row.querySelector('input[type="checkbox"]'), missing: row.querySelector('[data-shared-missing]'), own: false,
        })).filter(({ field }) => field);
        const name = ({ field }) => field.selectedOptions[0]?.dataset.name ?? '';
        const option = ({ field }, wanted) => [...field.options].find((item) => (item.dataset.name ?? '') === wanted && (wanted !== '' || item.value === ''));
        const says = (item) => JSON.stringify([name(item), item.note?.checked ?? false]);
        // Jira no longer has the status saved for it, so it can't agree with anything.
        const lost = ({ field }) => field.value !== '' && field.selectedOptions[0]?.dataset.name === undefined;

        // What most of them do already is what they share.
        const counts = new Map();
        rows.filter((item) => !lost(item)).forEach((item) => counts.set(says(item), (counts.get(says(item)) ?? 0) + 1));
        const [most] = [...counts].sort((a, b) => b[1] - a[1])[0] ?? ['["",false]'];
        [status.value] = JSON.parse(most);
        if (comment) [, comment.checked] = JSON.parse(most);
        rows.forEach((item) => { item.own = lost(item) || says(item) !== most; });

        const draw = () => {
            const following = rows.filter((item) => !item.own);
            rows.forEach((item) => {
                item.row.hidden = !item.own;
                item.row.querySelector('[data-shared-return]').hidden = !item.own || !option(item, status.value);
            });
            const keys = following.map((item) => item.key);
            shared.querySelector('[data-shared-with]').textContent = keys.length === 0 ? 'Every project is set differently below.'
                : keys.length === rows.length ? (keys.length > 8 ? '' : `Used for ${keys.join(', ')}.`)
                    : keys.length > 8 ? `Used for ${keys.length} projects. The others are below.` : `Used for ${keys.join(', ')}. ${rows.length - keys.length === 1 ? 'The other is' : 'The others are'} below.`;
            pick.replaceChildren(pick.options[0], ...keys.map((key) => new window.Option(key, key)));
            pick.value = '';
            shared.querySelector('[data-shared-except]').hidden = keys.length === 0;
        };
        const follow = (item) => {
            const match = option(item, status.value);
            // Without that status, the ticket stays where it is until someone chooses another for this project.
            item.own = !match;
            item.field.value = match ? match.value : '';
            if (item.note && comment) item.note.checked = comment.checked;
            item.missing.hidden = Boolean(match);
            item.missing.textContent = match ? '' : `${item.key} has no status called ${status.value}, so its tickets stay where they are. Choose another here if they should move.`;
        };
        const changed = () => {
            draw();
            // The wizard keeps count of what differs from the published version.
            group.dispatchEvent(new window.Event('change', { bubbles: true }));
        };

        // A project that only stood apart because it lacked the last status is asked again.
        const again = () => rows.filter((item) => !item.own || !item.missing.hidden).forEach(follow);
        status.addEventListener('change', () => { again(); changed(); });
        comment?.addEventListener('change', () => { again(); changed(); });
        pick.addEventListener('change', () => {
            const item = rows.find(({ key }) => key === pick.value);
            if (!item) return;
            item.own = true;
            draw();
            item.field.focus();
        });
        rows.forEach((item) => {
            item.field.addEventListener('change', () => { item.missing.hidden = true; });
            item.row.querySelector('[data-shared-return]').addEventListener('click', () => {
                follow(item);
                changed();
                status.focus();
            });
        });
        draw();
        shared.hidden = false;
    });
}
