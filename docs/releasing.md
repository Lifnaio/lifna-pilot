# Releasing Lifna Pilot

Merging to `main` does not change pilot.lifna.io. Publishing a GitHub Release does, and only the release manager, GitHub user `c-archer`, can publish and approve one. Self-hosters can use the releases, but not the deploy part of this page.

## Make a release

1. Open [Draft a new release](https://github.com/Lifnaio/lifna-pilot/releases/new), signed in as `c-archer`.
2. Type a new tag, such as `v0.1.0`, with `main` as the target.
3. Press **Generate release notes**. The notes are the changelog: they list every pull request merged since the last release. Say at the top if self-hosters must do anything, such as set a new environment variable.
4. Press **Publish release**. The **Deploy** workflow checks that the tag is on `main` and that its tests passed.
5. Open the run under Actions, press **Review deployments** and approve `production`. Laravel Cloud then builds that exact commit. The workflow only reports that Laravel Cloud accepted it, so watch the build there.

Anyone with write access can prepare a draft, but publishing it creates the tag, which only `c-archer` may do. A release marked as a pre-release is not deployed.

### Version numbers

`vMAJOR.MINOR.PATCH`, starting at `v0.1.0`. Raise PATCH for fixes, MINOR for features, and MAJOR when self-hosters must change something by hand. Before `v1.0.0`, MINOR covers those too.

## Redeploy or roll back

Under **Actions → Deploy → Run workflow**, choose the release's tag instead of `main`, run it and approve it. An older tag puts the older code back. It does not undo database migrations, so check that the older code works with the current tables first.

Use this after changing an environment variable as well. The **Deploy** button in Laravel Cloud deploys the latest commit on `main`, released or not.

## Settings this relies on

The workflow can't enforce these by itself. Set them once, in this order.

### GitHub

1. **Settings → Environments → New environment**, named `production`:
   - Required reviewers: `c-archer` only. Leave **Prevent self-review** off, because the same person publishes and approves.
   - Untick **Allow administrators to bypass configured protection rules**.
   - Deployment branches and tags: **Selected branches and tags**, with one *tag* rule, `v*`.
   - Environment secret `LARAVEL_CLOUD_DEPLOY_HOOK`: the URL from Laravel Cloud, below. Never add it as a repository or organisation secret, where any workflow could read it.
2. **Settings → Rules → Rulesets → New ruleset → Import a ruleset**, once for each file in `.github/rulesets/`:
   - `main.json`: changes to `main` need a pull request and passing tests, with no exceptions, and nobody can force-push or delete it.
   - `release-tags.json`: only `c-archer` can create, move or delete `v*` tags.

   GitHub does not read these files by itself. After changing one, import it again and delete the old ruleset.
3. **Settings → General → Releases**: turn on release immutability, so a published release and its tag can't be changed.
4. **Settings → Actions → General → Workflow permissions**: read repository contents only, and don't let Actions create or approve pull requests.
5. **Settings → Collaborators and teams**, and the organisation's owners: an admin can change every setting above. Keep `c-archer` as the only admin, and give other people and any account used by coding agents Write at most.

### Laravel Cloud

1. On the production environment, **Settings → Deployments**: turn **Push to deploy** off, turn **Deploy hook** on and copy its URL into the GitHub secret above. Anyone with the URL can deploy any commit on `main`; refresh it there if it leaks.
2. **Settings → Access**: Admins, Managers and Developers can all deploy from the dashboard, whatever GitHub says. Nobody else should have one of those roles. Give people who only need to look the Viewer role (Growth plan or higher).
3. Remove API tokens that aren't in use, since a token may be able to deploy too.
