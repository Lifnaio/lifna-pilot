# Connecting Logz.io

When a ticket reports a bug, the agent can search the live site's error logs in Logz.io while it plans, to find the error and the code behind it. Pilot only searches: it never changes alerts, dashboards or anything else in your Logz.io account.

Logz.io's API needs a Pro or Enterprise plan.

## 1. Create a token in a sub account

Logz.io API tokens can't be limited to reading, so don't use your main account's token.

1. In Logz.io, create a sub account that receives only the logs Pilot should search, such as one site's production logs.
2. In that sub account, open **Settings → Manage tokens → API tokens** and create a token for Pilot.

Rotate the token now and then. If it leaks, delete it in Logz.io and add a new one in Pilot.

Sites on Vallic Cloud can forward their logs to Logz.io: see [Connecting Vallic Cloud](vallic.md#error-logs).

## 2. Add the token to Pilot

An owner or admin opens **Team → Logs**, chooses the account's region (the address you sign in at shows it, for example `app-eu.logz.io`), pastes the token and chooses **Save and verify**. Pilot runs an empty search to check the token, stores it encrypted and only ever shows its last four characters.

## 3. Turn on log search for a repository

In a project, an owner or admin opens a repository's **Settings** and fills in **Error logs on Logz.io**:

- **Which logs belong to this site**: a Logz.io search, as typed in its search bar, such as `type:drupal AND env:production`. The agent only ever sees logs that match it.
- **What counts as an error**: defaults to the usual level fields (`log_level`, `level`, `level_name`) at error and above. Change it if your logs mark errors another way.

Pilot tries both filters with the team's token before saving. Removing the token in Logs settings turns log search off for every repository.

## What the agent sees

During a live reply the agent can call `search_logs` up to 5 times, optionally with words the message must contain and how many hours to look back (up to 48, Logz.io's search window). Its words can only narrow your filters.

Pilot fetches the time, level and message of the latest 50 matching entries, then masks email and IP addresses, passwords, tokens, API keys, cookies, authorisation headers, query strings, card and phone numbers and long ids. Identical messages are grouped with a count, and at most 20 lines of up to 800 characters go to the AI provider. Pilot doesn't store log text; the agent may paraphrase an error in its reply. Every search is recorded on the audit trail with its words and how many entries matched.

Overnight replies (planning ahead) don't search logs.
