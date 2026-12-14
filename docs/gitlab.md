# GitLab

Pilot can link GitLab projects, read them and plan against their code. It does not open merge requests on GitLab yet: an approved plan on a GitLab repository stops and says so.

## Hosts

Pilot calls only the GitLab sites in `PILOT_GITLAB_HOSTS` (default `git.drupalcode.org,gitlab.com`), over HTTPS, and never follows redirects. Self-managed instances are not supported yet because a host typed by a team would let Pilot be pointed at internal addresses (O6).

## Tokens

Each person connects their own personal access token, per team and per host, on a project's Add repository page. Only owners and admins can add repositories, so only they are asked for a token.

- Pilot reads GitLab as that person, so GitLab's permissions for them apply, and it lists only projects where they have at least the Developer role. Issue forks on git.drupalcode.org (under `issue/`) are left out.
- The token is checked with `/user` before it is saved. Where GitLab shows the token's scopes, one without `read_api` or `api` is refused.
- Tokens are encrypted at rest, never shown again or logged, and audited by their last four characters.
- A repository keeps using the token of the person who linked it. If they remove the token or leave the team, the token is deleted and the repository can't be read until someone links it again with their own.

## git.drupalcode.org rules

Drupal.org's GitLab has rules that shape later stages:

- [Token policy](https://www.drupal.org/docs/develop/git/using-gitlab-to-contribute-to-drupal/policy-for-use-of-personal-access-tokens-pats-and-other-automation): a token may do what its person can do in the browser, but building automation or bots on tokens needs prior approval from the Drupal Association engineering team (O7).
- [GitLab operations](https://project.pages.drupalcode.org/groupsdrupalorg/gitlab-operations/): reads work over the API; triggering pipelines and changing project settings are blocked; git pushes are SSH only.
- [AI policy](https://www.drupal.org/docs/develop/issues/issue-procedures-and-etiquette/policy-on-the-use-of-ai-when-contributing-to-drupal): AI-written work must be disclosed by a person, posters are responsible for everything they post, and unreviewed AI comments, abandoned failing merge requests and AI code added to someone else's merge request can lead to a ban (O8).

## Issues

Open issues from linked GitLab repositories appear on the Tickets tab, read with the token that linked the repository. "Assigned to me" uses the viewer's own GitLab username, so it needs their own token on that site. Each repository's settings choose whether its issues appear and which labels they must all have (GitHub repositories use the same settings). Picking an issue up starts a task with the issue text as untrusted task text; Pilot never writes to the issue.

Drupal.org projects that still use the drupal.org issue queue rather than GitLab issues aren't covered yet.

## Not built yet

Draft merge requests, merge request follow-up, the drupal.org issue queue, issue forks for contributors who aren't maintainers, sign in with GitLab and self-managed instances.
