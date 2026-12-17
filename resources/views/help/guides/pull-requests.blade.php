<p>Once a plan is approved, Pilot writes the change, commits it to a new branch and opens a pull request in the repository. Pilot never merges: a person always reviews and merges in GitHub.</p>

<h2>How the change is made</h2>
<p>For now, Pilot writes the planned files through GitHub and doesn't run the repository's code, installs or tests itself. Your own checks in GitHub, such as GitHub Actions, run on the pull request as usual. If the agent decides nothing needs to change, the chat says why instead of opening an empty pull request.</p>

<h2>Reviews and comments</h2>
<p>While the pull request is open, Pilot follows it. When someone with write access to the repository leaves a review or comment, it appears in the task chat and the agent answers. If the comment asks for a change, the agent proposes a follow-up plan, and the task shows <strong>Follow-up plan ready</strong>. Approve it like any plan, and Pilot adds a new commit to the same pull request.</p>

<h2>Failed checks</h2>
<p>If a check fails on the pull request's latest commit, the agent looks at why and fixes it without waiting for approval. If the checks fail again on the new commit, it tries again, and keeps going until they pass. Your team's AI budget and the task's token limit still apply, and an owner or admin can turn this off in the workflow.</p>

<h2>Merge conflicts</h2>
<p>If the pull request falls behind its base branch and conflicts, Pilot can resolve the conflicts: it brings the latest changes into the pull request's branch and writes the resolved files as one commit. It does this by itself when it notices them, and tries again whenever either branch moves. You can also ask the agent in the chat to resolve them, and people who can approve plans can use <strong>Resolve conflicts</strong>. Renames, deleted files, workflow changes and conflicts across more than ten files are left to people.</p>
<p>Pilot never merges <code>composer.lock</code> by hand. When both branches changed it, Pilot takes the base branch's copy and has Composer update the packages the pull request changed, where your installation allows Composer to run. Otherwise that file is left to people.</p>
<p>Every change is a new commit. Pilot never force-pushes and never merges anything into the base branch.</p>

<h2>When the pull request is merged or closed</h2>
<p>When a person merges the pull request, the task shows <strong>Merged</strong> and leaves the sidebar. If the task came from a GitHub issue, Pilot can close the issue too (see the repository's settings). If the task came from Jira, Pilot can move the ticket on (see <a href="{{ route('help.show', 'jira') }}">Link Jira</a>).</p>
