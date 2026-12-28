<p><strong>Radar</strong> lists the vulnerable packages GitHub has found in your team's repositories, worst first. You see only the repositories you can see in Pilot.</p>

<h2>Before you start</h2>
<p>Radar reads GitHub's Dependabot alerts, so each repository needs them turned on in GitHub, and Pilot's GitHub App needs permission to read them. If either is missing, Radar says which under <strong>Scans</strong>. GitLab repositories can't be scanned yet.</p>

<h2>Scan your repositories</h2>
<p>Owners, admins and developers can choose <strong>Scan every repository</strong>, or <strong>Scan now</strong> beside one of them. To scan every day, turn on the daily scan in the repository's workflow. A daily scan also starts tasks for the worst alerts, a few at a time.</p>

<h2>Fix a package</h2>
<p>Choose <strong>Start the update</strong>. Pilot starts a task to move the package to a safe version. It works like any other task: you approve the plan before code is written, and people review and merge the pull request.</p>
<p>After the update is merged, the alert stays on Radar until a scan no longer finds it. You can then find it by choosing <strong>No longer reported</strong> in the <strong>Show</strong> filter. Alerts dismissed on GitHub go there too.</p>

<h2>What the results mean</h2>
<ul>
    <li><strong>No open vulnerabilities</strong> means every GitHub repository's last scan worked and GitHub reported nothing.</li>
    <li><strong>None found so far</strong> means some repositories haven't been scanned, or a scan didn't finish.</li>
</ul>
