# Monitoring and Testing

Two areas that bring what Pilot notices about a team's websites and tests into one place, and turn it into ordinary tasks. **This is the screens only.** They are filled with simulated data in a demonstration environment and are off everywhere else until the project owner approves them. No new check, collector, integration, schedule or browser runs anywhere.

## The operating model

Monitor, detect, investigate, recommend, create a task, plan, implement after approval, test, review, verify. People keep every decision they have today: a finding never starts a task, a plan is still approved before code is written, and nothing is merged or deployed automatically.

A finding says what kind of problem it is (application code, content, infrastructure, configuration, business, a likely false positive or an opportunity). Where code isn't the answer, Pilot offers an investigation, which ends with a plan or an explanation and no code, instead of a development task.

## Turning it on

| Where | What people see |
| --- | --- |
| `PILOT_MONITORING=false` (default) | Nothing. The menu items are missing and the addresses answer "not found" |
| `PILOT_MONITORING=true`, not a demonstration | Only what Pilot has really recorded: site watching's findings and GitHub's vulnerability alerts. Every other check, and all of Testing, says it isn't available yet. Leave it off until the later phases are built |
| `PILOT_DEMO=true` | On, with simulated data marked "Simulated data" on every page |

The simulated classes (`app/Services/Demo/Simulated/DemoMonitoring.php` and `DemoTesting.php`) are bound only by `DemoServiceProvider`, which stays off when `APP_ENV` is `production` or on production's own address. Nothing else can reach their data.

## Screens

| Screen | Address |
| --- | --- |
| Monitoring overview | `/monitoring` |
| Findings and one finding | `/monitoring/findings` |
| Security, Operations, Website, Business | `/monitoring/{category}` |
| One check on one website | `/monitoring/{category}/{check}?site=…` |
| Testing overview | `/testing` |
| Test suites | `/testing/suites` |
| Browser journeys: list, one, new and edit | `/testing/journeys` |
| Regressions | `/testing/regressions` |
| Test runs and one run | `/testing/runs` |
| Settings for the team or one repository | `/settings/monitoring` |

Repositories show their open findings and link to these screens. The search box (Ctrl K) lists every section the person may open.

## Rules the screens keep

- **Who sees a finding.** Only someone who can read every repository it names. Counts are made after that filter, so a total never gives away a hidden finding. An address someone can't open answers "not found".
- **Business figures** are for owners and admins only (see O19 in `decisions.md`).
- **Finding status and task status are separate.** Merging a fix moves a finding to "Awaiting verification". Only a successful check resolves it.
- **Nothing reported isn't good news.** A check is healthy only after it has worked. "Unknown", "Disconnected", "Paused", "Not set up" and "Not supported" are separate states, and findings stay open when their source stops answering.
- **One task for each finding**, however often it is asked for. The finding's text goes into the task as evidence to read, marked as data and not instructions.
- **Journeys** are written as steps, shown as a Playwright test, and can't run until someone has approved the version they read. A change needs approval again. A journey that signs in or changes something can't be set to run on Production.
- **A new picture** in visual comparison is accepted by a person who approves plans, never by Pilot.
- **Automated results never count as testing by people** (A52).

## Provider capabilities

"Reads today" means Pilot already has the data outside a demonstration. The rest needs building.

| Check | Would read from | Reads today | Limits |
| --- | --- | --- | --- |
| Vulnerable packages | GitHub Dependabot alerts, Drupal advisories | GitHub only (A48) | No alerts from GitLab. No alert doesn't prove a package is safe |
| Performance and availability | Upsun | Upsun, as findings from site watching (A32) | Lifna Cloud and Vallic Cloud don't report these figures to Pilot |
| Error logs | Logz.io, hosting logs | No findings. The agent can read them while it works on a task | Grouping, and removing personal data, come first |
| Exposed credentials | Repository files | No | Values must never be stored or shown |
| Site security settings, SEO | The public website | No | A limited number of requests, only to verified sites |
| Unusual activity | Application logs | No | Counts only |
| Queues, scheduled jobs, site search, catalogue | The site, through the reporting API below | No | Hosting platforms don't report them. A schedule isn't proof that a job ran |
| Privacy and cookies, accessibility | A test browser | No | Finds possible problems. Can't certify compliance |
| Revenue, user behaviour, customer service | Commerce, analytics, help desk | No | Totals only |
| PHPUnit, Pest, PHPStan, JavaScript, API tests | The repository's CI | The checks on Pilot's pull requests | Pilot reads results and never runs them |
| Browser journeys, visual comparison | A worker or CI | No | See O21 |

## Where data comes from and how it is linked

Proposed, not built (O20, O24).

**A website is the link.** Today a repository holds its hosting site and log filter, so it can have only one site. A website would hold a name, an address for each environment, one or more repositories, its hosting site, its log filter and any analytics account. A repository can serve several websites. Accounts are connected once for the team, and each website picks its own part. Existing repository links become websites. A finding belongs to a website and environment, or only to a repository for vulnerable packages.

| Route | Gives | Needs |
| --- | --- | --- |
| Connections the team already has (GitHub, Upsun, Logz.io) | Vulnerable packages, resource use, error groups | Nothing new to connect |
| The public website | Security settings, SEO | Proof that the team owns the address |
| The reporting API | Queues, scheduled jobs, site search, any figure | A key, and something on the site that sends |
| A test browser in the repository's CI | Journeys, accessibility, cookies | O21 |
| Other accounts (Search Console, analytics, shop, help desk) | Search traffic, business figures | O19, O22, and one connection each |

**The reporting API** lets any site or script send its own data, whatever it is built with. The Drupal module and Laravel package are clients of the same API, with no private route.

- Each website and environment has its own key: send only, for that site only, stored hashed, and it can be replaced or revoked.
- Five kinds of report: a queue's state, a scheduled job's start and end, a named measurement with an optional limit, a problem the sender found itself, and a test run (passed, failed, commit, environment). A scheduled job that doesn't report when it should raises a finding.
- One API for every check, not one each. A team on a host, log tool, scanner, CI or shop that Pilot has no connection for can send the same facts itself. Ready-made connections only save the setup. Reading findings back out of Pilot isn't part of it.
- Numbers and short text only, with size and rate limits, and masked with the same rules as logs. Senders are told not to send personal data.
- Reports are untrusted. One can raise a finding, but it can't start a task, approve anything or change a setting.
- Order: the API with a `curl` example, the Drupal module, then the Laravel package.

## Proposed data model

Not built, and there are no migrations. For approval with O20:

- `findings`: one table for every check, owned by an organisation, with a fingerprint unique to the site and check so that a repeat updates one row. It would replace `site_findings`, and `repository_vulnerabilities` would feed it.
- `finding_events`: an append-only history of what each person or check did.
- `finding_repository`: which repositories a finding names, for access.
- `websites`, `website_environments`, `website_repository` and `monitor_checks`: the website record above, and each check's setting, last result and last success.
- `site_report_keys`: a website environment's key for the reporting API.
- `browser_journeys` and `browser_journey_versions`: an approval belongs to one version.
- `test_runs`: result, commit, environment and where its files are kept, with an expiry date.

Every table gets an `organisation_id`, a policy and a cross-team test.

## What comes next

The work behind these screens is tracked in the [Monitoring and Testing milestone](https://github.com/Lifnaio/lifna-pilot/milestone/4), and starts once the project owner has approved the screens. Business figures (O19, O22, O23) come last.

## Going back

Set `PILOT_MONITORING=false`, or revert the pull request. There is nothing in the database to undo outside a demonstration environment.
