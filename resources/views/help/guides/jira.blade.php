<p>Pilot works with Jira Cloud. Once Jira is linked, you can pick up tickets as tasks, let Pilot pick them up by itself, and have Pilot move tickets on as the work progresses.</p>

<h2>Connect your Jira site</h2>
<ol>
    <li>An owner or admin opens <strong>Settings</strong>, <strong>Integrations</strong>, <strong>Jira</strong>, chooses <strong>Connect Jira</strong>, then signs in with Atlassian. If they can open more than one Jira site, they choose the team's site.</li>
    <li>Everyone else opens the same page and chooses <strong>Link my Atlassian account</strong>. Pilot searches Jira as you, so you only ever see tickets your own Jira account can see.</li>
</ol>
<p>Pilot stores the sign-in Atlassian gives it, encrypted, and never sees your Atlassian password. If you revoke Pilot in your Atlassian account, Pilot unlinks you and asks you to link again.</p>

<h2>Link Jira projects to your repositories</h2>
<p>In <strong>Settings</strong>, <strong>Repository defaults</strong>, under <strong>Linked Jira projects</strong>, owners and admins choose <strong>Add a Jira project</strong>, and what Pilot does with its tickets:</p>
<dl>
    @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
        <div><dt>{{ $label }}</dt><dd>{{ \App\Models\JiraProjectLink::PURPOSE_HINTS[$value] }}</dd></div>
    @endforeach
</dl>
<p>A team might link its development project to build changes and its service desk to triage support. For each linked Jira project you can also save a label filter and hide statuses you never want to see on the Tickets tab.</p>

<h2>Pick up tickets automatically</h2>
<p>Turn on <strong>Pick up tickets automatically</strong> for a linked Jira project, and choose whether to start a task when a ticket gets the <code>{{ config('pilot.jira.pickup_label') }}</code> label or when it reaches a status you choose. Pilot checks every five minutes, up to {{ config('pilot.jira.pickup_per_run') }} tickets at a time, so a plan is waiting for approval when you next look. Tick <strong>Plan them overnight at half price</strong> to save on AI spend.</p>
<p>Pilot searches as the person who turned pickup on. If they leave the team or unlink Atlassian, pickup pauses and the settings page says why. A task someone deleted is not picked up again.</p>

<h2>Send tickets to the right repository</h2>
<p>Under <strong>Send tickets to a repository by label</strong>, list Jira labels against each repository. A ticket with one of those labels goes to that repository, whether it was picked up by hand or automatically. Tickets with none of the labels go to the repository you choose.</p>

<h2>Move tickets on as the task progresses</h2>
<p>Under <strong>Update the Jira ticket as the task moves on</strong>, choose a status for <strong>Picked up</strong> and for the <strong>Move to UAT button</strong>. Both start as <strong>Leave as it is</strong>. Pilot never moves a ticket on its own. When one is picked up it suggests the move, and someone accepts, changes or declines it on the task. Once a task has a pull request, people who can approve plans get a <strong>Move to UAT</strong> button on the task, which moves the ticket for testers and can post the plan's test steps. You can also have Pilot comment on the ticket with the pull request link.</p>
<p>Turn on <strong>Comment with the plan once someone approves it</strong> to post each plan as soon as it is approved. Approving is the go-ahead, so Pilot doesn't ask again, even in a workflow that suggests other updates. This and the test step comments start ticked when you link a Jira project. A project linked earlier keeps its own choice, so check it if plans aren't reaching your tickets.</p>
<p>Moves and comments are made as the person who picked the ticket up, and follow your Jira workflow's own rules. Pilot never moves a ticket backwards. If something can't be done, the task carries on and its chat says what didn't happen. To post a comment that's missing, open <strong>Task details</strong> and press <strong>Send to Jira</strong> under Ticket. That never changes the ticket's status, and comments already there aren't posted again. Pilot tells you what is on the ticket and what isn't. Test steps can go once someone is testing, including when that's you.</p>

<h2>Triage support tickets</h2>
<p>A ticket from a Jira project set to triage support becomes a triage task. The agent investigates it against the repository and drafts a reply: what it found, the likely cause, what else it needs from the reporter, and a suggested next step. Nothing is posted until someone who can approve plans edits the draft if needed and chooses <strong>Post to Jira</strong>. It's posted as them, and as an internal note on service desk tickets. If the ticket needs a code change, start a separate task.</p>

<h2>Files and links on tickets</h2>
<p>A task picked up from Jira lists the ticket's attachments under <strong>Files</strong> in Task details. Pilot keeps only each file's name, type and size. While replying, the agent can open a listed text, PDF, Word or image file of up to 10 MB to read it.</p>
