<p>Each task has a status, shown as a badge on the project page and the Overview, and as a coloured dot beside the task in the sidebar. The task page also shows the steps the task has been through and what comes next.</p>

<h2>Statuses</h2>
<dl>
    <div><dt>Planning</dt><dd>The agent is reading the request and the repository. It may ask you questions.</dd></div>
    <div><dt>Plan ready for review</dt><dd>A plan is waiting for someone to approve it or ask for changes.</dd></div>
    <div><dt>Writing the change</dt><dd>The plan is approved and Pilot is writing the files. Nobody needs to do anything, so the dot pulses.</dd></div>
    <div><dt>Needs a retry</dt><dd>Writing the change failed. The chat says why; choose <strong>Try again</strong> when it's fixed.</dd></div>
    <div><dt>Pull request open</dt><dd>Pilot opened a pull request. Review it in GitHub.</dd></div>
    <div><dt>Follow-up plan ready</dt><dd>The pull request is still open and the agent has a plan to answer a review or comment. It needs approval like any plan.</dd></div>
    <div><dt>Updating the pull request</dt><dd>Pilot is adding a commit to the open pull request.</dd></div>
    <div><dt>Merged</dt><dd>A person merged the pull request in GitHub. The task is done and leaves the sidebar.</dd></div>
    <div><dt>Closed without merging</dt><dd>The pull request was closed. The task leaves the sidebar but stays on the project page.</dd></div>
</dl>
<p>Support triage tasks from Jira have their own statuses: <strong>Triaging</strong>, <strong>Comment ready</strong> when a draft reply is waiting to be reviewed, and <strong>Comment posted</strong> once someone has posted it to Jira.</p>

<h2>What the colours mean</h2>
<ul>
    <li><strong>Amber</strong>: waiting on a person, such as a plan or comment to review.</li>
    <li><strong>Purple</strong>: the agent is working.</li>
    <li><strong>Green</strong>: a pull request is open or a comment is posted.</li>
    <li><strong>Red</strong>: something failed and needs a retry.</li>
    <li><strong>Grey</strong>: finished.</li>
</ul>

<h2>Progress steps</h2>
<p>At the top of a task, Pilot shows each step: planning, plan review, building the change, the pull request, UAT sign-off and the merge. Each step shows who did it and when. A step marked <strong>Waiting on you</strong> has a button to take you straight to what needs doing, such as <strong>Answer the questions</strong>.</p>
<p>UAT sign-off comes before or after the merge, or is left out, depending on the workflow the repository follows. A task keeps the workflow it started with, even if someone changes it later. Recording sign-off in Pilot is coming soon.</p>

<h2>What's waiting on me?</h2>
<p>The <strong>Waiting on you</strong> card on the Overview lists every task with questions to answer, plans to approve or Jira comments to post, across all your projects.</p>

<h2>Working on a task together</h2>
<p>The <strong>People</strong> card on a task shows who started it or picked it up. To bring a teammate in, choose them under <strong>Add someone</strong>. They get an email, and can chat with the agent and answer its questions on that task. Anyone on the task, and team owners and admins, can add people or take them off, and you can take yourself off a task at any time.</p>
<p>Owners, admins, developers and reviewers can be added. A reviewer you add can chat and answer questions on that task only, so a client can help without taking a paid seat. Viewers can't be added. Being on a task doesn't let someone approve its plan: that stays with the team's approvers. Jira updates still go out as the person who picked the ticket up.</p>
