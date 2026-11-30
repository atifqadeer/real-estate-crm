# Phase 9 — Lead Setup Wizard (making lead grabbing easy)

Built 2026-11-30 after Atif said the lead setup was "very difficult to
understand". Not yet pushed — awaiting Atif's go-ahead.

## The problem
Turning on Facebook lead grabbing used to mean hunting through four
separate places with no guidance:
1. Platform Settings — paste App ID/Secret, invent a Webhook Verify Token,
   know the OAuth Redirect URI.
2. Connected Accounts — connect a Page.
3. A separate, easy-to-miss "Subscribe to leads" click per Page (connecting
   a Page did NOT subscribe it, so leads silently never arrived).
4. Nobody told you Meta cannot deliver webhooks to localhost.

## What changed

### One page: "Lead Setup" (sidebar → Leads & Sales)
A four-step wizard that checks itself against live state:
- **Status banner** — "Lead grabbing is ON" (with Meta lead count + most
  recent lead time) or "not fully on yet".
- **Step 1 — Meta app keys.** Ticked when saved. Otherwise plain-English
  steps plus one-click **Copy** boxes for the exact values Meta needs:
  OAuth Redirect URI, Webhook Callback URL, and the Webhook Verify Token.
- **Step 2 — Connect your Facebook Page.** One Connect button; every
  connected Page lists its own "Leads: ON ✓" state, with a "Turn on leads"
  repair button if a subscription is missing.
- **Step 3 — Can Meta reach this CRM?** Detects a localhost/non-HTTPS
  APP_URL and explains, in plain words, that Facebook cannot send leads
  there, and what to do (public server or tunnel). Ticked when public HTTPS.
- **Step 4 — Test it.** "Send a test lead" runs a clearly-labelled test
  lead through the real LeadIngestionService pipeline; plus guidance for
  Meta's Lead Ads Testing Tool and the Development-mode limit.

### Backend
- `GET /organizations/{org}/lead-setup` (LeadSetupController@status) —
  meta_configured, pages[] with leads_subscribed, app_url_public,
  meta_lead_count, last_lead_at. The verify token value is returned ONLY
  to agency staff.
- **Verify token auto-generation:** when an agency-staff user opens the
  status and no token exists, the CRM invents one (Str::random(48)),
  stores it encrypted in platform_settings, and shows it for copying into
  Meta. Nobody has to invent or hunt for it any more.
- `POST /organizations/{org}/lead-setup/test-lead` (needs leads.create).
- **Auto-subscribe on connect:** MetaConnectionService::syncAccounts now
  installs the app on each freshly connected Page for the leadgen field
  automatically (best-effort — a failure is logged as
  `leads_subscribe_failed` and recorded on the subscription row as
  `error`; it never fails the connection). The manual subscribe endpoint
  also writes the SocialWebhookSubscription row now, so the wizard's
  per-Page state is accurate (with a log-based fallback for Pages
  subscribed before this change).

### Tests
`tests/Feature/LeadSetupTest.php` — 6 tests: unconfigured status, token
generated once and only for agency staff, per-Page subscribed flags,
test-lead ingestion, auto-subscribe on connect, failed auto-subscribe
never breaks the connection. Full suite: **92 passed** (was 86).
Frontend builds clean; wizard verified end to end in a real browser
(login → Lead Setup → all four steps render → test lead arrives).

## On Atif's PC after pulling
No migration. Restart `php artisan serve` and `npm run dev`.
