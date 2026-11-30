# Delete option for added clients

Built 2026-11-30 at Atif's request ("make delete option to added
clients"). Not yet pushed — awaiting Atif's go-ahead.

## What the user sees
On **Clients / Organizations**, every client workspace now has a red
**Delete** button (the agency workspace itself never shows one). Clicking
it asks for confirmation — "Everyone in it will lose access right away.
The data is kept in the database (soft delete), so an administrator can
restore it if this was a mistake." — then the workspace disappears from
the list with a "… deleted." notice.

The button only appears for users whose current workspace permissions
include `organizations.delete` (in practice the agency super admin).

## Why the backend had to change
A `DELETE /organizations/{id}` endpoint already existed, but it sat
inside the tenant route group, so the permission was checked **inside
the client workspace being deleted**. Agency staff are only
`agency_account_manager` inside a client workspace, and that role does
not include `organizations.delete` — so the one person who manages
clients could never actually delete one (only a `client_owner` could).

Fix, mirroring how client creation already works:
- The DELETE route moved out of the tenant group, next to
  `POST /organizations`.
- `OrganizationController@destroy` now authorizes explicitly:
  1. the user holds `organizations.delete` in an **agency** workspace
     they belong to, **or**
  2. the user holds `organizations.delete` inside the workspace itself
     (a `client_owner` deleting their own workspace still works).
- Only `real_estate_client` workspaces can be deleted this way — an
  agency workspace is refused (403) even for the super admin.
- The delete is a **soft delete** (Organization already used
  SoftDeletes): the row and all its data stay in the database, the
  workspace vanishes from everyone's membership lists, and the deletion
  is written to the audit log (`organization.deleted`).

## Tests
`tests/Feature/OrganizationDeleteTest.php` — 5 tests: agency admin can
delete a client (and the audit row is written), agency staff without
the permission get 403, client_owner can delete their own workspace,
an agency workspace cannot be deleted, an unrelated user gets 403.
Full suite: **97 passed** (was 92). Frontend builds clean.
Verified end to end in a real browser: created "Delete Test Estates"
through the UI, deleted it with the new button, confirmed the row is
soft-deleted in the database and the demo workspaces are untouched.

## On Atif's PC after pulling
No migration. Restart `php artisan serve` and `npm run dev`.
