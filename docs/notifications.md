# Push notifications and the number on the app icon

Pilot can tell someone's phone, tablet or computer when a task needs them, and show how many tasks do on its icon. It uses the Web Push and Badging standards, so there is no native app and no Apple Developer account. The browser code, the service worker and the settings components come from lifna-ui, whose `docs/notifications.md` has the contract every Lifna product shares. This page covers what is Pilot's own.

## Turn it on for an installation

1. Run `php artisan pilot:push-keys`. It prints a key pair and saves nothing.
2. Set `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` and, if `APP_URL` isn't a good way to reach you, `VAPID_SUBJECT` (an `https://` or `mailto:` address push services can use to report a problem).
3. Serve Pilot over https (browsers allow plain http only on localhost) and keep Laravel's scheduler running, as Pilot already needs.
4. Allow outbound https to `fcm.googleapis.com`, `*.push.apple.com`, `*.notify.windows.com` and `*.push.services.mozilla.com`.

Without the pair, push is off: the settings page says so, nothing is sent, and the bell and email work as before. An installed app still shows the number while it is open, where the device allows it.

**Keep the private key secret.** Store it with the environment's other secrets, never in the repository. Use a different pair in each environment. If it leaks, replace the pair: devices made with the old key stop receiving until their browser next opens Pilot, which registers them again without asking.

No queue worker is needed. Like Pilot's other background work, messages go out after the response, and `pilot:push-needs-you` runs every five minutes to send anything missed and retry what failed.

## What is counted, and who is told

`TaskAttention` decides what needs whom. The bell, the Overview, the emails, the pushes and the number all use its answer.

- **The number** is how many tasks the bell lists, across every team the person belongs to and hasn't muted. A task with several things outstanding counts once. Tasks Pilot is working on, waiting for someone else, archived, or in a repository the person can't read don't count.
- **A push** goes to people on the task: whoever picked it up, its collaborators, its plan reviewer and its tester. Failures go only to whoever picked it up. Approvers who aren't on a task see it in the bell and the number but aren't sent it.
- **Kinds** are the same four as for email, each with its own switch. Pushes arrive at once; emails keep their ten-minute wait. A pull request that is ready to merge is pushed but not emailed.
- **Never pushed**: someone pressing Stop, a Jira ticket Pilot can't read, a person's own Jira comment, and anything that was already waiting when the device was turned on or a team unmuted.

An open pull request that GitHub reviewers haven't answered is "In review", not "Needs you" (an existing rule), so it adds nothing until it is approved, changes are requested, testing is wanted, Pilot asks a question or can't reply, or somebody comments on its Jira ticket (`docs/jira.md`). Someone asked only to test keeps seeing the test; everyone else on the task sees the question or the comment.

## How it works

| Table | What |
| --- | --- |
| `push_devices` | One row per browser: its owner, a name, and its encrypted address and keys |
| `push_deliveries` | The last news sent to a device about a task, which is what stops it being sent twice |
| `notification_badges` | Each person's last number, its version and its stream |

- **Once each.** What a device is told is decided while its row is locked, from the task as it is at that moment, and claimed before anything is sent. So two processes at once send one message, and a device that was removed, paused or taken over a moment ago gets none. The lock is never held while a push service is called. Each attempt has its own claim, and its result is recorded only if that claim still stands, so a slow answer about old news can't change what newer news recorded. When the task stops needing the person the claim goes, so the same thing happening later is news again.
- **Always the latest number.** It is worked out from the tasks while the person's row is locked, just before sending. Its version goes up when it changes, and a browser ignores an older version, so late messages can't put an old number back.
- **Across devices.** An open Pilot asks for the number when it loads, when it is returned to, and every two minutes. A closed app catches up when it is opened or gets its next push. Pilot sends no silent pushes to clear a number, because Safari withdraws permission after one.
- **The bell keeps up.** A page that stays open asks for its bell again at the same moments as the number, and when Pilot finishes on the open task, so the icon can't show a task that the bell leaves out (`resources/js/needs-you.js`). It lists the open team's tasks first, then those of every other team that isn't muted. A muted team's tasks show only while that team is open, and never count towards the number.
- **Whose news it is.** The browser keeps a record of who last signed in. The worker shows a message's details only when that record names its recipient. In every other case, broken storage included, it shows "Open Lifna Pilot to see what needs you" and leaves the icon alone.
- **Failures.** 404 and 410 mark the device expired; it registers itself again if its browser comes back within 30 days. 429, 5xx and network errors are retried after 5, 15, 60 and 240 minutes. Any other answer isn't retried. A failure is logged without the address and never affects the task.
- **Who holds a device.** Signing out pauses the device and signing in as the same person resumes it. Someone else turning notifications on in that browser takes it over. Changing a password removes the person's other devices; a reset, block or erasure removes all of them.
- **Lock screens.** A message says what is needed and in which team. The task's title is added only if the person turns **Show task names** on.

## What each platform can do

| | Push | Number on the icon |
| --- | --- | --- |
| iPhone and iPad, 16.4 and later | From the Home Screen app only | Yes, once notifications are allowed |
| Safari on Mac | Yes | When added to the Dock |
| Chrome and Edge on Windows and Mac | Yes | When installed |
| Chrome on Android | Yes | No number is set by Pilot. Android marks the icon itself while a notification is showing |
| Firefox | Yes on desktop and Android | No |

Private windows, and browsers inside other apps, usually offer neither. The settings page looks at what the browser can do, not at which browser it is, and says what is missing.

## Check it on real devices

Automated tests can't cover a real push service, a lock screen or a Home Screen icon. Use a preview with `PILOT_DEMO_PUSH=true` and its own key pair (`docs/demo-environments.md`), or any https installation. Do steps 1 to 11 on each device.

| # | Do this | Expect |
| --- | --- | --- |
| 1 | iPhone or iPad only: open Settings, Notifications in Safari | Steps for adding Pilot to the Home Screen, and no Turn on button |
| 2 | Install Pilot (iPhone, iPad: Share, Add to Home Screen. Chrome, Edge: Install app) and open it from its icon | Pilot's icon and name, no browser bar, and nothing asks for permission |
| 3 | Settings, Notifications, **Turn on**, then allow | "On", and the device in Your devices with the right name |
| 4 | **Send a test**, then lock the device | One notification with Pilot's name and icon |
| 5 | Close Pilot. From another device or account, get a task to a plan you must approve | One notification: what is needed and the team, no task title. The icon shows the right number (not on Android or Firefox) |
| 6 | Tap it | Pilot opens on that task |
| 7 | Approve the plan with Pilot open | The number drops within a moment |
| 8 | Deal with a task on another device, then open Pilot here | The number is right as soon as it opens |
| 9 | Sign out | The number goes. Another task needing you sends nothing here. Signing in again resumes without asking |
| 10 | Sign in there as someone else, then get a task to need the first person | Nothing arrives, or at most "Open Lifna Pilot to see what needs you". No first-person details, notifications or number remain |
| 11 | Block notifications in the device's own settings, then open Settings, Notifications | It says they are blocked and how to allow them |
| 12 | On a phone that had Pilot installed before this release, open the old icon | The same app. Installing again doesn't add a second one |
| 13 | iPhone: turn on a Focus mode, then get a push | It is held or shown as that Focus says |
