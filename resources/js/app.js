import { addCollection } from 'iconify-icon';
import lucide from 'virtual:lucide-icons';
import { initAddPerson } from './add-person';
import { initMentions } from './mentions';
import { initSidebar } from './sidebar';
import { initQuestionCards } from './question-card';
import { initTaskChat } from './task-chat';
import { initChatComposer } from './chat-composer';
import { initTicketPreview } from './ticket-preview';
import { initFormErrors } from './form-errors';
import { initNavigation } from './navigation';
import { initLazyFragments } from './lazy-fragment';
import { initCodeInputs } from './code-input';
import { initConfirm } from './confirm';
import { initCopy } from './copy';

// Icons are bundled so browsers never call the public Iconify API: self-hosted
// installs must not make outbound requests the operator didn't configure.
addCollection(lucide);

initConfirm();
initCopy();
initNavigation();
initCodeInputs();
initSidebar();
initTaskChat();
initChatComposer();
initTicketPreview();
initQuestionCards();
initAddPerson();
initMentions();
initFormErrors();
initLazyFragments();
