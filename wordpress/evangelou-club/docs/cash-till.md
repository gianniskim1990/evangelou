# Cash at the till (STAGE-09, owner decisions D35 / D36 / D37)

Status: design written first (this file), then implemented behind a new opt-in constant. Nothing here is enabled,
merged, deployed or migrated. Staging only.

## Owner decisions this round implements

- **D35** the shop wants customers to be able to pay the 20 EUR monthly Club subscription **in cash at the shop**,
  besides bank transfer. This replaces the old rule D15 «bank transfer only» **for the Club product, only when the new
  constant is on**. With the constant off, D15 and every earlier behaviour are exactly as before.
- **D36** the cash is confirmed **from the till tablet** (the shared staff account, decision D18: one shared account,
  no per-person accounts or PINs). Accepted consequence: the action is attributed to the shared account / the tablet
  session, not to a person.
- **D37** the customer **first registers himself** from his phone (the existing join flow, including accepting the
  terms), **then** pays in the shop. The staff never creates an account and never accepts terms for a customer.

Findings of the technician's staging test that this round also answers:

1. After registration the customer got no clear message about the next steps. The order is created at the WooCommerce
   checkout, not at registration. -> A clear Greek «next steps» text at the end of the join flow (both payment ways) and
   on the WooCommerce order-received page of a Club order.
2. There was no way to activate a subscription for a customer who pays cash. -> The «Νέα συνδρομή με μετρητά» action on
   the till tablet.

## Switch

```php
define('EVC_CLUB_CASH_TILL_ENABLED', true);   // boolean true only; default OFF
```

`EVC_Cash_Till_Feature::enabled()` is true only for the boolean `true` **and** only when the surfaces it needs exist:
`EVC_CLUB_STAFF_ENABLED` (the till tablet), `EVC_CLUB_WC_COMPLETION_ENABLED` (the trusted confirmation machinery),
`EVC_CLUB_ONBOARDING_ENABLED` (the join flow, which itself needs the customer flag), and a configured commerce source
and Club database (the same constants the completion path needs). Anything missing = nothing of the cash path is
registered, constructed, hooked or shown, and the join flow and the till look exactly as before. The readiness page
gets one row (see «Readiness»).

The cash admin list (a submenu of the Club menu) additionally needs `EVC_CLUB_ADMIN_TOOLS_ENABLED` (the menu it hangs
under); without it the activations still work and are audited, only the page is missing.

## What the customer sees (join flow)

After registration and the terms, the offer step offers two ways: **«Τραπεζική κατάθεση»** (the existing button; goes to
the WooCommerce checkout) and **«Πληρωμή στο κατάστημα με μετρητά»**. The cash choice **creates no order**: a new
`POST /join/cash` (customer session, same nonce / origin rules as `/join/checkout`) only runs the same guards as the
checkout hand-off and answers `{"result":"ok","next":"cash"}`; the app then shows a screen that says: go to the till, say
your name or e-mail, pay 20,00 euro, the subscription starts as soon as the shop confirms, and what you see until then.
The existing guards apply: a member who is already active, pending or unverified, or who has an open Club order, is sent
to the member area instead (the same `next_step()` as the checkout). A customer without accepted terms is sent to the
terms step. With the constant off, the route does not exist and the offer step is unchanged.

The WooCommerce order-received page of a Club order shows the bank-transfer next steps, **only while the cash constant
is on** (the note is registered only then; with the constant off the page is exactly as before): what to pay and where
to look for the bank details, and that the subscription starts only after the shop confirms the deposit (not
instantly). It appears only while the order is **pending, on hold or processing** (never for a completed, cancelled,
refunded or failed order, and never for the cash orders the till creates). The hook is `woocommerce_thankyou`: in
WooCommerce 11.2.1 it fires in the classic `thankyou.php` and, in the Block Checkout order-confirmation, inside the
default «Additional information» block (`AdditionalInformation.php`). So it works in both, as long as the shop's
order-confirmation template keeps that block; a custom template without it hides the note (to verify on the staging
site, see go-live.md).

## What the tablet can do (and cannot)

A new card on the till home, **«Νέα συνδρομή με μετρητά»**, only when `GET /session` reports `features.cash_till: true`
(the constant on and every prerequisite ready). The flow:

1. **Search** (`POST /till/cash/search`, body `{"query": "…"}`): by **e-mail** (the whole address), **phone** (WooCommerce
   billing phone, digits, at least 8) or **surname** (at least 3 letters). The surname is a **prefix** match, with
   accents, case and the final sigma ignored on both sides (typing «Παπαδοπουλος» finds «Παπαδόπουλος»; «πουλος» finds
   nothing). The database reads at most 25 candidates, **newest account first**, and the PHP rule is the authoritative
   check (the SQL `LIKE` only narrows the candidates and relies on the WordPress accent-insensitive collation). The
   answer lists the customers who are **ready first**, then the others, at most **5** in all. Rate limits: see
   «Limits» below. Only customers who **registered
   themselves and accepted the current terms** appear (a WordPress user with the WooCommerce `customer` role and the
   current `_evc_club_terms` acceptance; never staff, administrators, shop managers). A result carries only: an opaque
   reference (user id + keyed HMAC bound to this tablet session), the first name + the first letter of the surname, a
   **masked e-mail** (`m***@g***.com`), and a status (`ready`, `already_active`, `open_order`). No phone, no full
   surname, no address, no order data. The reference does contain the customer's WordPress user id, so the tablet
   can read it, but the server accepts it only together with the keyed HMAC that is bound to this tablet session: it
   cannot be guessed, changed or reused in another session.
2. **Prepare** (`POST /till/cash/prepare`, `{"ref": "…"}`): re-checks the customer, answers name, the masked e-mail,
   **«20,00 €»** and a short-lived (3 minutes) confirmation token bound to this session and this customer. Nothing is
   created. The confirm screen shows the name and the masked e-mail, so the staff member can tell two customers with
   the same name apart.
3. The screen shows the customer and the amount. The staff member presses **«Εισπράχθηκαν 20 €»**; the tablet then
   shows a **second, explicit step** («Ναι, εισπράχθηκαν — ενεργοποίηση» / «Όχι, πίσω»).
4. **Activate** (`POST /till/cash/activate`, `{"ref":"…","token":"…"}`): the server **requires the token of step 2**
   (so a single stray request never activates anything), re-checks everything, then runs the trusted machinery below.
   Answers: `activated`, `already_active` (the double-click / retry answer: **no second order, no second month**),
   `open_order`, `not_eligible`, `token_expired` (the 3-minute confirmation ran out: the tablet goes back to the
   results with «η επιβεβαίωση έληξε», creates nothing and is not audited), `pending` (the payment is recorded and the
   recovery step is still retrying: do not activate again), `manager_required` (the payment is recorded but the
   recovery step stopped for good: the manager must act, the tablet says so), `failed` (stopped **before** anything
   was claimed), 429, 503. A `pending` answer is given only for a follow-up that starts with `open:` (the retry list of
   the recovery step); any other follow-up (`manager:...`) is `manager_required`.

There is **no** reversal, refund, cancellation, edit or list on the tablet, and no way to create an account, accept terms,
change a price, pick another product or another amount. The tablet cannot confirm a bank-transfer order, cannot complete
or change any WooCommerce order, and cannot do anything except the one activation above for one customer found by the
search of the same session.

## The trusted machinery (what an activation does)

An activation REUSES the STAGE-03D completion path; it adds no second way to grant a membership.

1. Permission: the shared Club staff account (`EVC_Staff_Auth`, capability `evc_redeem_benefit`, the restricted-account
   check, the 12 h / 30 min session policy) **and** the constant. The staff id is always `get_current_user_id()`.
2. Under the **member lock** of the customer (`EVC_Member_Lock`, the same one every confirmation takes), inside
   `EVC_Wc_Completion_Confirmer::confirm_till_cash()`:
   - the eligibility is **re-checked inside the lock** (not only before it): no active Club row, no open Club order (an
     order in `pending` / `on-hold` / `processing`, or a completed one whose confirmation is still open), the terms
     accepted, the actor is the restricted staff account and not the customer;
   - a **real WooCommerce order** is created for the customer: exactly one line item, the Club product, quantity 1, EUR,
     total 20.00 (the same shape the reader and the confirmer require), payment method id `bacs` (kept so the reader,
     the policy and the issuer need no change) with the **payment method title «Μετρητά στο κατάστημα»**, created via
     `evangelou_club_till_cash`, a private order note, and the order meta `_evc_club_till_cash` = a keyed HMAC of
     (order id, customer id) (so only the Club can mark an order as a till-cash order; an administrator editing meta by
     hand cannot forge it);
   - the order is set to «Ολοκληρωμένη» **inside a scoped, one-order window** that the confirmer itself opens: the
     completion hook recognises the window and does not treat the status change as an ordinary (unattested) completion;
     it still withholds PMPro WooCommerce's own callback, exactly like every Club-order completion;
   - then the **same claim + pipeline** as a bank-transfer confirmation: signed completion marker and open follow-up
     index, pre-flight (`site_problem`, `membership_problem`), fresh plan, signed `planned` intent, armed issuance guard
     and the add-on's issuing function with exact dates, fresh re-read, `issued`, `record_expecting`, `recorded`. The
     PMPro level and the dates follow the same rules (early / late renewal, one calendar month, Athens time);
   - the Club payment provenance (`evc_pay_movements` + alias + period) is recorded; the member row (`evc_members`),
     the FluentCRM tag sync hooks and the issuance guard behave exactly as for a bank-transfer confirmation (they hang
     on the recorded confirmation, not on who clicked).
3. If the pipeline cannot finish now (lock lost, Club DB down, ...): the order stays «Ολοκληρωμένη» with its claim open and
   the **15-minute recovery step finishes it** (the tablet is told «pending, do not retry»; a retry is refused because
   the order is open). If it fails for a reason that will not clear **before** the payment claim (a conflict, a refusal
   at the start): the order is **cancelled** with a private note, nothing is issued, the card is untouched and the staff
   member can try again (the answer is `failed`). If it stops for good **after** the claim, the order is **not**
   cancelled (the money was taken): it keeps a `manager:` follow-up, the tablet answers `manager_required`, the owner
   list shows the row with **«χρειάζεται έλεγχο»**, and the administrator decides in WooCommerce (finish or reverse).

#### An order left in the middle (orphan pending order)

The till creates the order as pending and completes it a moment later. If PHP dies (fatal error, timeout, power cut)
between those two steps, a pending cash order remains: the customer is then blocked as `open_order` (the search shows
it), the tablet may have said «unknown», and the owner list marks the row «χρειάζεται έλεγχο: η παραγγελία έμεινε στη
μέση». Nothing is activated and nothing is charged. The administrator opens the order in WooCommerce and either
**cancels** it (the customer is free again, the shop can repeat the cash activation) or, if the cash was really taken,
**completes it as an administrator** (an ordinary order confirmation, as for a bank transfer). There is no automatic
sweep, on purpose: cancelling a pending order automatically could race a slow request that is about to complete it.

### Authority and evidence (what is recorded where)

| Fact | Where | Value |
|---|---|---|
| Who confirmed | Club DB `evc_audit_events` (`wc_completion_confirmation`), `staff_wp_user_id` | the shared staff account's WordPress id (D36: not a person) |
| Which way | the same event, `details.channel` | `till_cash` |
| Authority of the payment | Club DB `evc_pay_movements.authority` | `manual_admin` (see «Deviation» below) |
| Evidence of the payment | Club DB `evc_pay_movements.evidence_kind` | `staff_cash_confirmation` (new, allowed by `EVC_Payment_Evidence::kinds()`; the column is a free VARCHAR(32), no migration) |
| The order is a cash order | WooCommerce order: payment method title «Μετρητά στο κατάστημα», meta `_evc_club_till_cash`, `created_via` | revenue shows in WooCommerce reports as an order paid in cash |
| Tablet / session | the cash audit (below): a keyed one-way session reference, never the cookie or token | |

**Deviation (no migration):** the brief suggested the authority `till_cash`. The Club DB has a CHECK constraint
`ck_pay_mv_authority CHECK (authority IN ('gateway_api','order_state','manual_admin'))` (migration 002, already
applied and never edited), so a new authority value would need a new migration. A migration is not allowed this round,
so the authority stays `manual_admin` (it **is** a manual confirmation) and the *kind* of confirmation is carried by
the evidence kind `staff_cash_confirmation`, by the channel `till_cash` of the audit event, and by the order meta. If the
owner later wants a distinct authority value in the Club DB, that needs migration 006 (a CHECK change on
`evc_pay_movements` and `evc_pay_corrections`) and the owner's approval; nothing else in this design depends on it.

### Why the shared account is allowed here and nowhere else

`EVC_Wc_Completion_Confirmer::actor_problem()` refuses the shared staff account (`club_staff_account`) for the
**WooCommerce-completion path**, and that refusal is **untouched**: the staff account still cannot confirm a bank-transfer
order, complete any order, or confirm anything through that path (tests prove it). The cash path is a **separate, narrow,
explicitly gated entry**: `confirm_till_cash()` is the only method that may accept the staff account, only while the
confirmer's till window is open for that one order created by that very call, only for an order carrying the HMAC cash
marker, only for the restricted staff account (`EVC_Staff_Role::is_restricted_staff_account`), and only with the
constant on. The recovery step re-opens the window only for an order whose HMAC marker verifies and whose signed
completion marker names a staff account that is **still** the restricted staff account; a demoted or deleted account is
not re-trusted (same rule as the bank-transfer recovery).

## Safeguards

- **(a) One activation per customer, idempotent.** Refused while the customer's Club membership is active (even an early
  renewal: cash renewals are taken after the month ended, see «Open questions») or while an open Club order exists. The
  check runs inside the member lock, so a double-click, a retry or two tablets at once create exactly one order: the
  second caller gets `already_active` / `open_order` and creates nothing.
- **(b) Audit.** Every activation attempt that reaches the machinery is written to (1) the Club DB audit table by the
  existing confirmer (`wc_completion_confirmation`, channel `till_cash`, the staff user id, opaque order / movement
  references, outcome; never names, e-mails or exception texts), and (2) a bounded WordPress option
  `evc_club_cash_till_audit` (newest 300 entries, each: UTC time, one-way tablet-session reference, customer WordPress
  id, order id, outcome, reason code; no name, e-mail, phone or password; appended under a MySQL named lock so
  concurrent writers do not lose entries). Searches are rate limited but not individually logged (a counter only).
- **(b2) Limits (exact).** Per tablet session (one login of the till account): **30 searches and 10 activations per 5
  minutes**, then 429. Every new login starts a new budget. There is **no total and no daily cap and no alert**: anyone
  who knows the till password can keep searching in 5-minute steps. This is a known, accepted limit (owner question 6).
  The counters are options named `evc_ct_rl_<bucket>_<hash>` (one row per bucket and tablet session, 24 hex digits of
  the session hash, no personal data); they are small, overwritten in place and never cleaned automatically (one row
  per login that used the feature). Deleting them is harmless.
- **(c) Owner list.** A read-only submenu **«Μετρητά στο ταμείο»** under the Club menu (capability `evc_manage_club`
  with `manage_options`, never the staff role; a read-only page: no form, no POST, no action) listing the latest
  cash activations: date, customer (the name only), order number (a link to the order), amount, the order status and,
  where something is wrong, a line «χρειάζεται έλεγχο» (a manager follow-up, or an order that is still pending / on
  hold / processing / failed). A second table shows the audit option with the outcomes in Greek (an unknown code shows
  «Άγνωστο»). Its source is the WooCommerce orders that carry a **verified**
  cash marker, so it reconciles with the revenue and the till; a cancelled / refunded order shows its status.
- **(d) Reversal only by an administrator, from WordPress.** A mistake (cash not really received, wrong customer) is
  undone by cancelling or refunding that order in the WooCommerce admin (**«Ακυρωμένη»** / full refund), which the
  existing STAGE-03D cancellation path already turns into a correction that freezes the card (decision 2 of STAGE-03D).
  There is no reversal, cancel or refund route on the tablet, by design.

## Threat model

| Threat | Mitigation |
|---|---|
| Staff account used to grant memberships freely (the shared account is shared) | One order + one month per activation, 20.00 EUR order visible in WooCommerce revenue and in the owner list; only customers who registered and accepted terms; max one open / active per customer; search and activation rate limited per session; every activation audited with the session reference; the owner reconciles the list with the till; reversal by an administrator. **Accepted trade-off (D18 / D36): the account is shared, so a dishonest staff member cannot be told apart from another; the control is the money reconciliation, not identity.** |
| Staff browses customers' personal data | Search only by what the customer says at the till (whole e-mail, phone digits, surname prefix >= 3), at most 5 results, masked e-mail, first name + one letter, rate limited, no list, no page through results. |
| Stolen / replayed activation request | CSRF: the staff REST cookie + `X-WP-Nonce` (the existing staff REST rules); the `ref` and the confirmation token are bound to the tablet session and expire; the server needs the prepare step's token. |
| Double charge, double activation, race between two tablets | The check and the creation are inside one member lock; a second request sees the first one's order / membership. |
| A cash order faking a confirmation for a bank-transfer order | The cash path never completes an existing order: it creates its own order inside the call. `actor_problem()` for the ordinary path is untouched. |
| An administrator marks any order as «cash» to bypass the bank-transfer rules | The marker is an HMAC of (order id, customer id) with the Club's secret; hand-edited meta does not verify; the ordinary completion path ignores it. |
| Customer pays cash, gets nothing | The activation runs while the customer stands at the till; if the Club DB is down the order stays completed with its claim open and the recovery finishes it within 15 minutes; the tablet says so. |
| The cash order's WooCommerce e-mails / FluentCRM | Same as any completed order: the WooCommerce «completed order» e-mail goes to the customer (a receipt), FluentCRM's WooCommerce sync sees a normal order (D20 settings unchanged). |
| Tablet lost | Unchanged: an administrator revokes the staff sessions (`admin-tools.md`); without a session none of the routes works. |
| Constant off | Nothing is registered: the routes, the page, the offer button and the config key do not exist (tests prove it). |

## Admin reversal, step by step (documented in go-live as well)

1. WordPress admin → WooCommerce → Orders → open the order whose number is in «Μετρητά στο ταμείο».
2. Set the status to **«Ακυρωμένη»** (or issue a full refund). The Club freezes the card at once (`voided` / `refunded`
   correction) and keeps the audit. A re-completion of that order is refused; a new activation (a **new** order) is
   possible once the next steps of the existing rule allow it (STAGE-03D «Not solved» about a new order during a frozen
   period applies unchanged).
3. Refund the cash at the till by hand if the money is to be given back.

## Greek copy (one place for the owner's review)

The same strings live in two files only: `app/src/club/cashTillCopy.ts` (the apps) and
`includes/cashtill/class-evc-cash-till-copy.php` (the server: thank-you page, order note, payment method title, admin
page). A test asserts every string below appears in this file (so this list cannot drift from the code). The final text
is listed in the **«Greek copy as shipped»** section at the end of this file.

## Readiness

One new read-only row, `flag_cash_till` («Μετρητά στο ταμείο (EVC_CLUB_CASH_TILL_ENABLED)»), at the end of the flags
section of the readiness page: OFF while the constant is not defined, WRONG when it is defined but not the boolean
`true`, WRONG when it is on but a prerequisite is missing (the Greek detail names which one: the till flag, the
WooCommerce completion flag, the join flow with the customer page), OK when it is on and every prerequisite is on.
The prerequisites are not separate rows: the detail text of this one row names what to switch on. The thank-you text
(order-received page) is shown only while this feature is on; the read-only owner list (admin submenu) additionally
needs the admin-tools flag, because it hangs under the Club menu that flag creates.

## Tests and mutants

See `memory.md` «STAGE-09». Unit: pure rules (search normalisation, folding, masking, tokens, copy). WordPress suites
`wp-cash-till-off` and `wp-commerce-cash-till-off` (the **upgrade** proof: staff, customer, onboarding and completion
all on, the cash constant undefined: no route, no menu, no hook, no session flag, no join cash option, no thank-you
note, the classes refuse to be built; a mutant that ignores the constant is killed there). WordPress suites:
`wp-cash-till` (constant on, no commerce plugins: routes, permissions, search, privacy, rate limit, audit, admin page,
join route, thank-you page, constant-off proofs) and `wp-commerce-cash-till` (the real WooCommerce / PMPro stack, both
order storages: the full activation, idempotency, race, recovery, reversal, and the proof that the shared staff account
still cannot confirm a bank-transfer order or anything else). Frontend: join offer / cash screen, till flow, API parsers.
Packager rules (php-guards) pin who may construct what.

## Open questions / risks for the owner

1. **Cash renewal during an active month.** The brief's rule (a) refuses a cash activation while the membership is
   active, so a member renewing in cash must wait until the month ended (the late-renewal rule then starts a new run).
   The STAGE-03D machinery could also do an early renewal; that needs the owner's decision (it is a business rule).
2. **A customer who already created a bank-transfer order and now wants to pay cash.** The open order blocks the cash
   activation (no double order). The shop cancels the open order in WooCommerce, then the customer can pay cash.
3. **Shared account.** See the threat model: no individual accountability on the tablet (D18 / D36). The audit names the
   tablet session, not a person.
4. **A distinct `till_cash` authority in the Club DB** needs migration 006 (see «Deviation»).
5. **Tax / fees.** If the shop adds tax or a fee to the Club product, the 20.00 total check fails and the activation is
   refused (`failed`), exactly like the bank-transfer path.
6. **Search limits.** Today: 30 searches and 10 activations per 5 minutes per tablet session, a fresh budget per login,
   no daily cap and no alert. Does the owner want a daily cap or an alert for unusual use? (A decision; not built.)
7. **An order left in the middle** (see «An order left in the middle»): documented, with a manual step for the
   administrator; an automatic sweep is deliberately not built.

## Greek copy as shipped

Every sentence below is exactly what the product shows (a test compares them with the code). `{ΟΝΟΜΑ}` and `{ΠΟΣΟ}` are filled in by the program.

### Join page (customer's phone)

- Offer, both ways: Δύο τρόποι πληρωμής. Με τραπεζική μεταφορά: η πληρωμή γίνεται στη σελίδα παραγγελίας του καταστήματος και η συνδρομή ξεκινά όταν το κατάστημα δει την κατάθεση. Με μετρητά: πληρώνετε 20,00 € στο ταμείο και η συνδρομή ξεκινά όταν το ταμείο επιβεβαιώσει την πληρωμή.
- Button: Πληρωμή στο κατάστημα με μετρητά
- Cash screen title: Πληρωμή στο κατάστημα
- Cash screen lede: Ο λογαριασμός σας είναι έτοιμος. Μένει μόνο η πληρωμή στο ταμείο.
- Cash screen step 1: Πηγαίνετε στο ταμείο και πείτε το όνομά σας ή το e-mail που δηλώσατε.
- Cash screen step 2: Πληρώνετε 20,00 € με μετρητά.
- Cash screen step 3: Το ταμείο ενεργοποιεί τη συνδρομή σας. Τότε η κάρτα μέλους με το QR εμφανίζεται στον λογαριασμό σας.
- Cash screen note: Μέχρι τότε η εφαρμογή γράφει ότι δεν υπάρχει ενεργή συνδρομή, και αυτό είναι φυσιολογικό. Δεν χρειάζεται να κάνετε κάτι άλλο από το κινητό.
- Buttons: Ο λογαριασμός μου / Προτιμώ τραπεζική μεταφορά

### Till tablet

- card.title: Νέα συνδρομή με μετρητά
- card.hint: Για πελάτη που έχει ήδη φτιάξει λογαριασμό από το κινητό του και πληρώνει 20 € στο ταμείο.
- search.title: Βρείτε τον πελάτη
- search.label: E-mail, τηλέφωνο ή επώνυμο
- search.hint: Ολόκληρο το e-mail, τουλάχιστον 8 ψηφία του τηλεφώνου ή τουλάχιστον 3 γράμματα του επωνύμου.
- search.submit: Αναζήτηση
- search.busy: Αναζήτηση…
- search.back: Πίσω
- results.title: Επιλέξτε τον πελάτη
- results.empty: Δεν βρέθηκε πελάτης. Ο πελάτης πρέπει πρώτα να φτιάξει λογαριασμό από το κινητό του και να αποδεχτεί τους όρους.
- results.choose: Επιλογή
- results.again: Νέα αναζήτηση
- results.ready: Έτοιμος για ενεργοποίηση
- results.already_active: Έχει ήδη ενεργή συνδρομή
- results.open_order: Έχει ανοιχτή παραγγελία: ζητήστε από τον υπεύθυνο να την κλείσει
- confirm.firstTitle: Εισπράξατε τα μετρητά;
- confirm.firstBody: Πελάτης: {ΟΝΟΜΑ} ({E-MAIL}). Ποσό: {ΠΟΣΟ} €.
- confirm.firstYes: Εισπράχθηκαν 20 €
- confirm.secondTitle: Τελική επιβεβαίωση
- confirm.secondBody: Θα ξεκινήσει η συνδρομή του πελάτη {ΟΝΟΜΑ} ({E-MAIL}) για {ΠΟΣΟ} €. Από το ταμείο δεν γίνεται αναίρεση.
- confirm.secondYes: Ναι, εισπράχθηκαν: ενεργοποίηση
- confirm.no: Όχι, πίσω
- confirm.busy: Ενεργοποίηση…
- done.activated.title: Η συνδρομή ξεκίνησε
- done.activated.body: Η κάρτα μέλους με το QR εμφανίζεται τώρα στον λογαριασμό του πελάτη.
- done.already_active.title: Έχει ήδη ενεργή συνδρομή
- done.already_active.body: Δεν ενεργοποιήθηκε δεύτερη συνδρομή και δεν χρειάζεται να εισπράξετε ξανά.
- done.open_order.title: Υπάρχει ανοιχτή παραγγελία
- done.open_order.body: Δεν ενεργοποιήθηκε τίποτα. Ο υπεύθυνος πρέπει να κλείσει πρώτα την ανοιχτή παραγγελία του πελάτη.
- done.not_eligible.title: Δεν μπορεί να ενεργοποιηθεί
- done.not_eligible.body: Δεν ενεργοποιήθηκε τίποτα. Ο πελάτης πρέπει να έχει λογαριασμό από το κινητό του και αποδεκτούς όρους.
- done.pending.title: Η ενεργοποίηση ολοκληρώνεται
- done.pending.body: Η πληρωμή καταγράφηκε. Η συνδρομή θα ξεκινήσει μέσα στα επόμενα λεπτά. Μην την ξαναενεργοποιήσετε από το ταμείο.
- done.manager_required.title: Χρειάζεται έλεγχο από τον υπεύθυνο
- done.manager_required.body: Η πληρωμή καταγράφηκε, αλλά η συνδρομή δεν ξεκίνησε. Ειδοποιήστε τον υπεύθυνο και μην την ξαναενεργοποιήσετε από το ταμείο.
- done.failed.title: Δεν ενεργοποιήθηκε
- done.failed.body: Δεν ξεκίνησε συνδρομή. Αν ο πελάτης έχει πληρώσει, δοκιμάστε ξανά ή ενημερώστε τον υπεύθυνο.
- done.unknown.title: Δεν επιβεβαιώθηκε το αποτέλεσμα
- done.unknown.body: Δεν ξέρουμε αν ξεκίνησε η συνδρομή. Μην πατήσετε ξανά ενεργοποίηση. Κάντε νέα αναζήτηση του πελάτη: αν έχει ήδη ενεργή συνδρομή, είναι έτοιμος.
- done.again: Νέα αναζήτηση
- done.home: Στην αρχική
- notices.rate_limited: Πολλές αναζητήσεις. Περιμένετε λίγα λεπτά και δοκιμάστε ξανά.
- notices.invalid: Γράψτε ολόκληρο το e-mail, τουλάχιστον 8 ψηφία του τηλεφώνου ή τουλάχιστον 3 γράμματα του επωνύμου.
- notices.unavailable: Η συνδρομή με μετρητά δεν είναι διαθέσιμη αυτή τη στιγμή.
- notices.offline: Δεν υπάρχει επικοινωνία με τον διακομιστή. Ελέγξτε το δίκτυο και δοκιμάστε ξανά.
- notices.error: Κάτι πήγε στραβά. Δοκιμάστε ξανά.
- notices.expired: Η επιβεβαίωση έληξε. Επιλέξτε ξανά τον πελάτη.

### Order page, WooCommerce admin and notes (server)

- PAYMENT_TITLE: Μετρητά στο κατάστημα
- NOTE_CREATED: Μετρητά στο κατάστημα: η συνδρομή πληρώθηκε στο ταμείο και επιβεβαιώθηκε από το ταμείο (κοινός λογαριασμός ταμείου).
- NOTE_CANCELLED: Μετρητά στο κατάστημα: η ενεργοποίηση δεν ολοκληρώθηκε και η παραγγελία ακυρώθηκε. Δεν δόθηκε συνδρομή.
- THANKYOU_TITLE: Τι κάνετε τώρα
- THANKYOU_STEP_PAY: Κάντε κατάθεση 20,00 € στον τραπεζικό λογαριασμό του καταστήματος, με τα στοιχεία που φαίνονται σε αυτή τη σελίδα. Στην αιτιολογία γράψτε τον αριθμό της παραγγελίας: %s.
- THANKYOU_STEP_WAIT: Η συνδρομή σας ξεκινά όταν το κατάστημα δει την κατάθεση και επιβεβαιώσει την παραγγελία.
- THANKYOU_STEP_APP: Όταν ξεκινήσει, η κάρτα μέλους με το QR εμφανίζεται στον λογαριασμό σας. Μέχρι τότε η εφαρμογή γράφει ότι δεν υπάρχει ενεργή συνδρομή, και αυτό είναι φυσιολογικό.
- THANKYOU_LINK: Στον λογαριασμό μέλους
- THANKYOU_CASH: Αν προτιμάτε να πληρώσετε με μετρητά στο κατάστημα, μιλήστε πρώτα με το κατάστημα: αυτή η παραγγελία πρέπει να ακυρωθεί από το κατάστημα πριν γίνει η πληρωμή στο ταμείο.
- ADMIN_MENU: Μετρητά στο ταμείο
- ADMIN_TITLE: Μετρητά στο ταμείο
- ADMIN_LEDE: Οι τελευταίες συνδρομές που ενεργοποιήθηκαν από το ταμείο με μετρητά. Συγκρίνετέ τες με τα μετρητά του ταμείου. Η σελίδα είναι μόνο για ανάγνωση.
- ADMIN_COL_DATE: Ημερομηνία
- ADMIN_COL_CUSTOMER: Πελάτης
- ADMIN_COL_ORDER: Παραγγελία
- ADMIN_COL_AMOUNT: Ποσό
- ADMIN_COL_STATUS: Κατάσταση παραγγελίας
- ADMIN_EMPTY: Δεν υπάρχουν ακόμη ενεργοποιήσεις με μετρητά.
- ADMIN_REVERSAL: Για λάθος εγγραφή: ανοίξτε την παραγγελία και αλλάξτε την κατάσταση σε «Ακυρωμένη» (ή κάντε πλήρη επιστροφή χρημάτων). Η κάρτα του πελάτη παγώνει αμέσως. Από το ταμείο δεν γίνεται αναίρεση. Αν πρέπει να επιστραφούν τα μετρητά, γίνεται με το χέρι.
- ADMIN_UNREADABLE: Η λίστα δεν μπορεί να διαβαστεί αυτή τη στιγμή.
- ADMIN_AUDIT_TITLE: Πρόσφατες προσπάθειες από το ταμείο
- ADMIN_AUDIT_COL_OUTCOME: Αποτέλεσμα
- ADMIN_AUDIT_COL_SESSION: Συσκευή ταμείου
- ADMIN_NEEDS_CHECK: Χρειάζεται έλεγχο: η πληρωμή καταγράφηκε αλλά η συνδρομή δεν ξεκίνησε. Ανοίξτε την παραγγελία και ειδοποιήστε τον υπεύθυνο.
- ADMIN_NEEDS_CHECK_STALE: Χρειάζεται έλεγχο: η παραγγελία έμεινε στη μέση. Ακυρώστε την, ή ολοκληρώστε την ως διαχειριστής αν ο πελάτης πλήρωσε.
- OUTCOME_ACTIVATED: Ενεργοποιήθηκε
- OUTCOME_ALREADY_ACTIVE: Είχε ήδη ενεργή συνδρομή
- OUTCOME_OPEN_ORDER: Υπήρχε ανοιχτή παραγγελία
- OUTCOME_NOT_ELIGIBLE: Δεν επιτρέπεται
- OUTCOME_PENDING: Σε εξέλιξη
- OUTCOME_MANAGER_REQUIRED: Χρειάζεται έλεγχο
- OUTCOME_FAILED: Δεν ενεργοποιήθηκε
- ADMIN_AUDIT_EMPTY: Δεν έχουν καταγραφεί προσπάθειες.
- MSG_CASH_UNAVAILABLE: Η συνδρομή με μετρητά δεν είναι διαθέσιμη αυτή τη στιγμή.
- MSG_CASH_QUERY: Γράψτε ολόκληρο το e-mail, τουλάχιστον 8 ψηφία του τηλεφώνου ή τουλάχιστον 3 γράμματα του επωνύμου.
- MSG_CASH_REFUSED: Η συνδρομή δεν μπορεί να ενεργοποιηθεί για αυτόν τον πελάτη.
