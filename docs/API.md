# JSON API (`/api/`)
Same-origin session auth; POST requests need `X-CSRF-Token` (value of `<meta name="csrf-token">`). All responses are `{ok: bool, ...}`.
| Endpoint | Access | Description |
|---|---|---|
| `GET api/` | public | endpoint index |
| `GET api/services.php?category=` | public | active public services |
| `GET api/employees.php` | public | only fields the admin made public |
| `GET api/appointments.php?action=slots&date=&employee=` | public | real availability |
| `GET api/requests.php?action=status&n=&t=` / `&email=` | tracking secret | status only |
| `POST api/requests.php?action=create` | public, rate limited | create request (JSON) |
| `GET api/reviews.php` / `POST ?action=report` | public | approved native reviews; report a review |
| `GET api/webmaster.php?action=status&n=&t=` | ticket secret | ticket status; staff: `list`, `update` |
| `POST api/auth.php?action=login|logout`, `GET ?action=me` | public | session auth |
| `GET/POST api/notifications.php?action=list|count|read|read_all` | signed in | notifications |
| `GET/POST api/preferences.php`, `api/theme.php` | signed in / public | preferences, theme |
| `api/messages.php?scope=chat&action=status|start|poll|send|typing|close` | guest token | live chat (customer side) |
| `api/messages.php?scope=chat&action=agent_*` | `chat.agent` | agent console (list, poll, accept, send, transfer, note, close, block, status) |

## Booking, calendar, scoped API keys and AI chat
See [Integration API](INTEGRATION-API.md) for key generation, request examples, scopes, role-limited calendar access and optional local AI chat.

