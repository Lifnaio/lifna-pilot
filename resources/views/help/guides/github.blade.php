<p>Pilot reads your code and opens pull requests through the Pilot GitHub App. The app only sees the repositories you choose, and Pilot asks GitHub for a short-lived token each time it needs one, so no long-lived GitHub password or token is stored.</p>

<h2>Connect GitHub to a team</h2>
<ol>
    <li>Open <strong>Repositories</strong> in the sidebar and choose <strong>Add repository</strong>.</li>
    <li>Choose <strong>Connect GitHub</strong>. GitHub asks where to install the Pilot app: your personal account or an organisation you manage.</li>
    <li>Choose <strong>Only select repositories</strong> and pick the ones Pilot should work on, or allow all of them.</li>
    <li>Back in Pilot, choose a repository from the list and add it.</li>
</ol>
<p>To add repositories from another GitHub account, or to change which repositories Pilot can see, choose <strong>Connect another GitHub account or change repository access</strong> on the same page. Owners and admins manage repositories.</p>

<h2>Repository settings</h2>
<p>Every repository follows the team's defaults under <strong>Settings</strong>, <strong>Repository defaults</strong>. To change one repository, open it from <strong>Repositories</strong> and choose <strong>Settings</strong>:</p>
<dl>
    <div><dt>Branch name pattern</dt><dd>How Pilot names branches, using <code>{task}</code>, <code>{slug}</code>, <code>{issue}</code> or <code>{jira}</code>. For example, <code>feature/{jira}-{slug}</code>.</dd></div>
    <div><dt>Base branch</dt><dd>The branch pull requests target. Leave it empty to use the repository's default branch.</dd></div>
    <div><dt>Open pull requests as</dt><dd>Draft or ready for review. Either way, Pilot never merges: a person reviews and merges in GitHub.</dd></div>
    <div><dt>Pull request title format</dt><dd>For example <code>{jira}: {title}</code>.</dd></div>
    <div><dt>Workflow</dt><dd>The team default or another of the team's workflows, set up under Settings, Workflows. It says whether testing happens before or after the merge, and what Pilot does on its own once a pull request is open.</dd></div>
    <div><dt>When a pull request is merged</dt><dd>Whether to close the GitHub issue the task came from.</dd></div>
</dl>

<p>A setting marked <strong>Own setting</strong> belongs to this repository. Choose <strong>Use the default</strong> beside it to follow the default again, now and whenever the default changes.</p>

<h2>Repository health</h2>
<p>Open a repository and choose <strong>Health</strong>. Risks come first: vulnerable packages, live site problems and committed secrets. Good practice is kept apart under <strong>Suggestions</strong>. <strong>Not configured</strong>, <strong>Not scanned</strong> and <strong>Check failed</strong> mean Pilot doesn't know, so they never count as healthy.</p>
<p><strong>Scan now</strong> checks the repository's file list for good practice, such as a README, tests or a committed <code>.env</code> file, at no Claude cost. Choose <strong>Create task</strong> beside anything missing to have the agent add it.</p>

<h2>Link your own GitHub account</h2>
<p>Under <strong>Settings</strong>, <strong>Account</strong>, choose <strong>Link GitHub account</strong>. Pilot keeps only your GitHub username and account number, and linking doesn't give Pilot access to any repositories. It lets Pilot show GitHub issues assigned to you, and, where the people running Pilot have turned it on, lets you sign in with GitHub.</p>
