# Changelog

## 1.5.0 — 2026-12-30

- A plugin that hands in a form itself can ask `SubmissionService::taskId()` which task it became. Lookout uses it to follow a problem somebody reported on a public page. No answer to a website holds the number.

## 1.4.0 — 2026-12-21

- Website forms can send a task link to a configured recipient after a submission commits. Notifications are off by default. A mail failure leaves the accepted task intact.
- Only forms listed in `PACKET_MAIL_CONFIG` use notification quota or queue a job. Each form sends at most 30 notifications an hour and all forms together at most 60. The first refusal in an hour sends the form's recipient one notice that the limit was reached. All forms together send at most 5 such notices an hour; past that Packet logs the form ID and sends nothing. Schema 3 adds the `packet_notify_limits` table for the total.
- Packet reads at most 64 KiB of the mail service's reply and gives up after 5 seconds. Oversized replies, timeouts, TLS and connection failures, HTTP errors and replies without an id are logged as separate reasons, never with the body or key.
- The Idempotency-Key includes a random event ID chosen when the job is queued, so a reused task id gets a new key and a replayed job keeps its key. `from` must be an address or a named address.
- A missing, unreadable or malformed mail config turns notifications off with one log line.

## 1.3.0 — 2026-12-20

- Capture one Resend-compatible email as one Kanboard task. Schema 2 adds form token hashes and 24-hour retry receipts.
- Create and manage Resend forms from Settings, the personal-token JSON-RPC API or MCP. Project managers can manage forms in their projects through the standard MCP route and JSON-RPC. All setup flows create disabled drafts and require explicit activation confirmation separate from settings edits.

## 1.2.0 — 2026-12-19

- `packet_details` lists a project's forms with their ids and inspects one. It shows where submissions go, whether that destination accepts them, the action URL and the example HTML. `inspect` moved here from `packet_admin` without an alias.
- `packet_admin` can update a draft with `update_draft`. A form that is on cannot be edited over MCP. Turning a form on stays with a person.
- `packet_disable` turns a form off, for example during a spam attack. The caller repeats the form id to confirm.
- `create_draft` and `inspect` also return `form_id`, the destination names, `destination_ok`, `action_url`, `example_html` and `settings_url`. The earlier keys are unchanged.
- `packet_forms` returns at most 50 forms unless you ask for up to 100 with `limit`. Use `offset` for the next page.
- Read-only tokens can use `packet_forms` and `packet_details`.
- The MCP tools need McpServer 0.7.0. Packet works the same without McpServer.

## 1.1.0 — 2026-12-17

- Register Packet tools with McpServer 0.5. Members can validate forms in real time. Administrators can create and inspect drafts.
- Keep activation in the settings UI and the existing JSON-RPC interface unchanged.

## 1.0.1 — 2026-12-11

- The settings page uses Harbor's settings kit.

## 1.0.0 — 2026-12-07

- Accept external website forms and route accepted submissions into a Kanboard inbox.
