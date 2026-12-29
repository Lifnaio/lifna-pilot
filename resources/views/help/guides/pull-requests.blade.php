<p>Once a plan is approved, Pilot writes the change, commits it to a new branch and opens a pull request in the repository. Pilot never merges: a person always reviews and merges in GitHub.</p>

<h2>How the change is made</h2>
<p>For now, Pilot writes the planned files through GitHub and doesn't run the repository's code, installs or tests itself. Your own checks in GitHub, such as GitHub Actions, run on the pull request as usual. If the agent decides nothing needs to change, the chat says why instead of opening an empty pull request.</p>

<p>Pilot can also delete or move files. The plan lists each one under <strong>Files to delete</strong>, which is open on the plan card so you see it before you approve. Pilot never deletes a file that isn't on that list, and the pull request lists what was deleted. A plan that deletes files always waits for a person's approval, even one that answers failed checks or a <strong>Fix and push</strong>.</p>

<p>A plan that names more than 20 files is built in parts. The plan shows them before you approve, and one approval covers them all: each part is its own commit on the same pull request, and the review waits until every part is in. If a part fails, <strong>Try again</strong> carries on from that part.</p>

<h2>When part of the plan isn't built</h2>
<p>Pilot compares the change with the files the plan names. If some are still missing, the task shows them instead of asking for a review, and the testing notes wait. People who can approve plans choose:</p>
<ul>
    <li><strong>Build the rest</strong> writes the missing files on the same pull request. The plan's approval already covers them.</li>
    <li><strong>Make changes</strong> asks Pilot for a new plan, which replaces the old one.</li>
    <li><strong>Review as it is</strong> goes on without them.</li>
</ul>

<h2>Review it in Pilot</h2>
<p>When the pull request is open, people who can approve plans see a review card in the task. Look at the change on GitHub or GitLab, then choose:</p>
<ul>
    <li><strong>Reviewed</strong> records your review and puts the testing notes in the conversation. If the task came from Jira, tick the box to post them to the ticket as well. If they don't reach Jira, your review still counts, and <strong>Retry posting to Jira</strong> sends them again.</li>
    <li><strong>Make changes</strong> asks what should change and sends it to Pilot, which answers with a plan. <strong>Fix and push</strong> skips the plan's approval and adds the change to the pull request.</li>
</ul>
<p>The review belongs to the commits you looked at. Pilot checks them with GitHub or GitLab as you press Reviewed, and asks you to look again if the code has changed. If another commit is added later, the card comes back. It doesn't approve the pull request on GitHub or GitLab.</p>

<h2>Reviews and comments</h2>
<p>While the pull request is open, Pilot follows it. When someone with write access to the repository leaves a review or comment, it appears in the task chat and the agent answers. If the comment asks for a change, the agent proposes a follow-up plan, and the task needs you again. Approve it like any plan, and Pilot adds a new commit to the same pull request.</p>

<h2>Ask about another pull request</h2>
<p>Link a pull request in the task's chat, or name it, such as <strong>#12</strong>, and Pilot can read its description, changes, code and comments. Ask it for a review, or what is missing compared with the plan. You can name a branch in the same way. It works for any pull request or GitLab merge request in the task's repositories that you can read yourself, whoever opened it.</p>

<h2>Add to a pull request Pilot didn't open</h2>
<p>Ask Pilot to add the missing parts to a pull request you have named, and it writes a plan for that one. The plan shows which pull request and branch it adds to, and approving it asks you to confirm both. Pilot then adds its commits there, and the task follows that pull request. If the task had its own pull request, that one stays open for you to close.</p>
<p>After you confirm, Pilot treats it like its own: on GitHub it also fixes failed checks and merge conflicts there without asking, where your workflow allows it. It never force-pushes or merges. Pilot can't add to a pull request that is closed or comes from a fork, or whose branch is protected, and offers to use the task's own instead.</p>

<h2>Build on a pull request that is still open</h2>
<p>Sometimes the work needs code that is only in an open pull request. Name that one in the chat, and the plan says it builds on it. Pilot then starts from its branch and opens a separate pull request on top, so merge the other one first. If nobody has named it, the plan says so and can't be approved until Pilot has read it.</p>

<h2>Failed checks</h2>
<p>If a check fails on the pull request's latest commit, the agent looks at why and fixes it without waiting for approval. If the checks fail again on the new commit, it tries again, up to the limit in the task's workflow. After that it stops, and the task needs you: approve what it would try next, or say what to do instead. Your team's AI budget and the task's token limit still apply.</p>
<p>While Pilot works on a failed check, the conversation shows <strong>Fixing the failed checks</strong> with the step it is on, and the repository in Task details says <strong>Pilot is fixing this</strong>.</p>
<p>An owner or admin can turn automatic fixes off in the workflow. The task then needs you as soon as a check fails, and <strong>Fix with Pilot</strong> in Task details asks for one fix. <strong>View logs</strong> shows the end of each failed check's log, with passwords and keys masked.</p>

<h2>Merge conflicts</h2>
<p>If the pull request falls behind its base branch and conflicts, Pilot can resolve the conflicts: it brings the latest changes into the pull request's branch and writes the resolved files as one commit. It does this by itself when it notices them, and tries again whenever either branch moves. You can also ask the agent in the chat to resolve them, and people who can approve plans can use <strong>Resolve conflicts</strong>. Renames, deleted files, workflow changes and conflicts across more than ten files are left to people.</p>
<p>Pilot never merges <code>composer.lock</code> by hand. When both branches changed it, Pilot takes the base branch's copy and has Composer update the packages the pull request changed, where your installation allows Composer to run. Otherwise that file is left to people.</p>
<p>Every change is a new commit. Pilot never force-pushes and never merges anything into the base branch.</p>

<h2>When the pull request is merged or closed</h2>
<p>When a person merges the pull request, the task shows <strong>Merged</strong> and leaves the sidebar. If the task came from a GitHub issue, Pilot can close the issue too (see the repository's settings). If the task came from Jira, its workflow can move the ticket on (see <a href="{{ route('help.show', 'jira') }}">Link Jira</a>).</p>
