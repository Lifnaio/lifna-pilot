// Arranging the Dashboard: cards move by drag or by their arrow buttons, and nothing is saved until
// "Save layout" posts the order. Hidden cards wait in a parked area so adding one back needs no request.
export function initDashboardLayout() {
    const root = document.querySelector('[data-dashboard]');
    const customise = document.querySelector('[data-dashboard-customise]');
    if (!root || !customise) return;

    const editor = root.querySelector('[data-dashboard-editor]');
    const form = root.querySelector('[data-dashboard-form]');
    const parked = root.querySelector('[data-dashboard-parked]');
    const columns = [...root.querySelectorAll('[data-dashboard-column]')];
    const cards = () => [...root.querySelectorAll('[data-dashboard-card]')];
    const column = (name) => columns.find((element) => element.dataset.dashboardColumn === name);
    const trayRow = (card) => root.querySelector(`[data-dashboard-add="${card.dataset.dashboardCard}"]`);

    const refreshTray = () => {
        cards().forEach((card) => trayRow(card)?.classList.toggle('hidden', !parked.contains(card)));
        root.querySelector('[data-dashboard-tray-empty]')?.classList.toggle('hidden', parked.children.length > 0);
    };

    const setEditing = (card) => {
        card.querySelector('[data-dashboard-tools]').classList.replace('hidden', 'flex');
        card.querySelector('[data-dashboard-outline]').classList.remove('hidden');
        card.querySelector('[data-dashboard-body]').classList.add('pointer-events-none', 'select-none');
        card.querySelector('[data-dashboard-body]').inert = true;
    };

    customise.addEventListener('click', () => {
        editor.classList.remove('hidden');
        customise.classList.add('hidden');
        cards().forEach(setEditing);
        columns.forEach((element) => element.classList.add('min-h-24', 'rounded-2xl', 'p-1', 'outline-dashed', 'outline-1', 'outline-offset-4', 'outline-slate-200'));
        editor.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    });

    root.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        const card = button?.closest('[data-dashboard-card]');

        if (button?.closest('[data-dashboard-add]')) {
            const name = button.closest('[data-dashboard-add]').dataset.dashboardAdd;
            const added = cards().find((element) => element.dataset.dashboardCard === name);
            column(added.dataset.defaultColumn).append(added);
            refreshTray();
            added.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            added.querySelector('[data-dashboard-handle]').focus({ preventScroll: true });
            return;
        }
        if (!card) return;

        if (button.matches('[data-dashboard-hide]')) {
            parked.append(card);
            refreshTray();
            return;
        }

        const move = button.dataset.dashboardMove;
        if (move === 'up' && card.previousElementSibling) card.previousElementSibling.before(card);
        if (move === 'down' && card.nextElementSibling) card.nextElementSibling.after(card);
        if (move === 'across') columns.find((element) => !element.contains(card))?.prepend(card);
        if (move) button.focus({ preventScroll: true });
    });

    let dragged = null;
    root.addEventListener('pointerdown', (event) => {
        const card = event.target.closest('[data-dashboard-handle]')?.closest('[data-dashboard-card]');
        if (card) card.draggable = true;
    });
    root.addEventListener('dragstart', (event) => {
        dragged = event.target.closest?.('[data-dashboard-card]');
        if (!dragged) return;
        dragged.dataset.dragging = 'true';
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', dragged.dataset.dashboardCard);
    });
    root.addEventListener('dragend', () => {
        if (!dragged) return;
        dragged.draggable = false;
        delete dragged.dataset.dragging;
        dragged = null;
    });
    columns.forEach((element) => element.addEventListener('dragover', (event) => {
        if (!dragged) return;
        event.preventDefault();
        const after = [...element.querySelectorAll(':scope > [data-dashboard-card]')]
            .filter((card) => card !== dragged)
            .find((card) => {
                const box = card.getBoundingClientRect();
                return event.clientY < box.top + box.height / 2;
            });
        if (after) after.before(dragged);
        else element.append(dragged);
    }));

    form.addEventListener('submit', () => {
        form.querySelectorAll('[data-dashboard-input]').forEach((input) => input.remove());
        const add = (name, card) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = `${name}[]`;
            input.value = card.dataset.dashboardCard;
            input.dataset.dashboardInput = '';
            form.append(input);
        };
        columns.forEach((element) => element.querySelectorAll(':scope > [data-dashboard-card]').forEach((card) => add(element.dataset.dashboardColumn, card)));
        parked.querySelectorAll(':scope > [data-dashboard-card]').forEach((card) => add('hidden', card));
    });
}
