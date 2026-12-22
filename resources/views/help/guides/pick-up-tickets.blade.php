<p>Most tasks start from a ticket someone has already written. Pilot can pick up Jira tickets and GitHub issues, or you can write a task yourself.</p>

<h2>The Tickets tab</h2>
<p>On <strong>Repositories</strong>, open the menu beside a repository and choose <strong>Pick up a ticket</strong> to see Jira tickets and GitHub issues in one list. Choose <strong>Pick up</strong> beside a ticket to start a task from it. The task keeps the ticket's key and a link back to it, and Pilot brings in the ticket's description, files and links.</p>
<p>You can filter the list:</p>
<ul>
    <li><strong>Source</strong>: Jira, GitHub or both.</li>
    <li><strong>Show</strong>: tickets assigned to you, or everyone's tickets.</li>
    <li><strong>Status</strong> and <strong>Label</strong>, using your Jira project's own statuses.</li>
    <li><strong>Hide tickets already picked up</strong>, so you only see what's new.</li>
</ul>
<p>Choose a Jira ticket's title to preview it without leaving Pilot. Tickets that are already tasks show the task's status instead of a <strong>Pick up</strong> button.</p>

<h2>Only Jira or only GitHub</h2>
<p><strong>Pick up → Jira ticket</strong> and <strong>Pick up → GitHub issue</strong> list one source at a time, with more filters, such as the current sprint for Jira.</p>
<p>To see GitHub issues assigned to you, Pilot needs your GitHub username. Enter it on the Tickets tab, or link your GitHub account under <strong>Settings</strong>, <strong>Account</strong> to confirm it with GitHub.</p>

<h2>Which repository a ticket goes to</h2>
<p>A ticket is sent to the repository you choose on the Tickets tab. If your team has set Jira labels for repositories, a ticket with one of those labels goes to that repository instead.</p>

<h2>Plan overnight at half price</h2>
<p>Choose <strong>Overnight</strong> instead of <strong>Pick up</strong>, or tick <strong>Plan overnight at half price</strong> on a new task. The agent's first reply goes through Anthropic's batch service, which costs half as much. It is usually ready within a few hours, and always within a day. While you wait, <strong>Reply now</strong> in the task chat gets an answer straight away at the normal price.</p>

<h2>Writing a task yourself</h2>
<p>If the work isn't in Jira or GitHub, choose <strong>Write a task instead</strong> or <strong>New task</strong>. Describe what needs doing in plain words. A title is optional: Pilot suggests one.</p>

<h2>Tickets Pilot picks up on its own</h2>
<p>A team can have Pilot pick up Jira tickets automatically when they get a label or reach a status. See <a href="{{ route('help.show', 'jira') }}">Link Jira</a>.</p>

<h2>Tickets planned overnight</h2>
<p>A team can have Pilot plan its Jira tickets in To Do each night, so a plan is waiting when someone picks a ticket up. These tickets show <strong>Plan ready</strong>, <strong>Planning overnight</strong> or <strong>Needs design</strong> on the Tickets tab. Choose <strong>View</strong> to read the plan, or <strong>Pick up</strong> to make it yours: the plan comes with it, and you can approve it or ask for changes as usual. Nobody can approve the plan or chat with the agent until someone picks the ticket up. If Claude thinks a ticket needs design before it can be built, it says what needs designing instead of writing a plan.</p>
