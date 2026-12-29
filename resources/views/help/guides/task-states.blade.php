<p>Each task shows one status under its title. In the sidebar and on the Overview, tasks are sorted by what they need: tasks that need you come first, with the reason in words, and each group shows how many need you. Task details also shows the steps the task has been through and what comes next.</p>

<h2>Statuses</h2>
<dl>
    <div><dt>Planning</dt><dd>The agent is reading the request and the repository. It may ask you questions.</dd></div>
    <div><dt>Plan ready for review</dt><dd>A plan is waiting for someone to approve it or ask for changes.</dd></div>
    <div><dt>Writing the change</dt><dd>The plan is approved and Pilot is writing the files. Nobody needs to do anything, so its dot in the sidebar pulses.</dd></div>
    <div><dt>Needs a retry</dt><dd>Writing the change failed, or someone pressed Stop. The chat says which and why; choose <strong>Try again</strong> when it's fixed.</dd></div>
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

<h2>Who has the task</h2>
<ul>
    <li><strong>Needs you</strong> (amber dot): questions to answer, a reply from Pilot that needs yours, a plan or Jira comment to approve, a failed step to try again, or a pull request approved and ready to merge. Plans and comments only count for people who can approve them.</li>
    <li><strong>Pilot is working</strong> (pulsing purple dot): the agent is planning or writing the change.</li>
    <li><strong>With someone else</strong>: a pull request waiting for reviewers, testing or a ticket a teammate has, or a plan only an approver can approve.</li>
    <li><strong>Done</strong> (green dot): merged, closed or answered. Nothing is left for anyone to do.</li>
</ul>

<h2>Progress steps</h2>
<p><strong>Stage</strong>, at the top of Task details, shows where the task is: Plan, Implement, Awaiting feedback or Done. Open the workflow's name to see each step, who did it and when. When a step is waiting on you, <strong>Open</strong> takes you straight to what needs doing.</p>
<p>Testing comes before or after the merge, or is left out, depending on the workflow the repository follows. A task keeps the workflow it started with, even if someone changes it later. See <a href="{{ route('help.show', 'testing') }}">Testing a change</a>.</p>
<p>For a Jira ticket, Pilot checks the ticket's status and assignee every few minutes and whenever you open the task. When the ticket is in UAT, the testing step shows its Jira status and who it is assigned to. When it is assigned to someone else and its pull request is open, the sidebar shows <strong>With</strong> and their name and lists it under <strong>With someone else</strong> instead of asking you to review or merge it. Questions, plans and failed steps still need the team.</p>

<h2>What's waiting on me?</h2>
<p><strong>Needs you</strong> on the Overview, the bell in the header and the <strong>Needs you</strong> tab on All tasks show every task with questions to answer, replies from Pilot, plans to approve, Jira comments to post, failed steps or pull requests ready to merge, across all your repositories. If you're in more than one team, the bell also lists the other teams' tasks under each team's name. Under it, the Overview shows what Pilot is working on and what is with someone else. On <strong>All tasks</strong>, <strong>Waiting on</strong> names who has to act next, which may not be the person who started the task.</p>
<p>If a task you picked up or were added to has needed you for 10 minutes, Pilot emails you once about it, so nothing is sent if you've already dealt with it. Approved pull requests aren't emailed, because GitHub already tells you. Choose which emails you get under <strong>Settings</strong>, <strong>Notifications</strong>.</p>
<p>You can also get push notifications on your phone, tablet or computer, and see the number of tasks waiting on you on Pilot's icon. Turn them on under <strong>Settings</strong>, <strong>Notifications</strong>, on each device you want them on. On an iPhone or iPad, add Pilot to the Home Screen first: in Safari, choose <strong>Share</strong>, then <strong>Add to Home Screen</strong>, and open Pilot from its new icon.</p>

<h2>Working on a task together</h2>
<p>The <strong>People</strong> card on a task shows who started it or picked it up. To bring a teammate in, choose <strong>Add person</strong> beside Send, or <strong>Add someone</strong> on the People card. They get an email, and can chat with the agent and answer its questions on that task. Anyone on the task, and team owners and admins, can add people or take them off, and you can take yourself off a task at any time.</p>
<p>You can also type <strong>@</strong> in the chat box and pick a teammate, then say what you'd like them to do. The message becomes a note: it shows in the chat, it's emailed to everyone you mentioned, and anyone not yet on the task is added. The agent never sees notes, so send it a separate message if it needs to act.</p>
<p>Owners, admins, developers and reviewers can be added. A reviewer you add can chat and answer questions on that task only, so a client can help without taking a paid seat. Viewers can't be added. Being on a task doesn't let someone approve its plan: that stays with the team's approvers. Jira updates still go out as the person who picked the ticket up.</p>
