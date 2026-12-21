import { addCollection } from 'iconify-icon';
import lucide from 'virtual:lucide-icons';
import { initAddPerson } from './add-person';
import { initMentions } from './mentions';
import { initQuestionCards } from './question-card';
import { initTaskChat } from './task-chat';
import { initTaskWorkspace } from './task-workspace';
import { initChatComposer } from './chat-composer';
import { initTicketPreview } from './ticket-preview';
import { initAttachmentPreview } from './attachment-preview';
import { initFormErrors } from './form-errors';
import { initNavigation, initSubmitOnChange } from './navigation';
import { initLazyFragments } from './lazy-fragment';
import { initConfirm } from './confirm';
import { initCopy } from './copy';
import { initWorkflowBuilder } from './workflow-builder';
import { initStartTask } from './start-task';
import { initLogViewer } from './log-viewer';

// Icons are bundled so browsers never call the public Iconify API: self-hosted
// installs must not make outbound requests the operator didn't configure.
addCollection(lucide);

initConfirm();
initCopy();
initNavigation();
initSubmitOnChange();
initTaskChat();
initTaskWorkspace();
initChatComposer();
initTicketPreview();
initAttachmentPreview();
initQuestionCards();
initAddPerson();
initMentions();
initFormErrors();
initLazyFragments();
initWorkflowBuilder();
initStartTask();
initLogViewer();

// A dialog whose form was refused opens again on the reload, so the errors are seen where they were made.
document.querySelectorAll('dialog[data-open-on-load]').forEach((dialog) => window.lifnaOpenDialog?.(dialog.id));

// A link or redirect to a folded section (such as /settings/repository-defaults#hosting after a save) opens it.
const openTarget = () => {
    const target = location.hash.length > 1 ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
    const disclosure = target?.closest('details');
    if (disclosure && !disclosure.open) {
        disclosure.open = true;
        target.scrollIntoView({ block: 'start' });
    }
};
openTarget();
window.addEventListener('hashchange', openTarget);

// Stand-in for lifna-ui's password-input behaviour (Lifnaio/lifna-ui#13). Delete once a lifna-ui release has it,
// or the button would toggle twice.
document.addEventListener('click', (event) => {
    const reveal = event.target.closest?.('[data-lifna-password-toggle]');
    const field = reveal && document.getElementById(reveal.getAttribute('aria-controls'));
    if (!field) return;
    const shown = field.type === 'password';
    field.type = shown ? 'text' : 'password';
    reveal.setAttribute('aria-pressed', String(shown));
    const word = reveal.querySelector('[data-lifna-password-word]');
    if (word) word.textContent = shown ? 'Hide' : 'Show';
});
