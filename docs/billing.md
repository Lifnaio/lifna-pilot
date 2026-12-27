# Billing

Paid plans are for Lifna-managed Pilot. A self-hosted install leaves `PILOT_BILLING` off: there is no billing page, no Stripe webhook and no plan limits. See decisions A21, A22, A83, A87 and A88.

## Plans

| Plan | Price | Limits |
| --- | --- | --- |
| Starter | Free | 3 active repositories, 3 seats (including pending invitations), 25 new tasks a month |
| Team | £20 a seat a month, or £16 a seat a month paid yearly. Go-live offer for the first 12 months: £15, or £12 paid yearly | None: unlimited repositories and tasks |
| Self-hosted | Free and open source | None (`PILOT_BILLING` off) |

Owners, admins and developers are seats. Reviewers and viewers are free on every plan and never count against Starter. Workflow building and automated security updates are on every plan, Starter included. AI usage is not part of the plan and carries no markup: each team uses its own AI provider key.

**Active repository**: a repository connected to the team in Pilot, as listed under Repositories, whatever state its tasks are in. Removing a repository from Pilot frees its place; the repository on GitHub or GitLab is untouched and its finished tasks stay readable. A repository can be connected to a team only once, and every repository on the team counts, whichever internal group holds it. The check and the insert run in one transaction with the team row locked, so two people adding at once can't both take the last place (`Billing::addingRepository`).

The limits apply to starting new things: repositories, paid members and tasks. Work on existing tasks carries on. A team that already has more than Starter allows, for example repositories connected before billing was turned on, keeps all of it; the billing page explains that only adding more is refused. Tasks a team deleted still count for that month. If a plan ends, the team's data is kept and the Starter limits apply again.

A failed payment keeps the Team plan while Stripe retries (`Cashier::keepPastDueSubscriptionsActive()`), and the billing page asks the owner to update their card.

## Choosing a plan

Every team starts with Starter's limits, but that isn't the same as choosing it. Until someone chooses, the team's owners see a "Choose a plan" reminder on every page, with a link to the billing page (decision A88). It goes when an owner presses **Stay on Starter**, subscribes, or a super admin gives the team a free plan. If that free plan ends and nobody has chosen, it comes back. A team whose subscription ended has already chosen, so it isn't asked again. Other members never see it, because only owners can choose.

The choice is `organisations.starter_chosen_at`, recorded in the audit trail as `billing.starter_chosen`.

## Free trial

A team that has never had the Team plan can try it for 14 days, once, with no card and nothing in Stripe (decision A87). An owner starts it from the "Choose a plan" reminder, a plan limit message or the billing page. Teams set up before trials existed can start one too.

- **During the trial** the team is on the Team plan. Owners see the end date on every page until they choose: pay for the Team plan, or press **Move to Starter when it ends**. Paying starts on the day they choose it.
- **When it ends**, Starter applies to new work. Everything the team has keeps working, even above Starter's limits, and tasks made during the trial don't count towards Starter's monthly allowance. If the owner didn't choose, the reminder asks again.
- The go-live offer isn't used up by a trial. It still has to be taken by its last day.
- A team that has had a subscription or a free plan from a super admin can't start one.

The end date is `organisations.trial_ends_at`, Cashier's own column, which Cashier clears when a subscription starts. The start is in the audit trail as `billing.trial_started`. `PILOT_TRIAL_DAYS` sets the length, and `0` stops new trials.

## Go-live offer

A team choosing the Team plan for the first time by 31 March 2027 (UK time) gets 25% off for 12 months. It is described everywhere as a go-live offer with its end date and the price that follows, never as a crossed-out "was" price, because nobody has paid the full price yet and UK advertising rules treat that as misleading.

- Checkout adds it. Pilot creates one Stripe coupon, `pilot-launch-25-12m`, the first time it is needed, so there is nothing to set up in Stripe. Don't delete it there while the offer runs.
- A team that already has its own discount keeps that instead, and a team that has had a Team plan before doesn't get it again.
- The terms travel on the Stripe subscription, and the webhook copies them to the team, so the billing page can say when the price changes and recurring revenue takes the discount off. When the plan ends, they are cleared.
- Yearly plans get it on the first year's invoice. Someone who switches from monthly to yearly during their first 12 months gets it on that yearly invoice too.
- `PILOT_LAUNCH_DISCOUNT` is the percentage (`0` stops offering it) and `PILOT_LAUNCH_DISCOUNT_ENDS` the last day. Neither changes the price for teams already on it.

## Free plans and discounts

A super admin can give a team or personal workspace the Team plan for free, or a discount on it, from the team's page in the super admin area (decision A39).

- **Free plan**: Pilot treats the team as on the Team plan until the end date, if one was set, with no card and nothing in Stripe. When it ends, Starter applies to new work and nothing is deleted. A team paying through Stripe must cancel there first, or get a 100% discount instead, so it is never charged for a free plan.
- **Discount**: a percentage off for a number of months (up to 36) or for as long as the team pays. Pilot creates a Stripe coupon for that team only and puts it on the team's subscription, or keeps it for its next checkout. A new discount replaces the old one; removing it takes it off the subscription and deletes the coupon. The owner sees it on the billing page and on Stripe's invoices.

Every change is in the team's audit trail as `platform.free_plan_granted`, `…_ended`, `platform.discount_granted` or `…_removed`. The super admin Billing page lists every free plan and discount, and recurring revenue takes running discounts off.

## How it fits together

- `App\Services\Billing\Billing` holds the plan checks, seat count and the Stripe calls. Services call its `assert…` methods, which throw `PlanLimitReached`. It is never reported as an error: it renders as a "This needs the Team plan" message on the page the person came from, with a link to Billing for owners and "ask an owner" for everyone else. The add repository and new task pages show it before the form when the team is already at the limit.
- The `Organisation` is Cashier's billable model. Stripe's receipts go to the team's first owner.
- Only owners can open the billing page, start a checkout or open Stripe's customer portal. Card changes, invoices, VAT numbers, switching between monthly and yearly, and cancelling all happen in the portal.
- Adding, removing or changing the role of a member updates the subscription quantity after the response (`SyncBillingSeats`). Stripe prorates the change on the next invoice.
- Stripe's subscription webhooks keep Cashier's `subscriptions` table in step and are written to the audit log as `billing.subscription_started`, `…_updated` and `…_ended`.
- `invoice.payment_succeeded` webhooks are kept in `payments` (amount after VAT, VAT, currency, paid and renewal dates) by `RecordPayment`. The super admin Billing page adds them up as income received this month, expects renewals that fall due before the month ends, and estimates monthly recurring revenue from `seat_price` and each subscription's seats (`App\Services\Admin\IncomeReport`). Invoices paid before this was added are not in `payments`, and refunds are not subtracted; Stripe's dashboard is the full record.

## Setting it up

1. In Stripe, create a product "Pilot Team" with two recurring prices in GBP, per unit: £20 monthly and £192 yearly, both with tax not included (Stripe's automatic setting includes VAT in pound prices, while Pilot shows them plus VAT, and it can't be changed on a price later). Turn on Stripe Tax and register for UK VAT.
2. In the customer portal settings, allow updating payment methods, viewing invoices, updating tax ids, cancelling at the end of the period and switching between the two prices, with quantity changes off (seats follow members).
3. Add a webhook endpoint at `https://<your host>/stripe/webhook` for `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.updated`, `customer.deleted`, `payment_method.automatically_updated`, `invoice.payment_action_required` and `invoice.payment_succeeded`. Choose the API version Cashier uses (`Stripe\Util\ApiVersion::CURRENT`, `2026-08-26.dahlia` at Cashier 16.12).
4. Set `PILOT_BILLING=true`, `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `PILOT_STRIPE_PRICE_MONTHLY`, `PILOT_STRIPE_PRICE_YEARLY`, `CASHIER_CURRENCY=gbp` and `CASHIER_CURRENCY_LOCALE=en_GB`, then run the migrations.

Stripe charges its own prices, and Pilot shows `pilot.billing.seat_price`, so change both together. Test and live mode share nothing in Stripe: live mode needs its own product, prices, portal settings, webhook and secret, and a team that checked out in test mode has a test customer id that must be cleared before it can pay.

Without `STRIPE_WEBHOOK_SECRET` the webhook route is not registered at all, because an empty secret would let anyone sign a forged event.
