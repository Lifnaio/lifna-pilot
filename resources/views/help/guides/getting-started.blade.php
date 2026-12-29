<p>Pilot takes a request, such as a Jira ticket or a GitHub issue, plans a change with an AI agent, and opens a pull request. People stay in charge: the agent can't change code until someone approves its plan, and Pilot never merges or deploys anything.</p>

<h2>Your workspace and teams</h2>
<p>When you sign up you get a personal workspace that only you can see. To work with other people, open the menu under your name at the bottom of the sidebar and choose <strong>New team</strong>. You'll be the team's owner. Repositories, GitHub, Jira and the Claude API key are set up for each team separately.</p>
<p>Invite people under <strong>Settings</strong>, <strong>Members</strong>. Each person has a role:</p>
<dl>
    @foreach (\App\Enums\OrganisationRole::cases() as $role)
        <div><dt>{{ $role->label() }}</dt><dd>{{ $role->description() }}.</dd></div>
    @endforeach
</dl>
<p>On the same page, <strong>Approves plans</strong> sets which developers and reviewers may approve the agent's plans, alongside owners and admins. Agencies often invite client contacts as reviewers and turn it on for them, so they can approve work on their own repositories.</p>

<h2>Set up a team</h2>
<p>Until the team's first task, the Overview shows a <strong>Finish setting up Pilot</strong> list. Each step opens the page that does it, and the list remembers where you got to, so you can stop and come back.</p>
<ol>
    <li><strong>Connect GitHub or GitLab.</strong> See <a href="{{ route('help.show', 'github') }}">Link GitHub</a>.</li>
    <li><strong>Add a repository.</strong> Open <strong>Repositories</strong> in the sidebar and choose <strong>Add repository</strong>.</li>
    <li><strong>Add a Claude API key.</strong> An owner or admin opens <strong>Settings</strong>, <strong>AI providers</strong>, pastes a key from the Claude Console and chooses <strong>Save and verify</strong>. Pilot stores it encrypted and never shows it again.</li>
    <li><strong>Choose a workflow.</strong> Keep the {{ \App\Models\Workflow::DEFAULT_NAME }} workflow, or open <strong>Settings</strong>, then <strong>Workflows</strong>, to start from another template.</li>
    <li><strong>Start your first task</strong>, as below.</li>
</ol>
<p>Linking Jira (see <a href="{{ route('help.show', 'jira') }}">Link Jira</a>) and inviting people are optional and listed apart. People who can't change integrations see a short note instead, saying whether Pilot is ready for them yet.</p>

<h2>Your first task</h2>
<ol>
    <li>Choose <strong>New task</strong> at the top of the sidebar, then pick up a ticket (see <a href="{{ route('help.show', 'pick-up-tickets') }}">Pick up tickets</a>) or describe the work yourself.</li>
    <li>Check the repository. The agent reads the repository and replies in the task chat.</li>
    <li>Answer any questions it asks, then review its plan. Approve it, or ask for changes.</li>
    <li>Once a plan is approved, Pilot writes the change and opens a pull request in GitHub. Review and merge it there as you would any other.</li>
</ol>
<p>The <strong>Overview</strong> page shows what needs your attention, what Pilot is working on, what is waiting on someone else and which tickets you could pick up. When no tasks are open, it offers the two ways to start one instead of those lists.</p>
