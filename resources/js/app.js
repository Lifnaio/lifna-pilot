import { addCollection } from 'iconify-icon';
import lucide from 'virtual:lucide-icons';
import { initNotifications } from '@lifnaio/ui/notifications';
import { initAddPerson } from './add-person';
import { initMentions } from './mentions';
import { initQuestionCards } from './question-card';
import { initTaskChat } from './task-chat';
import { initTaskWorkspace } from './task-workspace';
import { initChatComposer } from './chat-composer';
import { initDesigns } from './designs';
import { initTicketPreview } from './ticket-preview';
import { initDeployLogs } from './deploy-logs';
import { initAttachmentPreview } from './attachment-preview';
import { initFormErrors } from './form-errors';
import { initNeedsYou } from './needs-you';
import { initNavigation, initSubmitOnChange } from './navigation';
import { initSidebarGroups } from './sidebar-groups';
import { initThemeMenu } from './theme-menu';
import { initGlobalSearch } from './global-search';
import { initLazyFragments } from './lazy-fragment';
import { initConfirm } from './confirm';
import { initCopy } from './copy';
import { initWorkflowBuilder, initWorkflowSummary } from './workflow-builder';
import { initWorkflowJira } from './workflow-jira';
import { initStartTask } from './start-task';
import { initTicketSearch } from './ticket-search';
import { initJiraSettings } from './jira-settings';
import { initProfileForm } from './profile-form';

// Icons are bundled so browsers never call the public Iconify API: self-hosted
// installs must not make outbound requests the operator didn't configure.
addCollection(lucide);

initConfirm();
initCopy();
// First, because designs and deploy logs open on this page and the navigation bar is for clicks that leave it.
initDesigns();
initDeployLogs();
initNavigation();
initSubmitOnChange();
initSidebarGroups();
initThemeMenu();
initGlobalSearch();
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
initWorkflowJira();
initWorkflowBuilder();
initWorkflowSummary();
initStartTask();
initTicketSearch();
initJiraSettings();
initProfileForm();
initNeedsYou();
const notifications = initNotifications();
// The icon's number is asked for at the same moment as the bell, so the two agree.
document.addEventListener('pilot:settled', () => notifications?.sync({ now: true }).catch(() => {}));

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
