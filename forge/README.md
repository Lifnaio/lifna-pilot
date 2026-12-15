# Pilot Forge app

Optional. Installing this app on a Jira site gives Pilot its own user there, so comments, status moves and automatic pickup show as "Pilot" instead of as a person, and use no Jira licence.

The app has no code. Forge calls your Pilot (on install, on upgrade and hourly) with a signed token and the app's Jira token, and Pilot does the rest. Setup is in [`docs/jira.md`](../docs/jira.md#let-pilot-work-as-its-own-jira-user).
