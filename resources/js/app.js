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
import { initCodeInputs } from './code-input';
import { initConfirm } from './confirm';
import { initCopy } from './copy';
import { initWorkflowBuilder } from './workflow-builder';
import { initStartTask } from './start-task';

// Icons are bundled so browsers never call the public Iconify API: self-hosted
// installs must not make outbound requests the operator didn't configure.
addCollection(lucide);

initConfirm();
initCopy();
initNavigation();
initSubmitOnChange();
initCodeInputs();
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

// A dialog whose form was refused opens again on the reload, so the errors are seen where they were made.
document.querySelectorAll('dialog[data-open-on-load]').forEach((dialog) => window.lifnaOpenDialog?.(dialog.id));
