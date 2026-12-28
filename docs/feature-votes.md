# What's new: releases, votes and feature requests

Everyone signed in can open **What's new** from the account menu. It shows the release they are using and its notes, lists the features they can vote on, and lets them ask for new ones (decision A91).

## Turn it on

| Variable | Value |
| --- | --- |
| `PILOT_FEEDBACK_REPOSITORY` | `owner/name` of the GitHub repository, such as `Lifnaio/lifna-pilot`. Empty means no release notes, votes or requests, and no calls to GitHub for them |
| `PILOT_FEEDBACK_LABEL` | The label that puts an issue up for votes. Default `open for votes` |
| `PILOT_VERSION` | Leave empty where Pilot can work the release out (below). A value set here always wins, so on Laravel Cloud it would go stale |

A public repository can be read without anything else, but GitHub's hourly limit for that is low and shared by every site on the same address. Install the Pilot GitHub App on the repository to use the App's own limit, and to add requests as issues from Pilot. Everyone signed in sees the titles and first paragraphs of issues with the label, so on a private repository label only what they may read.

GitHub is asked at most every ten minutes. When it doesn't answer, Pilot keeps showing the last list it had.

## Which release is running

Pilot reads the commit it was built from, either from `.git` or from `release-commit.txt`, which GitHub fills in when it makes an archive. The release whose tag points at that commit is the one in use. A release that is published but not deployed is therefore never shown as in use. `php artisan config:cache` keeps the commit, so run it in the build as `docs/deploy-laravel-cloud.md` says. A copy built from any other commit says it isn't a numbered release. Without `PILOT_FEEDBACK_REPOSITORY` Pilot can't look releases up, so the page names only the commit.

## Votes

- An issue is up for votes while it is open and has the label. Issues without it are never shown.
- One vote for each person on each issue, whatever teams they are in. It can be taken back.
- Votes are kept in Pilot, because most people using it have no GitHub account. Nothing about them is sent to GitHub, and only totals are shown.

## Requests

A request is seen only by the person who sent it and by super admins. A super admin opens **Super admin → Feature requests** and either edits it and adds it to GitHub, links it to an existing issue, or declines it with an optional reason. Nothing reaches GitHub without that step, because the repository may be public. The issue doesn't say who asked. When a request is added or linked, the person's vote is added for them.
