# Clauth support playbook

One entry per feature: what it does, where to find it, who it's for, common questions, common failures and fixes.
Started 2026-12-23; older features get entries as they are touched.

---

## Delete an organization (archive, then delete for good)

**Status:** Live since v0.34.0 (2026-12-23). Replaces the old "delete in 30 days, cancel until then" request.

**What it does:** Deleting an organization moves it to the archive first. Nothing is removed yet: the organization
disappears from every list, its people lose access to apps through it, and the apps it publishes stop signing anyone in.
From the archive a Clauth owner restores it (everything comes back as it was) or deletes it for good.

**Where to find it:**
- Delete: Organizations › *organization* › Settings › Danger zone › **Delete** (type the short name, then **Move to archive**).
- Archive: Organizations › **Archive** button (top right), or `/admin/archived-orgs`. **Restore** or **Delete for good** on each row.

**Who it's for:**
- Clauth owners: delete any organization, see the archive, restore, delete for good.
- An outside organization's own owners: delete (archive) their organization. They can't see the archive or restore;
  they ask Clauth.
- William's own businesses ("One of my own businesses"): only Clauth owners can delete them.

**What happens when:**
| | Archived | Deleted for good |
|---|---|---|
| Organization | Hidden everywhere (lists, switcher, API, sign-in) | Gone |
| People's access through it | Stops (tokens refresh fails; up to 15 min for a token already issued) | Removed |
| Apps it publishes | Stop signing anyone in, in every organization | Deleted with their clients and roles |
| Its sign-in addresses | Stop; sign-in falls back to the main address | Removed |
| People's accounts | Kept | Deleted only if they're in no other organization (archived ones count). Clauth owners always kept |
| Automatic delete | Outside organizations: 30 days after archiving (daily job `clauth:orgs-purge`, 04:40). William's own: never | |

**Common questions:**
- *Can I get it back?* Yes, until it's deleted for good: Archive › **Restore**. People sign in to its apps again;
  they may need to sign in once more because their app sessions were cut.
- *Why can't I delete it for good?* One of your own businesses that still publishes apps can't be deleted for good,
  because that would delete the apps (Xpenses, Commy…). Move each app to another organization first
  (App › Settings › Publisher), or delete the app, then try again. The dialog names the apps.
- *Can I reuse its short name?* Not while it's in the archive. Delete it for good first.
- *Can I download its data first?* Restore it, use Settings › Your data › **Export**, then delete it again.

**Common failures + fixes:**
- *An app stopped signing anyone in right after a delete:* its publisher was archived. Restore the organization,
  or move the app to another publisher first.
- *Someone still sees an archived organization's app for a few minutes:* access tokens already issued last up to
  15 minutes; refreshes are refused at once.
- *"Type the organization's short name to confirm":* the box needs the short name (e.g. `cakesbygrace`), not the full name.

**Related settings / data:** `organizations.deleted_at` (archived when set), `organizations.archived_by`;
`OrgLifecycle::archive / restore / purge / purgeBlocker`; audit events `org.archived`, `org.restored`, `org.purged`.

---

## Sign in and sign up with Google or Facebook

**Status:** Live since v0.35.0 (2027-01-01). Google's keys were added the same day; the Facebook
button stays hidden until its keys are added. Before this, both only worked for people who already had an account.

**What it does:** People press "Continue with Google" or "Continue with Facebook" instead of typing a password. Someone
new confirms their name, agrees to the terms and gets an account.

**Where to find it:**
- People: every sign-in page and **Create an account**; My account › Security to link or unlink.
  On the sign-in page the buttons sit below the email and password form since v0.37.1 (2027-01-02); before, they were above it.
- Google keys: `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` in the server's `.env`, then `config:cache`.
- Facebook keys: Platform sign-in & SMS › Facebook. **Manage** shows the redirect and data deletion URLs for Meta.
- Setup guide: https://helloclauth.com/docs/sign-in-providers/ (Google, Facebook).
- Public data deletion page: `/data-deletion`.

**Who it's for:** everyone signing in. Only Clauth owners add the keys. Each app's sign-in rules can turn a button off.

**Who gets an account:**
| | Result |
|---|---|
| App with open sign-up (Xpenses, Alab Sports) | Account, joins the app's organization with its sign-up profile |
| Anywhere else, "Anyone can create an account" on | Clauth account only; opens no app until invited |
| That setting off | Turned away: "There's no Clauth account for that sign-in" |

**Common questions:**
- *Why does Facebook ask for a code?* Facebook doesn't say whether an email is confirmed. The code proves it, once.
- *I already have an account. Will I get a second one?* Not if you use the email it's under: Google or Facebook is linked
  to it. Google's email, and Facebook's when it gives one, must be the same as the Clauth account's (from v0.38.1).
  Links made before that with another email keep working until they are unlinked.
- *"That Google account's email doesn't match this account":* pick the Google account with the same email as the Clauth
  account. If the Clauth email is the wrong one, an admin changes it first.
- *I unlinked Google and it's linked again:* pressing "Continue with Google" with the same email links it again.
- *I signed up with Google. How do I get a password?* "Forgot password?" on the sign-in page sets one.

**Common failures + fixes:**
- *"This account manages an organization, so we need your usual sign-in once":* after the emailed code, an admin signs in
  their usual way (with 2-step) in the same browser within 30 minutes, and Facebook is linked for them. Changed in v0.35.1:
  before, they were turned away ("Sign in with your password first") and had to link it from My account, which still works.
- *Google says "redirect_uri_mismatch", or Facebook "URL blocked":* the redirect URL at the provider must match exactly.
- *Facebook works only for you:* the Meta app is still in development mode. Publish it, and check `email` is allowed.
- *"Sign-in with that provider didn't finish":* wrong or expired secret, or Meta retired the API version. See
  `storage/logs`; `FACEBOOK_API_VERSION` changes the version (default v27.0).
- *"Too many new accounts for this email domain":* 20 sign-ups an hour per email domain (gmail.com counts as one).

**Related settings / data:** `social_identities`, `connections` (type `meta`), Settings › `account_signup`, each app's
sign-in rules (`registration`, `open_domains`, `open_profile`); `ProviderSignupController`, `Federated`; audit events
`user.signed_up` (with `via`), `security.social_linked`, `security.social_data_deleted`.

---

## CLBrain connector

**Status:** Built 2026-12-27 (v0.34.2), **not switched on** (`CLBRAIN_URL` unset in production; no organization mapped).
Connector 0.3.0 since v0.34.3 (2026-12-29): heartbeat, paused brains, setup call; Clauth linked to the CLBrain
Platform tab (`CLBRAIN_SETUP_KEY` set), still off.

**What changed in 0.3.0 (v0.34.3):**
- *Heartbeat:* `clbrain:orgs send` tells each brain every 15 minutes which package version runs and how many events
  wait or failed, so the CLBrain Platform tab shows it. `CLBRAIN_HEARTBEAT=false` stops it. Only runs while sending.
- *Paused brain:* a brain paused in the Platform tab answers 423; Clauth holds its events (no back-off, no failures)
  and sends them when it is resumed.
- *Setup call:* with `CLBRAIN_SETUP_KEY` set, the Platform tab can install Clauth for an organization itself:
  `POST /clbrain/setup` saves the brain's address, secret and organizations in table `clbrain_settings`, and
  `GET /clbrain/accounts` lists Clauth's organizations for its picker (id = the organization's **slug**, with the
  brain it feeds). Both answer only requests signed with the key; anything else gets 401. Without the key the routes
  don't exist (404). Settings in `.env` win over the setup call for a brain they already name.

**What it does:** Tells an organization's CLBrain brain (its long-term memory) about business changes in Clauth, in
plain sentences: someone joined or left the organization, their role in it changed, they were given, changed or lost a
role in an app, the organization was created, archived or restored, an app was connected to it or disconnected. Each
organization has its own brain; organizations not mapped to one send nothing.

**Never sent:** passwords, tokens, codes, secrets, sign-ins or failed sign-ins, IP addresses, email addresses, phone
numbers. Only names, the change, and links of the form `clauth:user/<sub>`, `clauth:org/<id>`, `clauth:app/<id>`.

**Where to find it:** No screen. Server settings in `shared/.env`, the command `php artisan clbrain:orgs`, the table
`clbrain_outbox`. Code: `config/clbrain.php`, `app/Services/BrainFeed.php`, `packages/clbrain/` (vendored connector,
see `packages/clbrain/VENDORED.md`).

**Who it's for:** Clauth owners / whoever runs the server. Organization owners see the result in their brain, not in Clauth.

**How to switch it on (needs the organization owner's OK):**
1. In the brain server: create the organization's brain (e.g. `cakes-by-grace`), then `clbrain source add clauth --org cakes-by-grace`; keep the secret it prints.
2. In Clauth's `shared/.env`:
   ```
   CLBRAIN_URL=http://127.0.0.1:8787/v1/orgs/{brain}/events
   CLBRAIN_ORGS=cakesbygrace=cakesbygrace          # <Clauth organization slug (or id)>=<brain slug>
   CLBRAIN_SECRET_CAKES_BY_GRACE=<secret from step 1>
   ```
   The organization slug is its short name (e.g. `cakesbygrace`); its id (the ULID in `/admin/orgs/<id>`) works too.
   Or, instead of steps 1–2: Platform tab › the organization › Install Clauth (uses the setup call; no `.env` edit).
3. `php artisan migrate --force` (creates `clbrain_outbox`; the release does this already), then `php artisan optimize`.
4. Make a small change (e.g. a role) and run `php artisan clbrain:orgs send`, then `clbrain:orgs status`: one row sent.
   The scheduler then sends every minute.
More organizations: add `slug=brain` pairs to `CLBRAIN_ORGS` (comma-separated) and one `CLBRAIN_SECRET_<SLUG>` each.

**Commands:** `php artisan clbrain:orgs send | status | stuck [hours] | retry <id> --brain=<slug> | prune [days]`.
Scheduled when `CLBRAIN_URL` is set: send every minute, stuck daily 07:00, prune weekly (sent rows older than 30 days).

**Common questions:**
- *Does a down brain slow Clauth or break sign-in?* No. Events wait in `clbrain_outbox` and go out oldest first when
  the brain answers again (retries back off up to 1 h).
- *Pause sending without losing events?* `CLBRAIN_ENABLED=false` (+ `optimize`): events keep queueing; set it back to catch up.
- *Turn it off completely?* Empty `CLBRAIN_URL` (+ `optimize`): nothing is written or sent any more.
- *Why didn't an old change show up?* Only changes made after switching on are sent; there is no back-fill.

**Common failures + fixes:**
- `clbrain [<slug>]: no secret (CLBRAIN_SECRET_…)`: the secret env key is missing or misspelled (upper case, dashes as underscores). Events stay queued.
- `clbrain:orgs stuck` lists rows with `HTTP 401`: wrong secret, or the source was not added in that brain. Fix, then they retry by themselves.
- Rows `failed` with `HTTP 400`: the brain refused the event; fix the cause, then `clbrain:orgs retry <id> --brain=<slug>`.
- Nothing is written for an organization: its slug or id isn't in `CLBRAIN_ORGS` (nor sent by a setup call), or config is cached (`php artisan optimize` after editing `.env`).
- Changes made straight in the database (or a whole organization deleted for good) send nothing; only changes through Clauth do.

- `/clbrain/setup` answers 404: `CLBRAIN_SETUP_KEY` missing or shorter than 32 characters, or the route cache was
  built before it was added. `php artisan optimize` alone was not enough on h1 (2026-12-29): run
  `php artisan route:clear && php artisan route:cache` as the site user, then reload PHP-FPM.
  401 is the right answer for an unsigned request.
- The Platform tab says the setup call is refused (401, bad signature): the key in `.env` and the one in the brain
  server differ; run `clbrain platform link clauth --url https://app.helloclauth.com` again and replace the line.
- Platform tab shows no version for Clauth: no heartbeat yet, because nothing sends while the connector is off.

**Related settings / data:** env `CLBRAIN_SETUP_KEY`, `CLBRAIN_HEARTBEAT`, table `clbrain_settings`; env `CLBRAIN_URL`, `CLBRAIN_ORGS`, `CLBRAIN_SECRET_<SLUG>`, `CLBRAIN_SOURCE` (default
`clauth`), `CLBRAIN_ENABLED`; table `clbrain_outbox` (`brain` column = which brain); hooks in `GrantObserver`,
`OrganizationMemberObserver` (the `organization_user` pivot), `OrganizationObserver`, `Installations`.

---

## Skip 2-step with Google or Facebook

**Status:** Live from v0.36.0. A switch, off on new installs.

**What it does:** Signing in with an already linked Google or Facebook account doesn't ask for the authenticator code.

**Where to find it:** Console › Settings › Sign-in & security › "Skip 2-step with Google or Facebook".

**Who it's for:** Clauth owners set it. It applies to everyone: admins, the console, and apps that require 2-step.

**Common questions:**
- *Is it safe?* Whoever controls the Google or Facebook account gets in, so turn on 2-step there. A password still needs the code.
- *Why was I asked once?* The first time a provider is linked to an account with 2-step, the code is asked. Linking from My
  account counts. After that it isn't.
- *Other providers?* Apple, Microsoft and an organization's own provider still ask for the code.

**Common failures + fixes:**
- *Still asked for a code:* check the switch, that the provider shows as linked in My account, and that they didn't use a password.
- *Signed out after being idle although "Keep me signed in" was ticked:* expected when the code was skipped; press the button again.

**Related settings / data:** setting `provider_skips_two_step`, `social_identities`, `connections` (type `meta`, platform only).

## Sign-in continues at the 2-step code

**Status:** Live since v0.34.4 (2026-12-29).

**What it does:** When someone's password was accepted but they haven't typed the 2-step code yet, pressing the app's
sign-in button again brings them to the code page. Before, it showed the password page again, which looked like a loop.

**Where to find it:** Automatic, on every app's sign-in. Lasts 10 minutes after the password, in the same browser.

**Who it's for:** Everyone with 2-step on.

**Common questions:**
- *Is it less safe?* No. The code is still always asked for, and five wrong codes start the sign-in over.
- *Wrong account on the code page?* Press **Not you?** at the bottom, then sign in with the other one.

**Common failures + fixes:**
- "The app sends me back to Clauth instead of signing me in": the sign-in is waiting for the 6-digit code. Type the code
  from the authenticator app, or use a recovery code. No phone and no codes: an admin resets their 2-step.
- Password page again: more than 10 minutes passed, the account is locked or turned off, or the app doesn't use passwords.

**Related settings / data:** session key `login.two_step`; `App\Services\PendingTwoStep`.

## Deleting an account tells the apps

**Status:** Live since v0.37.0 (2027-01-02).

**What it does:** when a Clauth owner deletes an account (Users › person › Security › Delete account, or
`DELETE /api/v1/users/{user}`), every app the person could use, or used before, gets the webhook `user.deleted` with
their old Clauth id (no name or email). Apps match people by that id, so they must let go of it; otherwise the same
person signing up again with the same email is refused ("connected to a different Clauth login").

**Where to find it:** App › Webhooks › *Account deleted*. An endpoint that lists chosen events only gets it once
*Account deleted* is ticked; an endpoint set to all events gets it without a change.

**Common failures + fixes:**
- Recreated account still refused in Xpenses: check App › Webhooks › deliveries for `user.deleted` and redeliver it.
  Accounts deleted before v0.37.0 sent nothing, so their old id has to be cleared in the app by hand.
- One person with two *active* Clauth accounts is a different case: nothing was deleted. They sign in with the one the
  app is connected to.

---

## Continue with Clauth on an app's own sign-in page

**Status:** Live from v0.38.0 (2027-01-02). Off everywhere except auth.getcommy.com.

**What it does:** Commy's sign-in page carries Commy's own brand and never says it is Clauth, so people with a Clauth
account couldn't tell it was the same one. This button, under Google, takes them to Clauth's own sign-in page and brings
them back to Commy signed in.

**Where to find it:** https://auth.getcommy.com/login (Commy › **Continue to Sign in**). Switched per address, on the server:
`php artisan clauth:domains clauth-button auth.getcommy.com` (add `--off` to hide it).

**Who it's for:** everyone signing in to Commy. Only a Clauth owner with server access can switch it.

**Common questions:**
- *Is it a different account from the email and password form?* No. Both use the same Clauth account.
- *I never see the sign-in page.* You're already signed in to Clauth, so Commy lets you straight in.
- *Why isn't it on other apps?* Their sign-in pages already say Clauth or "Secured by Clauth".

**Common failures + fixes:**
- *"doesn't carry its app's own brand" when switching it on:* run `clauth:domains brand <host>` first; the address must
  serve one app only.
- *The button is missing for one sign-in:* the app asked for a fresh sign-in (`prompt=login`); it's hidden on purpose, as an
  open Clauth session would skip that.

**Related settings / data:** `app_domains.app_brand.clauth_button`; `LoginController::viaClauth`; the SSO check
(`SsoController`); audit event `domain.app_brand`.

## Signing in from a phone app: stuck on the code page, or "419 Page Expired"

**Status:** Fixed in v0.38.1 (2027-01-02).

**What happened:** after Sign in or Verify, the browser must follow redirects into the app (`xpenses://…`). The page's
security policy (`form-action`) didn't list that kind of link, so the browser silently stayed on the same page although
the code was accepted. Pressing Verify again then gave "419 Page Expired". Signing in without typing anything worked.

**Common failures + fixes:**
- A new phone app gets stuck the same way: if its own server finishes the sign-in, add its link scheme to
  `CLAUTH_PHONE_APP_SCHEMES` (comma-separated, default `xpenses`; keep the ones already there) and run
  `php artisan config:cache`. An app that registered its link as a redirect address in Clauth needs nothing.
- "That page was already used or had expired": Verify or Sign in was pressed twice, or an old tab was used. Sign in again.

## Whose name the sign-in page shows

**Status:** From v0.38.1 (2027-01-02).

**What it does:** On Clauth's shared address (app.helloclauth.com) the sign-in, 2-step and sign-up pages, and the code
emails they send, name the app ("Continue to Xpenses") and no organization. One app serves many organizations and the
person hasn't picked one yet. Before this, they showed the brand of the organization that publishes the app ("with your
Alab", "code for Alab Apparel").

**Where an organization's brand still shows:** its own sign-in address, emails about it (such as invites), the app's
sign-in button and the Clauth bar. Set under Organizations › Settings › Branding.

**Common questions:**
- *My authenticator app still says an organization's name:* the name is saved when 2-step is set up. The code still works;
  rename the entry in the authenticator app, or set 2-step up again.
- *Apps by outside organizations still say "Made by …":* on purpose, so people know who runs the app.
