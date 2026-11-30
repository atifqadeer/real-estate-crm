# Full project audit — 2026-11-30

Ordered by Atif after the blank-page fix ("check overall the project
and fix errors... make its work smooth"). Pushed under his standing
approval. Nothing was posted to any social media account — this audit
is code-only.

## What was checked

1. **Frontend ↔ backend contract.** Every API call in
   `frontend/src/api.ts` (91 calls) was matched against the backend
   route list (146 routes under /api/v1). **All 91 have a matching
   route** — no module is calling an endpoint that doesn't exist.
2. **All-pages smoke test.** Every one of the 15 sidebar views opened
   in a real browser as both the agency admin and a client owner, with
   long waits: **zero page errors, no blank pages** (after the
   docs/21 fix).
3. **Backend code health.** PHP lint on every file under app/,
   routes/, config/, database/: **all clean**. No `dd()`/`dump()`,
   TODO or FIXME left anywhere in the backend.
4. **Tenant isolation.** Every controller that takes a model from the
   URL was re-checked for organization scoping. Controllers without a
   named `guard()` method use inline
   `abort_unless($model->organization_id === $organization->id, 404)`
   checks and org-scoped queries (LeadForm, ContentTemplate,
   LeadCampaign, Media verified line by line). TenantIsolationTest
   passes as part of the suite.
5. **Lead-grabbing chain.** Webhook → `ProcessMetaLeadEvent` (queued,
   database queue) → ingestion. The one trap found: **the queue worker
   must be running** or webhook leads sit in the jobs table forever,
   silently. docs/13 already had the worker step; its wording now says
   plainly that the worker is *required* for lead grabbing and what
   happens without it.
6. **Repository hygiene.** 13 stray verification screenshots sitting
   in the repo root locally were deleted. They were never pushed to
   GitHub (checked against the sync record).
7. **Test suite.** Full backend suite re-run for this audit's base:
   **97 passed (566 assertions)**. Frontend TypeScript: clean.

## Errors found and fixed in this audit
- docs/13: queue-worker step didn't say it is required for Facebook
  leads — a silent "leads never arrive" trap. Wording fixed.
- 13 junk screenshots in the working tree — removed.

No other errors were found. The five blank-page crashes were fixed
separately in docs/21 and are already on GitHub (commit f2aea933).

## Still true (not errors — Atif-side inputs)
Real lead grabbing still needs, in order: Meta App ID + Secret pasted
into Platform Settings, a Facebook Page connected (Lead Setup page),
and — for automatic delivery — the CRM on a public address with the
Meta app Live. On localhost, the Leads page backfill pulls leads
manually and works today.
