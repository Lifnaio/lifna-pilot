// Swaps a one-time code field for one box per digit, as Lifna Cloud does. The plain field stays in the form
// (hidden) and carries the value, so the server and the no-JavaScript fallback see one `code` field. The first
// box keeps autocomplete="one-time-code" so phones can fill it; a pasted or autofilled code spreads across boxes.
const neutral = ['border-slate-300', 'bg-white', 'focus:border-purple-700'];
const complete = ['border-emerald-500', 'bg-emerald-50', 'text-emerald-900', 'focus:border-emerald-600'];
const invalid = ['border-red-400', 'bg-red-50'];

export function initCodeInputs(root = document) {
    root.querySelectorAll('[data-code-input]:not([data-code-ready])').forEach(enhance);
}

function enhance(wrapper) {
    wrapper.dataset.codeReady = 'true';

    const field = wrapper.querySelector('[data-code-value]');
    const group = wrapper.querySelector('[data-code-boxes]');
    const boxes = [...wrapper.querySelectorAll('[data-code-box]')];
    const length = boxes.length;

    const wasAutofocused = document.activeElement === field || field.autofocus;
    field.type = 'hidden';
    field.removeAttribute('required');
    group.classList.remove('hidden');
    group.classList.add('flex');

    // Clicking the field's label focuses the first empty box, since the field itself is now hidden.
    document.querySelectorAll(`label[for="${field.id}"]`).forEach((label) => {
        label.addEventListener('click', (event) => {
            event.preventDefault();
            (boxes.find((box) => !box.value) || boxes[length - 1]).focus();
        });
    });

    const sync = () => {
        const value = boxes.map((box) => box.value).join('');
        field.value = value;
        const isComplete = value.length === length;

        boxes.forEach((box) => {
            box.classList.remove(...neutral, ...complete, ...invalid);
            box.classList.add(...(isComplete ? complete : neutral));
        });
    };

    const fill = (start, digits) => {
        digits.split('').slice(0, length - start).forEach((digit, offset) => {
            boxes[start + offset].value = digit;
        });
        sync();
        boxes[Math.min(start + digits.length, length - 1)].focus();
    };

    boxes.forEach((box, index) => {
        box.addEventListener('input', () => {
            const digits = box.value.replace(/\D/g, '');
            box.value = '';
            if (digits) {
                // A whole code typed or autofilled into one box fills from the start, not from that box.
                fill(digits.length >= length ? 0 : index, digits);
            } else {
                sync();
            }
        });

        box.addEventListener('keydown', (event) => {
            if (event.key === 'Backspace' && !box.value && index > 0) {
                boxes[index - 1].value = '';
                boxes[index - 1].focus();
                sync();
                event.preventDefault();
            } else if (event.key === 'ArrowLeft' && index > 0) {
                boxes[index - 1].focus();
                event.preventDefault();
            } else if (event.key === 'ArrowRight' && index < length - 1) {
                boxes[index + 1].focus();
                event.preventDefault();
            }
        });

        box.addEventListener('paste', (event) => {
            const digits = (event.clipboardData?.getData('text') || '').replace(/\D/g, '');
            if (!digits) return;
            event.preventDefault();
            fill(digits.length >= length ? 0 : index, digits);
        });

        box.addEventListener('focus', () => box.select());
    });

    field.closest('form')?.addEventListener('submit', (event) => {
        if (field.value.length !== length) {
            event.preventDefault();
            boxes.find((box) => !box.value)?.focus();
        }
    });

    if (wasAutofocused) boxes[0].focus();
}
