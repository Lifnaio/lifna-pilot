<p>Pilot works with Jira Cloud. Once Jira is linked, you can pick up tickets as tasks, let Pilot pick them up by itself, and have Pilot move tickets on as the work progresses.</p>

<h2>Connect your Jira site</h2>
<ol>
    <li>An owner or admin opens <strong>Settings</strong>, <strong>Integrations</strong>, <strong>Jira</strong>, chooses <strong>Connect Jira</strong>, then signs in with Atlassian. If they can open more than one Jira site, they choose the team's site.</li>
    <li>Everyone else opens the same page and chooses <strong>Link my Atlassian account</strong>. Pilot searches Jira as you, so you only ever see tickets your own Jira account can see.</li>
</ol>
<p>Pilot stores the sign-in Atlassian gives it, encrypted, and never sees your Atlassian password. If you revoke Pilot in your Atlassian account, Pilot unlinks you and asks you to link again.</p>

<h2>Connect Jira projects to your repositories</h2>
<p>On the same page, owners and admins choose <strong>Connect a Jira project</strong>, search for it by name or key, and choose the repository its tickets go to. The list then shows the repository and workflow each project ends up with. Open a project to change it. Under <strong>Advanced</strong>, choose what Pilot does with its tickets:</p>
<dl>
    @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
        <div><dt>{{ $label }}</dt><dd>{{ \App\Models\JiraProjectLink::PURPOSE_HINTS[$value] }}</dd></div>
    @endforeach
</dl>
<p>A team might link its development project to build changes and its service desk to triage support. Each project's page shows what it is set to do, one line per setting. Open a line to change it, then press <strong>Save</strong>. Other projects aren't affected. Under <strong>Which tickets</strong> you can save a label filter and hide statuses you never want to see on the Tickets tab.</p>

<h2>Pick up tickets automatically</h2>
<p>Under <strong>Automatic pick-up</strong>, tick <strong>Pick up tickets automatically</strong>, and choose whether to start a task when a ticket gets the <code>{{ config('pilot.jira.pickup_label') }}</code> label or when it reaches a status you choose. Pilot checks every five minutes, up to {{ config('pilot.jira.pickup_per_run') }} tickets at a time, so a plan is waiting for approval when you next look. The label filter under <strong>Which tickets</strong> doesn't apply here, but hidden statuses do. To save on AI spend, open <strong>Advanced</strong>, <strong>Overnight planning</strong> and tick <strong>Tickets Pilot picks up automatically</strong>.</p>
<p>Pilot searches as the person who turned pickup on. If they leave the team or unlink Atlassian, pickup pauses and the settings page says why. A task someone deleted is not picked up again.</p>

<h2>Send tickets to the right repository</h2>
<p>Each Jira project's page says which repository its tickets go to. To send tickets with a certain label somewhere else, open <strong>Advanced routing rules</strong> on the Jira page and choose <strong>Add rule</strong>. Labels are checked first, then the Jira project, then the team's default repository. It works the same whether a ticket is picked up by hand or automatically.</p>

<h2>Move tickets on as the task progresses</h2>
<p>A workflow decides what happens to a ticket at each step. In <strong>Settings</strong>, <strong>Workflows</strong>, open the workflow and choose <strong>Edit</strong> beside <strong>Jira tickets</strong>. Everything about Jira is in that one step, one line for each moment. Open a moment to choose whether the ticket moves, to which status, and whether Pilot comments. One choice covers every Jira project, and a project that needs its own can have it. When a ticket is picked up, the workflow can also assign it to whoever picked it up.</p>
<p>For each moment, choose <strong>Ask me first</strong> or <strong>Do it automatically</strong>. Asking puts the update on the task for someone to accept, change or decline. If a ticket has been moved somewhere the workflow doesn't expect, Pilot always asks. Moving a ticket to UAT happens when someone presses <strong>Move to UAT</strong> on the task.</p>
<p>The last step follows an example ticket from pickup to done, so you can see what Pilot, people and Jira each do. <strong>Check these moves in Jira</strong> says whether your Jira workflow allows each move. Nothing there changes a ticket. Tasks already under way keep the version of the workflow they started with.</p>
<p>Jira projects set to triage support keep their two moves on the project's own page, under <strong>Advanced</strong>, <strong>Updates to Jira</strong>.</p>
<p>Moves and comments are made as the person who picked the ticket up, and follow your Jira workflow's own rules. Pilot never moves a ticket backwards. If something can't be done, the task carries on and its chat says what didn't happen. To post a comment that's missing, open <strong>Task details</strong> and press <strong>Send to Jira</strong> under Ticket. That never changes the ticket's status, and comments already there aren't posted again. Pilot tells you what is on the ticket and what isn't. Test steps can go once someone is testing, including when that's you.</p>

<h2>Triage support tickets</h2>
<p>A ticket from a Jira project set to triage support becomes a triage task. The agent investigates it against the repository and drafts a reply: what it found, the likely cause, what else it needs from the reporter, and a suggested next step. Nothing is posted until someone who can approve plans edits the draft if needed and chooses <strong>Post to Jira</strong>. It's posted as them, and as an internal note on service desk tickets. If the ticket needs a code change, start a separate task.</p>

<h2>Files and links on tickets</h2>
<p>A task picked up from Jira lists the ticket's attachments under <strong>Files</strong> in Task details. Pilot keeps only each file's name, type and size. While replying, the agent can open a listed text, PDF, Word or image file of up to 10 MB to read it.</p>
