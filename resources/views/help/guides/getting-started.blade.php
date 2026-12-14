<p>Pilot takes a request, such as a Jira ticket or a GitHub issue, plans a change with an AI agent, and opens a pull request. People stay in charge: the agent can't change code until someone approves its plan, and Pilot never merges or deploys anything.</p>

<h2>Your workspace and teams</h2>
<p>When you sign up you get a personal workspace that only you can see. To work with other people, choose <strong>New team</strong> from the menu at the top of the sidebar. You'll be the team's owner. Projects, GitHub, Jira and the Claude API key are set up for each team separately.</p>
<p>Invite people under <strong>Team → Members</strong>. Each person has a role:</p>
<dl>
    @foreach (\App\Enums\OrganisationRole::cases() as $role)
        <div><dt>{{ $role->label() }}</dt><dd>{{ $role->description() }}.</dd></div>
    @endforeach
</dl>
<p>On the same page, <strong>Approvers</strong> sets which developers and reviewers may approve the agent's plans, alongside owners and admins. Agencies often invite client contacts as reviewers and tick them there, so they can approve their own projects.</p>

<h2>Set up a team</h2>
<ol>
    <li><strong>Add a Claude API key.</strong> An owner or admin opens <strong>AI providers</strong>, pastes a key from the Claude Console and chooses <strong>Save and verify</strong>. Pilot stores it encrypted and never shows it again.</li>
    <li><strong>Create a project.</strong> Choose <strong>New project</strong> in the sidebar. A project groups the repositories and tasks for one client or product.</li>
    <li><strong>Add a repository.</strong> On the project, choose <strong>Add repository</strong>. The first time, Pilot asks you to connect GitHub. See <a href="{{ route('help.show', 'github') }}">Link GitHub</a>.</li>
    <li><strong>Link Jira, if you use it.</strong> See <a href="{{ route('help.show', 'jira') }}">Link Jira</a>.</li>
</ol>
<p>Until these are done, the Overview shows a <strong>Finish setting up Pilot</strong> card with the steps that are left.</p>

<h2>Your first task</h2>
<ol>
    <li>Open a project and choose <strong>New task</strong>, or <strong>Pick up</strong> to start from a ticket (see <a href="{{ route('help.show', 'pick-up-tickets') }}">Pick up tickets</a>).</li>
    <li>Describe what needs doing and choose the repository. The agent reads the repository and replies in the task chat.</li>
    <li>Answer any questions it asks, then review its plan. Approve it, or ask for changes.</li>
    <li>Once a plan is approved, Pilot writes the change and opens a pull request in GitHub. Review and merge it there as you would any other.</li>
</ol>
<p>The <strong>Overview</strong> page shows what's waiting on you, what's in progress and what merged recently.</p>
