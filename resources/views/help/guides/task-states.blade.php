<p>Each task has a status, shown as a badge beside its title. In the sidebar and on the Overview, tasks are sorted by what they need: tasks that need you come first, with the reason in words, and each group shows how many need you. The task page also shows the steps the task has been through and what comes next.</p>

<h2>Statuses</h2>
<dl>
    <div><dt>Planning</dt><dd>The agent is reading the request and the repository. It may ask you questions.</dd></div>
    <div><dt>Plan ready for review</dt><dd>A plan is waiting for someone to approve it or ask for changes.</dd></div>
    <div><dt>Writing the change</dt><dd>The plan is approved and Pilot is writing the files. Nobody needs to do anything, so its dot in the sidebar pulses.</dd></div>
    <div><dt>Needs a retry</dt><dd>Writing the change failed. The chat says why; choose <strong>Try again</strong> when it's fixed.</dd></div>
    <div><dt>Pull request open</dt><dd>Pilot opened a pull request. Review it in GitHub.</dd></div>
    <div><dt>Changes requested</dt><dd>A reviewer asked for changes on GitHub. It stays this way until they review again, as on GitHub.</dd></div>
    <div><dt>Approved, test before merging</dt><dd>The pull request is approved, but the task's workflow tests before merging and no pass is recorded on the latest commit. Hand it to a tester from Task details.</dd></div>
    <div><dt>Being tested</dt><dd>Someone is testing the preview. Their result counts only for the commit they tested.</dd></div>
    <div><dt>Approved, ready to merge</dt><dd>A reviewer approved the pull request on GitHub, nobody has asked for changes, checks are not failing and, when the workflow tests first, testing passed on the latest commit. Merge it in GitHub when you're happy; Pilot never merges. If Pilot adds a commit, the approval and any test pass no longer count.</dd></div>
    <div><dt>Follow-up plan ready</dt><dd>The pull request is still open and the agent has a plan to answer a review or comment. It needs approval like any plan.</dd></div>
    <div><dt>Updating the pull request</dt><dd>Pilot is adding a commit to the open pull request.</dd></div>
    <div><dt>Merged</dt><dd>A person merged the pull request in GitHub. The task is done and leaves the sidebar.</dd></div>
    <div><dt>Merged, ready for testing</dt><dd>Merged under a workflow that tests after merging, or merged on GitHub before the testing the workflow required had passed. The task stays open until someone records a pass on the live site; a fail goes back to Pilot to fix.</dd></div>
    <div><dt>Closed without merging</dt><dd>The pull request was closed. The task leaves the sidebar but stays under <strong>All tasks</strong>.</dd></div>
</dl>
<p>Support triage tasks from Jira have their own statuses: <strong>Triaging</strong>, <strong>Comment ready</strong> when a draft reply is waiting to be reviewed, and <strong>Comment posted</strong> once someone has posted it to Jira.</p>

<h2>Needs you, working, in review</h2>
<ul>
    <li><strong>Needs you</strong> (amber dot): questions to answer, a plan or Jira comment to approve, a failed step to try again, or a pull request approved and ready to merge. Plans and comments only count for people who can approve them.</li>
    <li><strong>Working</strong> (pulsing purple dot): the agent is planning or writing the change.</li>
    <li><strong>In review</strong> (grey dot): a pull request is open on GitHub, waiting for reviewers.</li>
</ul>

<h2>Progress steps</h2>
<p>At the top of a task, Pilot shows each step: planning, plan review, building the change, the pull request, UAT sign-off and the merge. Each step shows who did it and when. A step marked <strong>Waiting on you</strong> has a button to take you straight to what needs doing, such as <strong>Answer the questions</strong>.</p>
<p>UAT sign-off comes before or after the merge, or is left out, depending on the workflow the repository follows. A task keeps the workflow it started with, even if someone changes it later. Recording sign-off in Pilot is coming soon.</p>
<p>For a Jira ticket, Pilot checks the ticket's status and assignee every few minutes and whenever you open the task. When the ticket is in UAT, the UAT step shows its Jira status and who it is assigned to. When it is assigned to someone else and its pull request is open, the sidebar shows <strong>With</strong> and their name and lists it under other tasks instead of asking you to review or merge it. Questions, plans and failed steps still need the team.</p>

<h2>What's waiting on me?</h2>
<p>The <strong>Needs you</strong> card on the Overview lists every task with questions to answer, plans to approve, Jira comments to post, failed steps or pull requests ready to merge, across all your repositories. Everything else is grouped below under <strong>In progress</strong>.</p>
<p>If a task you picked up or were added to has needed you for 10 minutes, Pilot emails you once about it, so nothing is sent if you've already dealt with it. Approved pull requests aren't emailed, because GitHub already tells you. You can turn these emails off under <strong>Your account</strong>.</p>

<h2>Working on a task together</h2>
<p>The <strong>People</strong> card on a task shows who started it or picked it up. To bring a teammate in, choose <strong>Add person</strong> beside Send, or <strong>Add someone</strong> on the People card. They get an email, and can chat with the agent and answer its questions on that task. Anyone on the task, and team owners and admins, can add people or take them off, and you can take yourself off a task at any time.</p>
<p>You can also type <strong>@</strong> in the chat box and pick a teammate, then say what you'd like them to do. The message becomes a note: it shows in the chat, it's emailed to everyone you mentioned, and anyone not yet on the task is added. The agent never sees notes, so send it a separate message if it needs to act.</p>
<p>Owners, admins, developers and reviewers can be added. A reviewer you add can chat and answer questions on that task only, so a client can help without taking a paid seat. Viewers can't be added. Being on a task doesn't let someone approve its plan: that stays with the team's approvers. Jira updates still go out as the person who picked the ticket up.</p>
