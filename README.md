# Packet

Packet accepts submissions from your website and creates ordinary Kanboard tasks. Route each form to a project, swimlane, and column, then triage submissions with your board's existing workflow.

## Install

Packet requires Kanboard 1.2.47 or newer and PHP 8.4 or newer. Install it from ModMenu or unpack the release into the Kanboard plugins directory as `Packet`. Harbor is optional.

## Set up a form

1. Open **Settings → Packet** as a Kanboard instance administrator.
2. Choose an active project with public sharing disabled. Select an existing swimlane and column, or choose **Create or reuse Inbox**. Kanboard columns span the full project.
3. Enter the website's origin and field definitions. Packet supports text, textarea, and email fields.
4. Copy the action URL or example HTML into your website. Enable **Accept submissions** and send a test entry from the published page.

Use the [submission API guide](API.md) for plain HTML, browser JavaScript, WordPress, response codes, and deployment limits. There is no Kanboard login or API key in the website form.

## Data for agents

Read submission content using Kanboard's existing task procedures and permissions. The Packet method below requires an active user's personal API token and direct or group membership in the requested project.

| JSON-RPC method | Parameters | Returns |
| --- | --- | --- |
| `getFormIntakes` | `projectId`, a positive project ID | Each configured intake's `name` and `enabled` state. Submission content, public IDs, origins, field definitions, and quotas are omitted. |

## License

[MIT](LICENSE).
