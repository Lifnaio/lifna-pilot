# Connecting Jira

Pilot imports Jira Cloud tickets as tasks. Each Pilot installation registers its own Atlassian OAuth 2.0 (3LO) app. A team's owner or admin connects one Jira site, and then each person links their own Atlassian account, so searches such as "Assigned to me" run as them and respect their Jira permissions.

Pilot only reads Jira for now. It never changes tickets.

## 1. Create the Atlassian app

1. Go to the [Atlassian developer console](https://developer.atlassian.com/console/myapps/) and choose **Create → OAuth 2.0 integration**.
2. Under **Permissions**, add **Jira API** and enable the `read:jira-work` scope.
3. Under **Authorization**, set the callback URL to `https://pilot.example.com/integrations/jira/callback`, using your `APP_URL`.
4. Under **Distribution**, make the app shareable if people from more than one Atlassian organisation will connect.
5. Copy the client ID and secret from **Settings**.

## 2. Configure Pilot

```dotenv
ATLASSIAN_CLIENT_ID=...
ATLASSIAN_CLIENT_SECRET=...
```

Until both are set, the Jira page in Pilot says it isn't set up.

## 3. Connect a team

1. An owner or admin opens **Jira** in the sidebar and chooses **Connect Jira**. If their account can open several Jira sites, they pick the team's site.
2. Everyone else opens the same page and chooses **Link my Atlassian account**.
3. Under **Jira projects for each Pilot project** on the same page, owners and admins link one or more Jira projects to each Pilot project, and mark each link **Work** or **Support**. A team might link its development project as Work and its service desk as Support.
4. On a project, **Import → Jira ticket** lists tickets assigned to you that aren't done, starting in the project's first Work link. Filter by Jira project, status, current sprint or text. Once a Jira project is chosen, the status list includes that project's own workflow statuses. Owners and admins can also show everyone's tickets.

Imported tasks keep the ticket key and link. Use `{jira}` in a repository's branch pattern or pull request title format, such as `feature/{jira}-{slug}`, and the pull request description links back to the ticket.

## Hand tickets to Pilot with a label

On **Jira projects for each Pilot project**, an owner or admin can turn on **Pick up tickets labelled `lifna-pilot`** for any linked Jira project. Every five minutes the scheduler (`pilot:pickup-jira`) looks in that Jira project for tickets with the label that aren't done, and starts a task for each new one on the project's first repository, so a plan is waiting for approval. Tick **Plan them overnight** to plan at half price with the Message Batches API.

- The search runs as the person who turned pickup on, so it only sees what their Jira account can see. If they leave the team or unlink Atlassian, pickup pauses and the settings page says why.
- At most 10 tickets per linked Jira project per run, so relabelling a whole backlog can't start dozens of AI replies at once.
- A picked-up task someone deleted is not picked up again.
- Change the label with `PILOT_JIRA_LABEL`. The scheduler must be running (see `docs/deploy-laravel-cloud.md`).

## Security

- Pilot asks only for `read:jira-work` and `offline_access`.
- Access and refresh tokens are stored encrypted, one pair per person per team, and are never shown or logged. Atlassian rotates refresh tokens, and Pilot saves each new one.
- If a person revokes Pilot in their Atlassian account, Pilot unlinks them and asks them to connect again.
- Disconnecting the site removes every person's link for that team. Imported tasks stay.
