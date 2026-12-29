<p>Most tasks start from a ticket someone has already written. Pilot can pick up Jira tickets, GitHub issues and GitLab issues, or you can describe the work yourself.</p>

<h2>Pick up a ticket</h2>
<ol>
    <li>Choose <strong>New task</strong> at the top of the sidebar. It opens on <strong>Pick up a ticket</strong>, with the tickets assigned to you.</li>
    <li>Choose one, or search by title, number (such as SHOP-12 or #7) or a pasted link. A link opens its ticket straight away.</li>
    <li>Check its status, assignee and repositories, then choose <strong>Pick up and start planning</strong>. The page says first whether Pilot will suggest moving the ticket in Jira.</li>
</ol>
<p>The task keeps the ticket's key and a link back to it, and Pilot brings in the ticket's description, files and links. If the ticket is already a task, Pilot offers to open that task instead of starting another.</p>
<p>Only the sources your team has connected are shown. If none is, <strong>New task</strong> goes straight to describing the work.</p>
<p>If you haven't linked an account yet, <strong>Pick up a ticket</strong> shows buttons to link one, and brings you back once it's linked. You can still search or paste a link to a GitHub or GitLab issue without linking.</p>

<h2>Tickets you can pick up</h2>
<p>You see tickets your own accounts can see. Owners and admins can also search and pick up Jira tickets assigned to other people, once they are reassigned or unassigned. A ticket that is done, in review or in testing has to be moved back in Jira first.</p>
<p>To see GitHub issues assigned to you, link your GitHub account under <strong>Settings</strong>, <strong>Your account</strong>.</p>

<h2>All your tickets in one list</h2>
<p>The Overview, <strong>Tickets</strong> and <strong>New task</strong> show tickets the same way. A ticket you can start has <strong>Pick up</strong>, which shows you its repository first. A ticket that is already a task has <strong>Open task</strong>. Any other says why it can't be picked up.</p>
<p>On <strong>Tickets</strong>, open <strong>Filters</strong> to choose a status, label or repository, or to hide tickets already picked up. A Jira ticket with no suggested repository is shown whichever repository you choose.</p>

<h2>Which repository a ticket goes to</h2>
<p>A GitHub or GitLab issue goes to its own repository, and you can add others. For a Jira ticket, Pilot suggests a repository when your team has set labels or a default for it. Change it, or add more, before you pick the ticket up.</p>

<h2>Plan overnight at half price</h2>
<p>Tick <strong>Plan overnight at half price</strong> under <strong>Advanced options</strong> when you start a task, or choose it from the menu beside <strong>Pick up</strong> in a ticket list. The agent's first reply goes through Anthropic's batch service, which costs half as much. It is usually ready within a few hours, and always within a day. While you wait, <strong>Reply now</strong> in the task chat gets an answer straight away at the normal price.</p>

<h2>Writing a task yourself</h2>
<p>If the work isn't in a ticket, choose <strong>New task</strong>, then <strong>Describe a new task</strong>. Say what needs doing in plain words. A title is optional: Pilot suggests one.</p>
<p>To track it with the rest of your tickets, open <strong>Source</strong> in the task's details and create a Jira ticket, or a GitHub or GitLab issue. Pilot writes the description from the conversation and plan so far, and you can change it before it's created.</p>

<h2>Tickets Pilot picks up on its own</h2>
<p>A team can have Pilot pick up Jira tickets automatically when they get a label or reach a status. See <a href="{{ route('help.show', 'jira') }}">Link Jira</a>.</p>

<h2>Tickets planned overnight</h2>
<p>A team can have Pilot plan its Jira tickets in To Do each night, so a plan is waiting when someone picks a ticket up. These tickets show <strong>Plan ready</strong>, <strong>Planning overnight</strong> or <strong>Needs design</strong> beside the ticket. Choose those words to read the plan, or <strong>Pick up</strong> to make it yours: the plan comes with it, and you can approve it or ask for changes as usual. Nobody can approve the plan or chat with the agent until someone picks the ticket up. If Claude thinks a ticket needs design before it can be built, it says what needs designing instead of writing a plan.</p>
