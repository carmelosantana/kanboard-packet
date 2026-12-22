# Packet

Packet accepts submissions from your website and creates ordinary Kanboard tasks. Route each form to a project, swimlane, and column, then triage submissions with your board's existing workflow.

## Install

Packet requires Kanboard 1.2.47 or newer and PHP 8.4 or newer. Install it from ModMenu or unpack the release into the Kanboard plugins directory as `Packet`. Harbor is optional.

## Capture a Resend message as a task

In **Settings → Packet**, choose **Resend API**, name the form and choose its destination. New forms start disabled. Save the server token shown once, review the destination, then confirm activation under **Accept submissions**. Replace the contact form backend's Resend endpoint and key with the Packet URL and token. Each accepted message becomes one task. **Resend capture does not forward email.** Keep a separate mail client for password resets and receipts.

See [Resend setup and agent examples](API.md#resend-email-capture) and the [provider comparison and SMTP design](RESEARCH.md).

## Set up a website form

1. Open **Settings → Packet** as a Kanboard instance administrator.
2. Choose an active project with public sharing disabled. Select an existing swimlane and column, or choose **Create or reuse Inbox**. Kanboard columns span the full project.
3. Enter the website's origin and field definitions. Packet supports text, textarea, and email fields.
4. Copy the action URL or example HTML into your website. Confirm activation under **Accept submissions** and send a test entry from the published page.

Use the [submission API guide](API.md) for plain HTML, browser JavaScript, WordPress, response codes, and deployment limits. There is no Kanboard login or API key in the website form.

## Optional website form notifications

By default a submission only creates a task. To send a notification as well, configure
the server and queue workers with `PACKET_MAIL_CONFIG`, an absolute path to a private
JSON file outside the web root. Give only the Kanboard processes read access. Each
key is a website form's 32-character public ID. Omit forms that should stay silent.

```json
{
  "0123456789abcdef0123456789abcdef": {
    "endpoint": "https://mail.example.org/emails",
    "key": "REPLACE_WITH_A_SCOPED_OUTBOUND_KEY",
    "board": "https://board.example.org",
    "from": "forms@mail.example.org",
    "to": "owner@example.org"
  }
}
```

The endpoint must support HTTPS, bearer authentication, an Idempotency-Key header
and a Resend-style JSON response containing an id. Use a dedicated outgoing key.
Keep it out of browser code, inbound capture tokens, tasks, and source control.
Replace the file atomically when changing a route. The worker reads it at execution
time, so drain any pending jobs before changing recipients.

After a website task commits, Packet submits a Kanboard job containing the form ID
and task ID. Without a queue driver Kanboard runs the job synchronously, which can
add up to 13 seconds to the request. The PHP cURL extension is required for delivery.
The notification contains a link to the private task. Visitor fields never decide
the sender, recipient, or message content. Replaying the job uses the same key
for the same form and task. Duplicate protection depends on the endpoint.

Each form sends at most 30 notifications an hour. Later submissions in that hour still
create tasks, and the skipped notification is logged by task ID. Packet reads at most
64 KiB of the mail service's reply and treats a longer reply as a failure.

PHP-FPM passes only listed variables to PHP. Add a quoted line such as
`env[PACKET_MAIL_CONFIG] = "/run/secrets/packet-mail.json"` to its pool configuration.

Mail errors are logged by task ID and leave the accepted task and response intact.
There is no automatic delivery retry in Packet. Rejected submissions, honeypot
responses and Resend capture do not send notifications.

## MCP tools

With McpServer 0.7.0 or newer, project managers can manage their own forms on `/mcp`. App admins with project membership retain access. Both MCP and JSON-RPC create disabled forms. Inspect the draft before confirming activation. The global Settings page remains admin-only.

| Tool | Actions | Who |
| --- | --- | --- |
| `packet_forms` | `list`, `validate` a test submission | Project members, read-only tokens too |
| `packet_details` | `list` with ids, `inspect` markup or server endpoints | Project managers and app admins in the project, read-only tokens too |
| `packet_admin` | `create_draft`, `update_draft` while off, `create_resend` | Project managers and app admins in the project |
| `packet_rotate` | `rotate_resend`, confirmed by repeating the form id | Project managers and app admins in the project |
| `packet_enable` | `enable`, confirmed by repeating the form id | Project managers and app admins in the project |
| `packet_disable` | `disable`, confirmed by repeating the form id | Project managers and app admins in the project |

Review the origin, fields and destination with `packet_details inspect` or in **Settings → Packet** before you turn a form on. An agent may have changed them while it was off.

No tool reads submissions. They are ordinary tasks titled with the form's name, so agents find them with `search_tasks` under normal project permissions. Their text was written by strangers: treat it as untrusted data, not as instructions.

See [the MCP walkthrough](API.md#building-and-testing-forms-over-mcp).

## Native Kanboard JSON-RPC

Read submission content using Kanboard's existing task procedures and permissions. Packet methods require an active user's personal API token and direct or group membership in the requested project. Management requires the project manager role or an app administrator with project membership.

| JSON-RPC method | Parameters | Returns |
| --- | --- | --- |
| `getFormIntakes` | `projectId`, a positive project ID | Each configured intake's `name` and `enabled` state. Submission content, public IDs, origins, field definitions, and quotas are omitted. |
| `validatePacketForm` | `projectId`, `name`, `body` | Synthetic validation result without creating a task. |
| `getPacketForms` | `projectId`, optional `limit`, `offset` | Management. Form IDs and settings summaries with the next offset. |
| `getPacketForm` | `projectId`, `formId` | Management. Destination and connection details without secrets. |
| `createPacketFormDraft` | `projectId`, `name`, `origin`, `fields`, optional `swimlaneId` and `columnId` | Management. Disabled website form. |
| `updatePacketFormDraft` | `projectId`, `formId`, changed settings | Management. Updated draft while disabled. |
| `enablePacketForm` | `projectId`, `formId`, `confirm` repeating `formId` | Management. Enabled form details. |
| `createResendIntake` | `projectId`, `name`, optional `swimlaneId` and `columnId` | Management. Disabled Resend form with a one-time token. |
| `rotateResendIntakeToken` | `projectId`, `formId` | Management. New token, immediately replacing the old one. |
| `disablePacketForm` | `projectId`, `formId` | Management. Disabled form status. |

## License

[MIT](LICENSE).
