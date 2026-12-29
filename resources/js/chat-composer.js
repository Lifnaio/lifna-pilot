// Lets people attach screenshots to a chat message by paste, drag and drop, or the file picker.
// The chosen files live in the form's file input, so the message still posts as a normal form.
const TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
const EMPTY = 'Write a message or attach a screenshot first.';

// Nothing but a link to a Figma design. A link inside a sentence stays where it was written.
const FIGMA_LINK = /^https:\/\/(?:www\.)?figma\.com\/(?:design|file|proto)\/\S+$/i;

// On a phone an empty message box rests as one row (app.css). It opens when someone moves into it and rests again when they
// tap elsewhere, never while it holds text, files or an error. It rests on the click, not the press: resting earlier would
// move the button being tapped.
function initIdle(form, body) {
    const holds = () => body.value.trim() !== '' || Boolean(form.querySelector('[data-lifna-composer-attachments] li, [role="alert"]'))
        || [...form.querySelectorAll('input[type="file"]')].some((input) => input.files.length > 0);
    const rest = () => form.toggleAttribute('data-idle', !holds() && !form.contains(document.activeElement));

    form.addEventListener('focusin', () => form.removeAttribute('data-idle'));
    form.addEventListener('input', () => form.removeAttribute('data-idle'));
    form.addEventListener('change', () => form.removeAttribute('data-idle'));
    form.addEventListener('focusout', (event) => { if (event.relatedTarget && !form.contains(event.relatedTarget)) rest(); });
    document.addEventListener('click', (event) => { if (form.isConnected && !form.contains(event.target)) rest(); });
    rest();
}

// On a phone the tools open from one button. The box keeps focus when it is tapped, so the keyboard doesn't go down and up.
function initTools(form) {
    const more = form.querySelector('[data-composer-more]');
    const panel = form.querySelector('[data-composer-panel]');
    if (!more || !panel) return;
    const toggle = (open) => {
        panel.toggleAttribute('data-open', open);
        more.setAttribute('aria-expanded', String(open));
        // The box opens now, not when a tool takes focus: that would move the tool from under the finger.
        if (open) form.removeAttribute('data-idle');
        // Escape is heard from inside the box. Someone already typing keeps their place, and their keyboard.
        if (open && !form.contains(document.activeElement)) more.focus({ preventScroll: true });
        if (!open) panel.querySelectorAll('details[open]').forEach((menu) => { menu.open = false; });
    };

    more.addEventListener('mousedown', (event) => event.preventDefault());
    // Pressing anything that can't take focus itself, such as "Attach a file", moves focus to the page behind. That would close
    // the panel before the tap finished, and the file picker would never open.
    panel.addEventListener('mousedown', (event) => { if (!event.target.closest('button, summary, a, input')) event.preventDefault(); });
    more.addEventListener('click', () => toggle(!panel.hasAttribute('data-open')));
    panel.querySelector('[data-insert-mention]')?.addEventListener('click', () => toggle(false));
    panel.addEventListener('change', (event) => { if (event.target.type === 'file') toggle(false); });
    document.addEventListener('click', (event) => { if (!panel.contains(event.target) && !more.contains(event.target)) toggle(false); });
    form.addEventListener('focusout', (event) => { if (event.relatedTarget && !form.contains(event.relatedTarget)) toggle(false); });
    // Before the menus inside see it: Escape closes the innermost one first.
    form.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !panel.hasAttribute('data-open') || panel.querySelector('details[open], [aria-haspopup][aria-expanded="true"]')) return;
        toggle(false);
        more.focus();
    }, true);
}

export function initChatComposer(root = document) {
    // Delegated because the chat, and its suggestions, are swapped out each time the poller refreshes it.
    if (root === document) {
        document.addEventListener('click', (event) => {
            const chip = event.target.closest('[data-suggested-reply]');
            const body = document.querySelector('form[data-chat-composer] textarea[name="body"]');
            if (!chip || !body) return;
            body.value = chip.dataset.suggestedReply;
            body.dispatchEvent(new Event('input', { bubbles: true }));
            body.focus();
            body.setSelectionRange(body.value.length, body.value.length);
        });

        // The model menu sets the hidden field sent with the next message, and shows the choice in its button.
        document.addEventListener('click', (event) => {
            const option = event.target.closest('[data-chat-model-option]');
            const form = option?.closest('form[data-chat-composer]');
            if (!form) return;
            form.querySelector('input[data-chat-model]').value = option.dataset.chatModelOption;
            form.querySelector('[data-chat-model-name]').textContent = option.dataset.label;
            option.parentElement.querySelectorAll('[data-chat-model-option]').forEach((item) => {
                const on = item === option;
                item.setAttribute('aria-checked', on ? 'true' : 'false');
                item.querySelector('iconify-icon[icon="lucide:check"]')?.classList.toggle('invisible', !on);
            });
        });
    }

    root.querySelectorAll('form[data-chat-composer]').forEach((form) => {
        const input = form.querySelector('[data-chat-images]');
        // The shared composer (lifna-ui) holds an attachments area that hides itself while empty, and shows a server
        // error under the text. Previews and Pilot's own messages about screenshots go in the same places.
        const slot = form.querySelector('[data-lifna-composer-attachments]');
        const previews = document.createElement('ul');
        previews.className = 'flex flex-wrap gap-2';
        previews.dataset.chatImagePreviews = '';
        let error = form.querySelector(`#${form.id}-error`);
        const body = form.querySelector('textarea[name="body"]');
        const maxImages = Number(form.dataset.maxImages);
        const maxBytes = Number(form.dataset.maxBytes);
        let files = [];
        // Text files, such as a log, go in their own input; they show as named chips beside the screenshots.
        const docInput = form.querySelector('[data-chat-files]');
        initIdle(form, body);
        initTools(form);
        const docTypes = (form.dataset.fileExtensions || '').split(',').filter(Boolean);
        const maxDocs = Number(form.dataset.maxFiles);
        const maxDocBytes = Number(form.dataset.maxFileBytes);
        let docs = [];
        // Figma designs, opened by the server as they are pasted. Each has its own chip and hidden field.
        let designs = [];
        const opening = () => designs.some((design) => !design.id);
        const isDoc = (file) => docInput && docTypes.includes((file.name.split('.').pop() || '').toLowerCase()) && !file.type.startsWith('image/');
        let syncSend = () => {};

        const say = (message) => {
            if (!error && !message) return;
            if (!error) {
                error = document.createElement('p');
                error.id = `${form.id}-error`;
                error.className = 'px-3 pt-1 text-xs text-danger-fg';
                error.setAttribute('role', 'alert');
                form.querySelector('[data-lifna-composer-bar]').before(error);
            }
            error.textContent = message;
            error.classList.toggle('hidden', !message);
        };

        const fillChip = (design) => {
            const { chip } = design;
            const img = document.createElement('img');
            img.src = design.image;
            img.alt = '';
            img.className = 'h-full w-full object-cover object-top';
            chip.querySelector('[data-chip-picture]').replaceChildren(img);
            chip.querySelector('[data-chip-name]').textContent = design.name;
            chip.querySelector('[data-chip-file]').textContent = design.file || 'Figma';
            chip.querySelector('[data-chip-remove]').setAttribute('aria-label', `Remove ${design.name}`);
            const field = chip.querySelector('input[name="designs[]"]');
            field.value = design.id;
            field.disabled = false;
        };

        const addDesign = (design) => {
            design.chip = form.querySelector('template[data-design-chip]').content.firstElementChild.cloneNode(true);
            design.chip.querySelector('[data-chip-remove]').addEventListener('click', () => {
                designs = designs.filter((other) => other !== design);
                say('');
                render();
                body.focus();
            });
            if (design.id) fillChip(design);
            designs.push(design);
            render();
        };

        const openDesign = async (url) => {
            say('');
            const design = {};
            addDesign(design);
            let problem = { message: 'The design could not be opened. Check your connection.' };
            try {
                const data = new FormData();
                data.set('_token', form.querySelector('input[name="_token"]').value);
                data.set('url', url);
                const response = await fetch(form.dataset.designUrl, { method: 'POST', body: data, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
                const answer = await response.json();
                if (response.ok) {
                    // Taken out again while it was opening.
                    if (!designs.includes(design)) return;
                    Object.assign(design, answer);
                    fillChip(design);
                    render();
                    return;
                }
                problem = answer;
            } catch {
                // Said below, the same as any other reason.
            }
            if (!designs.includes(design)) return;
            designs = designs.filter((other) => other !== design);
            // The link they pasted is theirs to keep, and still counts when the message is sent.
            body.value = [body.value, url].filter((part) => part.trim()).join('\n');
            body.dispatchEvent(new Event('input', { bubbles: true }));
            render();
            say(problem.message);
            if (problem.connect) {
                const link = document.createElement('a');
                link.href = problem.connect;
                link.className = 'ml-1 font-medium underline underline-offset-2';
                link.textContent = 'Connect Figma';
                error.append(link);
            }
        };

        const render = () => {
            const transfer = new DataTransfer();
            files.forEach((file) => transfer.items.add(file));
            input.files = transfer.files;
            if (docInput) {
                const docTransfer = new DataTransfer();
                docs.forEach((file) => docTransfer.items.add(file));
                docInput.files = docTransfer.files;
            }

            previews.querySelectorAll('img[src^="blob:"]').forEach((img) => URL.revokeObjectURL(img.src));
            previews.replaceChildren(...files.map((file, index) => {
                const item = document.createElement('li');
                item.className = 'relative';
                const img = document.createElement('img');
                img.src = URL.createObjectURL(file);
                img.alt = file.name;
                img.className = 'h-16 w-16 rounded-control object-cover object-top ring-1 ring-line';
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'absolute -right-1.5 -top-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-fg text-fg-inverse';
                remove.setAttribute('aria-label', `Remove ${file.name}`);
                remove.innerHTML = '<iconify-icon icon="lucide:x" class="text-xs"></iconify-icon>';
                remove.addEventListener('click', () => {
                    files.splice(index, 1);
                    say('');
                    render();
                });
                item.append(img, remove);
                return item;
            }), ...docs.map((file, index) => {
                const item = document.createElement('li');
                item.className = 'inline-flex h-8 max-w-[16rem] items-center gap-1.5 rounded-control border border-line bg-surface pl-2 pr-1 font-mono text-xs text-fg-muted';
                item.innerHTML = '<iconify-icon icon="lucide:paperclip" class="flex-shrink-0 text-xs" aria-hidden="true"></iconify-icon>';
                const name = document.createElement('span');
                name.className = 'truncate';
                name.textContent = file.name;
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-control hover:bg-subtle hover:text-fg';
                remove.setAttribute('aria-label', `Remove ${file.name}`);
                remove.innerHTML = '<iconify-icon icon="lucide:x" class="text-xs"></iconify-icon>';
                remove.addEventListener('click', () => {
                    docs.splice(index, 1);
                    say('');
                    render();
                });
                item.append(name, remove);
                return item;
            }), ...designs.map((design) => design.chip));
            // Kept out of the area while there is nothing to show, so it hides itself.
            if (files.length || docs.length || designs.length) slot.append(previews);
            else previews.remove();
            syncSend();
        };

        const add = (incoming) => {
            const problems = [];
            for (const original of incoming) {
                // Pasted screenshots arrive as "image.png"; give them a name people recognise.
                const file = original.name && original.name !== 'image.png'
                    ? original
                    : new File([original], `screenshot-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-')}.${original.type.split('/')[1] || 'png'}`, { type: original.type });
                if (isDoc(file)) {
                    if (file.size > maxDocBytes) problems.push(`${file.name} is larger than ${Math.round(maxDocBytes / 1024)} KB. Attach the part that matters.`);
                    else if (docs.length >= maxDocs) problems.push(`Attach up to ${maxDocs} files to one message.`);
                    else docs.push(file);
                } else if (file.type.startsWith('video/')) {
                    problems.push(`${file.name} is a recording. Pilot takes screenshots only.`);
                } else if (!TYPES.includes(file.type)) {
                    problems.push(`${file.name} is not a PNG, JPEG, GIF or WebP image.`);
                } else if (file.size > maxBytes) {
                    problems.push(`${file.name} is larger than ${Math.round(maxBytes / 1024 / 1024)} MB.`);
                } else if (files.length >= maxImages) {
                    problems.push(`Attach up to ${maxImages} screenshots to one message.`);
                    break;
                } else {
                    files.push(file);
                }
            }
            say(problems.join(' '));
            render();
        };

        input.addEventListener('change', () => {
            const picked = [...input.files];
            files = [];
            add(picked);
        });
        docInput?.addEventListener('change', () => {
            const picked = [...docInput.files];
            docs = [];
            add(picked);
        });

        body.addEventListener('paste', (event) => {
            const pasted = [...(event.clipboardData?.files ?? [])];
            if (pasted.length) {
                event.preventDefault();
                add(pasted);
                return;
            }
            const text = (event.clipboardData?.getData('text/plain') ?? '').trim();
            if (form.dataset.designUrl && FIGMA_LINK.test(text)) {
                event.preventDefault();
                if (designs.length >= Number(form.dataset.maxDesigns)) say(`Add up to ${form.dataset.maxDesigns} designs to one message.`);
                else openDesign(text);
            }
        });

        form.addEventListener('dragover', (event) => {
            if ([...event.dataTransfer.types].includes('Files')) {
                event.preventDefault();
                form.dataset.dragging = '';
            }
        });
        form.addEventListener('dragleave', (event) => {
            if (!form.contains(event.relatedTarget)) delete form.dataset.dragging;
        });
        form.addEventListener('drop', (event) => {
            if (!event.dataTransfer.files.length) return;
            event.preventDefault();
            delete form.dataset.dragging;
            add([...event.dataTransfer.files]);
        });

        form.addEventListener('submit', (event) => {
            // The shared composer refuses a second send while the first is loading; just don't show it twice.
            if ('sending' in form.dataset) return;
            if (opening()) {
                event.preventDefault();
                say('Wait a moment for the design to open, or take it out.');
                return;
            }
            // Fix and push needs no words: pressing it is the go-ahead, and the server fills in the message.
            if (!event.submitter?.hasAttribute('data-fix-and-push') && !body.value.trim() && !files.length && !docs.length && !designs.length) {
                event.preventDefault();
                say(EMPTY);
                body.focus();
                return;
            }
            showSending(form, body.value, files, designs);
        });

        // Edit on a waiting message brings its words and attachments back here. They are fetched before the message is taken
        // out of the queue, so a dropped connection can't lose them.
        document.addEventListener('submit', async (event) => {
            const edit = event.target.closest('form[data-edit-waiting]');
            if (!edit || !form.isConnected) return;
            event.preventDefault();
            if ('busy' in edit.dataset) return;
            edit.dataset.busy = '';

            const message = edit.closest('[data-waiting-message]');
            const text = message.querySelector('[data-waiting-body]')?.textContent ?? '';
            const attached = [...message.querySelectorAll('[data-attachment]:not([data-attachment="design"])')];
            const returned = form.dataset.designUrl ? [...message.querySelectorAll('[data-attachment="design"]')].map((item) => ({
                id: item.dataset.designId,
                name: item.querySelector('[data-design-name]').textContent,
                file: item.querySelector('[data-design-file]').textContent,
                image: item.querySelector('img')?.src ?? '',
            })) : [];
            const count = (kind) => attached.filter((link) => link.dataset.attachment === kind).length;
            try {
                if (files.length + count('image') > maxImages || docs.length + count('file') > maxDocs) {
                    say('There isn\'t room for that message\'s attachments. Take some out of the message box first.');
                    return;
                }
                const fetched = await Promise.all(attached.map(async (link) => {
                    const response = await fetch(link.href);
                    if (!response.ok) throw new Error('attachment');
                    const blob = await response.blob();
                    return new File([blob], link.dataset.filename, { type: blob.type.split(';')[0] });
                }));
                const response = await fetch(edit.action, { method: 'POST', body: new FormData(edit), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (response.status !== 204) {
                    say(response.status === 409 ? await response.text() : 'That message could not be taken back. Reload the page and try again.');
                    return;
                }
                message.remove();
                say('');
                body.value = [text, body.value].filter((part) => part.trim()).join('\n\n');
                if (fetched.length) add(fetched);
                returned.forEach(addDesign);
                body.dispatchEvent(new Event('input', { bubbles: true }));
                body.focus();
                body.setSelectionRange(text.length, text.length);
            } catch {
                say('That message could not be taken back. Check your connection and try again.');
            } finally {
                delete edit.dataset.busy;
            }
        });

        // As designed, Send can't be pressed with nothing to send, and while Pilot writes a change an empty box offers
        // Stop in Send's place. Without scripts both stay, and the server checks.
        const send = form.querySelector('[data-lifna-composer-send]');
        const stop = form.querySelector('[data-composer-stop]');
        syncSend = () => {
            const empty = !body.value.trim() && !files.length && !docs.length && !designs.length;
            if (send && !('sending' in form.dataset)) send.disabled = empty || opening();
            if (stop && send) {
                // A class, not the hidden attribute: the buttons' own display class would win over it. Once Pilot has
                // finished, task-chat.js takes Stop away and Send stays.
                stop.classList.toggle('hidden', !empty);
                send.classList.toggle('hidden', empty && stop.isConnected);
            }
        };
        syncSend();

        body.addEventListener('input', () => {
            if (body.value.trim() && error?.textContent === EMPTY) say('');
            syncSend();
        });

        // Coming back with the browser's Back button restores the page as it was, mid-send. The shared
        // composer makes the form ready again; the message shown while sending goes, and its words and attachments are
        // back in the box.
        window.addEventListener('pageshow', () => {
            document.querySelectorAll('[data-sending-message]').forEach((message) => message.remove());
            form.querySelector('[data-sending-box]')?.remove();
            body.style.display = '';
            slot.style.display = '';
        });
    });
}

// The message shows in the chat as soon as it is sent, rather than once the server has stored it
// and the page has reloaded.
function showSending(form, text, files, designs = []) {
    const template = form.querySelector('template[data-sending-template]');
    const chat = document.getElementById('task-chat');
    if (!template || !chat) return;

    const message = template.content.firstElementChild.cloneNode(true);
    const body = message.querySelector('[data-sending-body]');
    if (text.trim()) body.textContent = text.trim();
    else body.remove();
    message.querySelector('[data-sending-images]').replaceChildren(...files.map((file) => {
        const img = document.createElement('img');
        img.src = URL.createObjectURL(file);
        img.alt = file.name;
        img.className = 'h-32 w-auto max-w-[16rem] rounded-card object-cover object-top ring-1 ring-line';
        return img;
    }), ...designs.map((design) => {
        const img = document.createElement('img');
        img.src = design.image;
        img.alt = design.name;
        img.className = 'h-32 w-auto max-w-[16rem] rounded-card object-cover object-top ring-1 ring-line';
        return img;
    }));
    chat.append(message);
    showEmptyBox(form);
    // Scrolls the conversation only: scrollIntoView would also move the page while a phone's keyboard is open.
    const thread = chat.closest('[data-task-thread]');
    if (thread) thread.scrollTop = thread.scrollHeight;
}

// The message is in the chat now, so the box looks empty. Its text and files are only hidden, never cleared: the browser
// is still sending them, and they have to be there if sending fails and the person goes back.
function showEmptyBox(form) {
    const body = form.querySelector('textarea[name="body"]');
    const empty = body.cloneNode();
    empty.removeAttribute('id');
    empty.removeAttribute('name');
    empty.value = '';
    empty.readOnly = true;
    empty.dataset.sendingBox = '';
    empty.setAttribute('aria-label', 'Message Pilot');
    body.after(empty);
    if (document.activeElement === body) empty.focus({ preventScroll: true });
    body.style.display = 'none';
    form.querySelector('[data-lifna-composer-attachments]').style.display = 'none';
}
