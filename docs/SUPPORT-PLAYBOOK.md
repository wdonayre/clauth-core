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

## CLBrain connector

**Status:** Built 2026-12-27, **not switched on** (no `CLBRAIN_URL` in production; no organization mapped).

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
   CLBRAIN_ORGS=<CakesbyGrace organization id>=cakes-by-grace
   CLBRAIN_SECRET_CAKES_BY_GRACE=<secret from step 1>
   ```
   The organization id is the ULID on the organization's console address (`/admin/orgs/<id>`).
3. `php artisan migrate --force` (creates `clbrain_outbox`; the release does this already), then `php artisan optimize`.
4. Make a small change (e.g. a role) and run `php artisan clbrain:orgs send`, then `clbrain:orgs status`: one row sent.
   The scheduler then sends every minute.
More organizations: add `id=slug` pairs to `CLBRAIN_ORGS` (comma-separated) and one `CLBRAIN_SECRET_<SLUG>` each.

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
- Nothing is written for an organization: its id isn't in `CLBRAIN_ORGS`, or config is cached (`php artisan optimize` after editing `.env`).
- Changes made straight in the database (or a whole organization deleted for good) send nothing; only changes through Clauth do.

**Related settings / data:** env `CLBRAIN_URL`, `CLBRAIN_ORGS`, `CLBRAIN_SECRET_<SLUG>`, `CLBRAIN_SOURCE` (default
`clauth`), `CLBRAIN_ENABLED`; table `clbrain_outbox` (`brain` column = which brain); hooks in `GrantObserver`,
`OrganizationMemberObserver` (the `organization_user` pivot), `OrganizationObserver`, `Installations`.
