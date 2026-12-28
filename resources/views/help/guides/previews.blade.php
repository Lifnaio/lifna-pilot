<p>If your sites are hosted on Lifna Cloud, Upsun or Vallic Cloud, Pilot can show each task's preview environment: its address, whether it's live and whether the last deploy worked. Pilot only reads from the platform. It never deploys, redeploys, changes or deletes anything.</p>

<h2>1. Create a read-only Upsun user</h2>
<p>Upsun API tokens can do anything their user can do, so don't use a person's own token.</p>
<ol>
    <li>In the Upsun Console, invite a new user for Pilot, such as <code>pilot@your-agency.example</code>, to each project Pilot should see.</li>
    <li>Give that user only the <strong>Viewer</strong> role.</li>
    <li>Sign in as that user and create an API token under <strong>API tokens</strong> in the account settings.</li>
</ol>

<h2>2. Add the token to Pilot</h2>
<p>An owner or admin opens <strong>Settings</strong>, <strong>Integrations</strong>, <strong>Upsun</strong>, pastes the token and chooses <strong>Save and verify</strong>. Pilot checks the token with Upsun, stores it encrypted and only shows its last four characters.</p>

<h2>3. Link each repository</h2>
<p>In <strong>Settings</strong>, <strong>Repository defaults</strong>, under <strong>Hosting</strong>, <strong>Preview sites</strong>, enter each repository's <strong>Upsun project ID</strong>. The ID is in the project's address in the Upsun Console, or run <code>upsun project:info id</code>.</p>

<h2>Seeing a preview</h2>
<p>Once Pilot opens a pull request and Upsun builds it, Task details shows a <strong>Preview</strong> card with <strong>Open preview</strong>. The card's title says whether it's ready to open, still deploying, paused or failed. Upsun names a pull request's environment <code>pr-</code> followed by its number. For these to exist, turn on <strong>Build pull requests</strong> in the Upsun project's GitHub integration. If a preview has a password, Pilot says so but never shows it.</p>

<h2>Deploy activity and logs</h2>
<p>Owners, admins and developers can choose <strong>View in Pilot</strong>, next to <strong>Deploy logs</strong> on the preview card to see the last five deploys, whether each worked, and the end of each build and deploy log. Each time someone opens it, it's recorded on the team's audit trail.</p>

<h2>Vallic Cloud</h2>
<p>Vallic Cloud works the same way, with a few differences.</p>
<ol>
    <li>Vallic Cloud tokens can do whatever their user's role allows, so invite a separate user for Pilot with the <strong>Viewer</strong> role and limit it to the projects Pilot should see. Viewers can't deploy or change anything.</li>
    <li>Sign in as that user and create a token under <strong>Your account</strong>, then <strong>Access tokens</strong>. Tokens last 7, 30 or 90 days, so add a new one in Pilot before it expires. Vallic Cloud emails a reminder two weeks before.</li>
    <li>In <strong>Settings</strong>, <strong>Repository defaults</strong>, under <strong>Hosting</strong>, <strong>Preview sites</strong>, enter the project's machine name as the repository's <strong>Vallic Cloud project ID</strong>. It's in the console address and in <code>vallic.yaml</code>.</li>
</ol>
<p>Vallic Cloud doesn't build an environment for each pull request. Instead, add a development environment for the branch with <strong>Deploy on push</strong> turned on, and Pilot shows it on the task. Site watching isn't available for Vallic Cloud yet.</p>
