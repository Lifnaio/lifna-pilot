// Turns a one-time code field into six boxes. The original input stays in the form (hidden) and carries the
// value, so the server and the no-JavaScript fallback see one plain `code` field. The first box keeps
// autocomplete="one-time-code" so phones can fill it; a pasted or autofilled code spreads across the boxes.
const LENGTH = 6;

export function initCodeInputs(root = document) {
    root.querySelectorAll('input[data-code-input]').forEach(enhance);
}

function enhance(original) {
    const invalid = original.getAttribute('aria-invalid') === 'true';
    const group = document.createElement('div');
    group.className = 'flex gap-2';
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', original.getAttribute('aria-label') || 'Six-digit code');
    group.dataset.codeBoxes = '';

    const boxes = Array.from({ length: LENGTH }, (_, i) => {
        const box = document.createElement('input');
        box.type = 'text';
        box.inputMode = 'numeric';
        box.autocomplete = i === 0 ? 'one-time-code' : 'off';
        box.setAttribute('aria-label', `Digit ${i + 1} of ${LENGTH}`);
        box.className = 'h-12 w-11 rounded-lg text-center text-lg font-semibold tabular-nums shadow-sm '
            + (invalid
                ? 'border-red-300 text-red-900 focus:border-red-600 focus:ring-red-600'
                : 'border-slate-300 text-slate-900 focus:border-purple-700 focus:ring-purple-700');
        if (invalid) box.setAttribute('aria-invalid', 'true');
        group.appendChild(box);
        return box;
    });

    const sync = () => {
        original.value = boxes.map((box) => box.value).join('');
    };

    const fill = (from, digits, focus = true) => {
        digits.slice(0, LENGTH - from).split('').forEach((digit, offset) => {
            boxes[from + offset].value = digit;
        });
        sync();
        if (focus) boxes[Math.min(from + digits.length, LENGTH - 1)].focus();
    };

    boxes.forEach((box, i) => {
        box.addEventListener('input', () => {
            const digits = box.value.replace(/\D/g, '');
            box.value = '';
            if (digits) {
                fill(i, digits);
            } else {
                sync();
            }
        });

        box.addEventListener('paste', (event) => {
            const digits = (event.clipboardData?.getData('text') || '').replace(/\D/g, '');
            if (!digits) return;
            event.preventDefault();
            fill(digits.length >= LENGTH ? 0 : i, digits);
        });

        box.addEventListener('keydown', (event) => {
            if (event.key === 'Backspace' && !box.value && i > 0) {
                boxes[i - 1].value = '';
                boxes[i - 1].focus();
                sync();
                event.preventDefault();
            } else if (event.key === 'ArrowLeft' && i > 0) {
                boxes[i - 1].focus();
                event.preventDefault();
            } else if (event.key === 'ArrowRight' && i < LENGTH - 1) {
                boxes[i + 1].focus();
                event.preventDefault();
            }
        });

        box.addEventListener('focus', () => box.select());
    });

    fill(0, original.value.replace(/\D/g, ''), false);

    original.type = 'hidden';
    original.removeAttribute('required');
    original.insertAdjacentElement('afterend', group);

    // The label points at the original; send its clicks to the first empty box instead.
    if (original.id) {
        document.querySelectorAll(`label[for="${CSS.escape(original.id)}"]`).forEach((label) => {
            label.addEventListener('click', (event) => {
                event.preventDefault();
                (boxes.find((box) => !box.value) || boxes[LENGTH - 1]).focus();
            });
        });
    }

    if (original.autofocus) boxes[0].focus();

    original.form?.addEventListener('submit', sync);
}
