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
