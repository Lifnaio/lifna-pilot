# GitLab

Pilot can link GitLab projects, read them, plan against their code, pick up their issues and open draft merge requests from approved plans.

## Hosts

Pilot calls only the GitLab sites in `PILOT_GITLAB_HOSTS` (default `git.drupalcode.org,gitlab.com`), over HTTPS, and never follows redirects. Self-managed instances are not supported yet because a host typed by a team would let Pilot be pointed at internal addresses (A28).

## Tokens

Each person connects their own personal access token, per team and per host, on a project's Add repository page. Only owners and admins can add repositories, so only they are asked for a token.

- Pilot reads GitLab as that person, so GitLab's permissions for them apply, and it lists only projects where they have at least the Developer role. Issue forks on git.drupalcode.org (under `issue/`) are left out.
- The token is checked with `/user` before it is saved. Where GitLab shows the token's scopes, one without `read_api` or `api` is refused. A `read_api` token only reads; merge requests need `api`, and the Add repository page marks a read-only token so it can be replaced. On a task with several repositories, a read-only token only stops the build when the plan changes something in that repository.
- Tokens are encrypted at rest, never shown again or logged, and audited by their last four characters.
- A repository keeps using the token of the person who linked it. If they remove the token or leave the team, the token is deleted and the repository can't be read until someone links it again with their own.

## git.drupalcode.org rules

Drupal.org's GitLab has rules that shape what Pilot does there:

- [Token policy](https://www.drupal.org/docs/develop/git/using-gitlab-to-contribute-to-drupal/policy-for-use-of-personal-access-tokens-pats-and-other-automation): a token may do what its person can do in the browser, but building automation or bots on tokens needs prior approval from the Drupal Association engineering team. The project owner chose not to wait for that (A29), because Pilot only acts as a person, on a plan that person's team approved.
- [GitLab operations](https://project.pages.drupalcode.org/groupsdrupalorg/gitlab-operations/): reads work over the API; triggering pipelines and changing project settings are blocked; git pushes are SSH only.
- [AI policy](https://www.drupal.org/docs/develop/issues/issue-procedures-and-etiquette/policy-on-the-use-of-ai-when-contributing-to-drupal): AI-written work must be disclosed by a person, posters are responsible for everything they post, and unreviewed AI comments, abandoned failing merge requests and AI code added to someone else's merge request can lead to a ban (O8).

## Issues

Open issues from linked GitLab repositories appear on the Tickets tab, read with the token that linked the repository. "Assigned to me" uses the viewer's own GitLab username, so it needs their own token on that site. The project's **Settings** tab chooses, for each repository, whether its issues appear and which labels they must all have (GitHub repositories use the same settings). The tab's source filter lists only sources that are set up, so GitLab leaves it when no repository shows its issues or the linking token is removed. Picking an issue up starts a task with the issue text as untrusted task text; Pilot never writes to the issue.

Drupal.org is moving every project's issues to GitLab issues, so there is no separate drupal.org issue queue importer.

## Merge requests

When a plan on a GitLab repository is approved, Pilot writes the files with Claude and commits them to a new `pilot/…` branch through GitLab's commits API, then opens a merge request against the repository's base branch (a draft unless the repository's settings say otherwise). Both use the token that linked the repository, so they appear as that person's work (A28).

- The description ends with an AI-assisted note naming the task, the plan version and who approved it. Follow-up commits carry the same note in their message.
- A later approved plan while the merge request is open adds a commit to the same branch. Pilot checks the branch hasn't moved since it started, and stops if it has.
- Pilot never comments on the merge request and never merges. It checks the merge request when someone views the task, and on the scheduled check, and finishes the task when it is merged or closed. Reviews and pipelines don't come into the task yet (O8), so pass review notes on in the chat.
- The agent can read any merge request or branch in the task's repositories once a team member links or names it in the chat (A74): its description, changes and code, and comments from people with at least the Developer role. Reading needs only `read_api`.
- When the team asks, a plan can add commits to such a merge request (A75), which needs a token with `api`. The approver confirms the merge request and branch, and the task then follows it. Forks and protected or default branches are refused. As on Pilot's own merge requests, pipelines and conflicts aren't followed, so nothing is fixed there without a plan.
- Workflow, secret and out-of-plan paths are refused exactly as on GitHub.

## Not built yet

Review and pipeline activity in the task, issue forks for contributors who aren't maintainers, sign in with GitLab and self-managed instances.

To try this safely with test accounts and short-lived credentials, see `docs/testing-integrations.md`.
