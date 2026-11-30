# Blank-page bug fix — WhatsApp and other list modules crashing the app

Reported by Atif 2026-11-30: "some modules are not working like whatsapp
page when i open it, then it is not showing anything there."
Not yet pushed — awaiting Atif's go-ahead.

## What was actually happening
The WhatsApp page opened, showed its content for a few seconds, then the
**entire app went blank** (sidebar included). Reproduced locally in a
real browser: `Cannot read properties of undefined (reading 'map')`,
after which React unmounted everything — there was no error boundary,
so one bad module took the whole CRM down with it.

## Root cause
The shared `api()` helper unwraps `body.data`. Some list endpoints
return a **raw Laravel paginator** (`{current_page, data: [...], ...}`),
so `api()` already returns the items array. Five screens were written as
if they still had the wrapper object and read `.data` off the array —
getting `undefined`, storing it as their list, and crashing on the next
render (`.map` / `.length`):

| Screen | Broken call | Effect |
|---|---|---|
| WhatsApp Inbox | `waConversations` → `setConversations(r.data)` | blank app ~5s after opening |
| Content & Publishing (media) | `mediaList` → `.then(r => r.data)` | media grids crash |
| Leads → Follow-ups tab | `followUpList` → `setItems(r.data)` | tab crashes |
| Leads → Tasks tab | `taskList` → `setTasks(r.data)` | tab crashes |
| Notifications panel | `notificationList` → `r.data` + `r.unread_count` (both lost by the unwrap) | panel crashes |

(Leads and Audit Logs survived because they already used the defensive
`(r as any).data ?? r` pattern from the November postList fix.)

## The fix (frontend only)
- `api.ts`: `waConversations`, `followUpList`, `taskList` and `mediaList`
  now normalise with `(r as any)?.data ?? r` and return plain arrays;
  `notificationList` now reads the raw body via `apiRaw` so `data` and
  `unread_count` both survive. The three App.tsx consumers updated to
  match.
- **Error boundary added** (`ViewBoundary` in App.tsx, wraps every view,
  resets per view): if any module ever crashes while rendering again,
  that module shows "This module hit an error and stopped" with a Back
  to Dashboard button — the rest of the CRM stays alive instead of the
  whole app going blank.

## Verification
- Frontend builds clean.
- Real-browser check as the Client A owner (the crashing case): WhatsApp
  page still fully rendered after 10 seconds (it died at ~5s before),
  and Content, Follow-ups, Tasks and Notifications all render with zero
  page errors.
- Backend untouched; WhatsApp/Content/Lead test suites: 31 passed.

## On Atif's PC after pulling
Restart `npm run dev` (or rebuild) so the new frontend loads — no
backend restart or migration needed for this fix.
