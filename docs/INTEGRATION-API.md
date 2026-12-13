# Booking, calendar and integration API

The existing API is still available at `/api/`. The preferred public discovery URL is `https://tech.mrjohndowe.com/?api`; import the OpenAPI definition from `https://tech.mrjohndowe.com/?api=schema` (also available at `/api/schema.php`). The new endpoints use the same service-request and appointment records as the website. All examples assume the site root is `https://tech.mrjohndowe.com` (include `/dowetech2` if the installed site still uses that subdirectory).

## Create an API key

1. Sign in to the admin dashboard. Open **Integrations** (`admin/integrations.php`).
2. Under **API keys**, give the integration a name and select the permissions it needs.
3. Click **Generate API key** and copy the secret immediately. Only its SHA-256 hash is stored.
4. Send `X-API-Key: YOUR_KEY` (or `Authorization: Bearer YOUR_KEY`) over HTTPS. Revoke the key in Integrations if it is lost or compromised.

Scopes: `booking.write` creates appointment requests; `calendar.read` grants read access to all appointment titles (which may contain customer names), times, status and employee IDs. Grant the latter only to trusted server-side integrations. Keys cannot log in as users, access other APIs, or change existing appointments. Public GET endpoints need no API key. Do not attach a key to unrelated endpoints or expose keys in browser JavaScript, URLs, logs or shipped mobile apps.

## Public availability and booking

`GET /api/appointments.php?action=slots&date=YYYY-MM-DD` returns open 60-minute slots in the returned timezone. Optionally specify a public technician's user ID with `employee`.

`POST /api/booking.php` (alias: `/api/appointments.php?action=book`) with `booking.write` or a browser session + CSRF:

```json
{
  "start": "2026-12-15 10:00",
  "name": "Example Customer",
  "email": "customer@example.com",
  "phone": "7195550100",
  "service_id": 1,
  "notes": "Computer maintenance"
}
```

Use an actual available time and public service ID from `/api/services.php`. Instead of `service_id`, supply `category_id` and `service_label`. Optional `employee` is a public technician ID; website-creation requests also require `budget` and `purpose`. A successful response (HTTP 201) includes `appointment_id`, `tracking`, secret `token`, `start`, `timezone` and `status: requested`. It creates a service request and appointment together, and staff confirm it as usual. Availability or validation failures return HTTP 422. Keep tracking tokens private. `GET /api/requests.php?action=status&n=TRACKING&t=TOKEN` checks the linked service request, not the appointment status.

## Calendar

`GET /api/calendar.php?from=YYYY-MM-DD&to=YYYY-MM-DD` (alias `/api/appointments.php?action=list`) accepts a `calendar.read` key or a signed-in account. Accounts are limited by role to all appointments, their assigned appointments, or their own customer appointments. The date range is inclusive, defaults to the current month, and is limited to 367 days. Times in the records are UTC; `range_timezone` identifies the timezone used for date filtering. Results are limited to 1000 and include a `truncated` indicator. Staff still confirm, cancel and reschedule using the dashboard.

## Browser/session clients

`GET /api/auth.php?action=csrf` gives a CSRF token and session cookie. Keep the cookie and send `X-CSRF-Token` with POST requests. Login via `POST /api/auth.php?action=login` with `identifier`, `password`, and optional `code` (2FA); use the refreshed token returned after login. Session permissions are unchanged.

## Optional AI live chat

In Admin → Integrations, enable AI chat and set the local Ollama model (default `qwen3:8b`). Ollama must be reachable **from the PHP host** at `127.0.0.1:11434`; install the selected model first (`ollama pull qwen3:8b`). PHP cURL must be enabled. No paid API key is required for local Ollama.

Customers must opt in separately. When no human agent is available, the assistant replies in the existing conversation, clearly identified as AI. Staff may accept offline conversations; AI stops responding when a human takes over. Emergency conversations stay human-only. The model receives recent consenting chat messages and public service names/starting prices, not private customer records. It has no ability to alter bookings, access credentials, or perform actions; it directs users to the booking page. If Ollama fails, the conversation remains available to staff. AI responses may be inaccurate; verify details with staff.
