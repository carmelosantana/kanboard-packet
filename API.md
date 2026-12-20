# Packet submission API

For server-side email forms, see [Resend email capture](#resend-email-capture). The following website examples use the public, origin-checked endpoint.

Packet sends text from your website to a Kanboard task. A project manager or instance administrator creates the intake, sets its allowed website origin, defines its fields, and selects a project, swimlane, and column. Copy the exact action URL from the intake settings and enable the intake when the form is ready.

## HTML form

This example assumes an intake with two fields, a required `email` and a required `message`. Use field identifiers and required attributes that match your intake. If Kanboard uses query-string routing, copy the generated URL and escape each ampersand as `&amp;` in the HTML attribute.

```html
<form action="https://board.example.org/form-intake/v1/0123456789abcdef0123456789abcdef"
      method="post" accept-charset="UTF-8">
  <p>
    <label for="contact-email">Your email</label>
    <input id="contact-email" name="email" type="email" maxlength="255"
           autocomplete="email" required>
  </p>
  <p>
    <label for="contact-message">Message</label>
    <textarea id="contact-message" name="message" required></textarea>
  </p>
  <div hidden>
    <input name="_intake_trap" autocomplete="off" tabindex="-1">
  </div>
  <button type="submit">Send message</button>
</form>
```

Use the form on a page at the exact allowed origin, such as `https://www.example.org`. A native submission navigates to Kanboard's confirmation or error page. In WordPress, place the markup in a Custom HTML block where your account and site allow form markup, then check the published page. A managed install or security plugin may filter the markup. If your website sets a Content Security Policy, allow the Kanboard origin in its `form-action` directive.

The honeypot field is optional. If you include it, leave it blank, keep it out of keyboard and assistive navigation, and check that browser autofill leaves it blank. A populated trap gets the regular confirmation and creates no task.

## Inline feedback with fetch

Use the same form and add a status element such as `<p id="contact-status" role="status"></p>`. Put the listener in your site's JavaScript. If your website sets a Content Security Policy, allow the Kanboard origin in its `connect-src` directive.

```js
const form = document.querySelector("form");
const status = document.querySelector("#contact-status");
const button = form.querySelector('button[type="submit"]');

form.addEventListener("submit", async (event) => {
    event.preventDefault();
    button.disabled = true;
    status.textContent = "Sending…";

    try {
        const response = await fetch(form.action, {
            method: "POST",
            credentials: "omit",
            headers: { Accept: "application/json" },
            body: new URLSearchParams(new FormData(form)),
        });
        const receipt = await response.json().catch(() => null);

        if (response.status === 202) {
            status.textContent = "Your message was received.";
            form.reset();
        } else if (response.status === 422) {
            status.textContent = "Check the form fields and submit again.";
        } else if (response.status === 429) {
            status.textContent = "Too many requests. Wait a minute and try again.";
        } else {
            status.textContent = receipt?.message || "We couldn’t confirm your submission.";
        }
    } catch {
        status.textContent = "We couldn’t confirm your submission.";
    } finally {
        button.disabled = false;
    }
});
```

The form uses URL encoding and a CORS-safelisted `Accept` header. Keep credentials omitted. Packet shares POST responses with the configured origin. Some proxy-level failures can appear to browser JavaScript as network errors. Treat an uncertain response as uncertain because submissions do not have automatic retry deduplication.

## Website request contract

- Use the versioned `POST` URL from the intake settings. The form ID is a routing identifier intended for the site's HTML. It provides no caller authentication.
- Send `application/x-www-form-urlencoded` encoded as UTF-8. Send each field at most once. Supported types are text, textarea and email. Textarea values can contain line breaks.
- The encoded body may be up to 16 KiB. Each textarea may contain up to 8 KiB and other field values up to 255 bytes. URL encoding can make the request larger than its decoded values. At least one configured field must have a value.
- Match the allowed website origin, including scheme, host and port. An origin includes no path. Missing and opaque origins are refused. A standalone HTTP client can supply its own Origin value.
- Request JSON with `Accept: application/json`. The endpoint returns no task ID or submitted values. Validation errors may identify fields by their configured keys.

| Status | Meaning |
| --- | --- |
| `202 Accepted` | The submission was received. This is also the response for a populated honeypot. |
| `400 Bad Request` | The request body could not be decoded. |
| `403 Forbidden` | The browser origin is missing or does not match. |
| `404 Not Found` | The intake is unknown or disabled. |
| `405 Method Not Allowed` | Use `POST`. |
| `413 Content Too Large` | The encoded body is too large. |
| `415 Unsupported Media Type` | Use UTF-8 URL-encoded form data. |
| `422 Unprocessable Content` | Check the fields against the intake definition. |
| `429 Too Many Requests` | The intake or source exceeded its quota. Follow `Retry-After` when available. |
| `503 Service Unavailable` | The configured destination or service is unavailable. |

## Website deployment checklist

- Use HTTPS and enforce a 16 KiB request body limit at your reverse proxy for the intake route. Enforce request rate and timeout limits there as well. Keep PHP-FPM private and align its request parsing limits with the proxy. The built-in per-minute limits add a separate per-form and per-source quota.
- When a trusted reverse proxy translates the client address, configure your web server to supply the normalized peer address to PHP. Otherwise visitors behind the same proxy can share one source quota. The plugin uses the server-provided peer address.
- Choose a project with public sharing disabled. Submissions are ordinary Kanboard tasks. People and integrations that can read or export project tasks can access the submitted values. Review that access before moving submissions or enabling public sharing.

For a dedicated public intake host, an Nginx location can expose just the versioned path. Enable URL rewriting in Kanboard. Use the generated path with the public host in the external website form, while retaining Kanboard's normal application URL for its other links. Replace the upstream name and tune the transport quota for your expected visitors.

```nginx
# In the http block
limit_req_zone $binary_remote_addr zone=packet_intake:10m rate=10r/s;

# In the HTTPS public server block
location ~ ^/form-intake/v1/[a-f0-9]{32}$ {
    if ($is_args = '?') { return 404; }
    client_max_body_size 16k;
    client_body_timeout 10s;
    limit_req zone=packet_intake burst=20 nodelay;
    limit_req_status 429;
    proxy_pass http://kanboard;
}
location / {
    return 404;
}
```

Keep PHP error display and SQL/debug logging disabled for public production traffic. Set `session.auto_start=0` so PHP does not open browser sessions before Kanboard can distinguish public intake from authenticated settings. Packet rejects submissions if a session has already opened. Configure PHP's `post_max_size` to permit a 16 KiB body. The proxy limit applies before PHP; Packet also reads at most 16 KiB plus one byte.

The shared application quotas are 10 attempts per source and 60 per form in each fixed minute. IPv4 addresses are grouped by address and IPv6 by /64. Unknown source addresses share a bucket. Buckets have bounded storage, so distinct sources can occasionally share their quota. The plugin stores bucket numbers and counters instead of IP addresses.

## Building and testing forms over MCP

Install Packet 1.3 and McpServer 0.7.0 or newer on the same Kanboard instance.
Create a named read-write MCP token. Use a test project with public sharing
disabled. The calling account needs direct or group membership.

1. On `/mcp`, a project manager or app administrator in the project can call
   `packet_admin` with the following arguments. Keep the returned `form_id`.
   Omitting both destination IDs creates or reuses Inbox.
   To route to existing columns, specify both `swimlane_id` and `column_id`.

   ```json
   {"action":"create_draft","project_id":12,"name":"Contact","origin":"https://site.example","fields":"email|Email|email|required\nmessage|Message|textarea|required"}
   ```

   Correct the draft with `update_draft`. Send only what changes. A form that is
   on refuses the call.

   ```json
   {"action":"update_draft","project_id":12,"form_id":"<form_id>","origin":"https://www.site.example"}
   ```

2. On `/mcp` or `/mcp/admin`, a project member can call `packet_forms` with
   `{"action":"list","project_id":12}`. The response includes names and enabled
   states, 50 at a time unless you send `limit` and `offset`. Test a synthetic
   URL-encoded request with the same tool.

   ```json
   {"action":"validate","project_id":12,"name":"Contact","body":"email=test%40example.org&message=Hello"}
   ```

   The result includes `valid` and `errors`. Validation uses the saved field
   definitions even on disabled drafts. It creates no task and consumes no
   public submission quota. Use a unique name per project. A repeated name
   returns `ambiguous_name`. A populated honeypot returns `honeypot`.

3. A project manager or administrator in the project can read the settings with `packet_details` and
   `{"action":"inspect","project_id":12,"form_id":"<form_id>"}`. The result has
   the `action_url` and the `example_html` for the website. `destination_ok` is
   false when the project is closed or shared publicly, or the swimlane is
   inactive: submissions are then refused with status 503. The `list` action of
   the same tool finds forms that were made in the browser.

4. Check the origin, fields and destination. Call `packet_enable` with
   `{"action":"enable","project_id":12,"form_id":"<form_id>","confirm":"<form_id>"}`.
   The global `settings_url` is an alternative for instance admins. To test the website, submit from the configured origin
   with synthetic data and confirm one task appears in the chosen column. This
   step exercises the origin policy, quota and task creation. Keep MCP
   credentials out of website code.

5. To stop a form, for example during a spam attack, a project manager or administrator calls
   `packet_disable` and repeats the form id as `confirm`. Visitors get status
   404 from then on. Repeat step 4 to resume.

   ```json
   {"action":"disable","project_id":12,"form_id":"<form_id>","confirm":"<form_id>"}
   ```

## Resend email capture

Use this endpoint for a server-side contact form that currently calls [Resend Send Email](https://resend.com/docs/api-reference/emails/send-email). **Packet creates a Kanboard task and sends no email to the recipients.** Keep delivery of password resets, receipts and other transactional mail on a separate client.

### Provision a form

Choose one setup path. Set Kanboard's application URL to the externally reachable HTTPS address first. Use an active project with public sharing disabled.

- **Settings → Packet**. Select a project and **Resend API**, then **Configure form**. Choose the task title and destination, then select **Create form**.
- **MCP**. A project manager or app admin in the project uses a named write token to call `packet_admin` on `/mcp` with `{"action":"create_resend","project_id":12,"name":"Website leads"}`. Use both `swimlane_id` and `column_id` for an existing destination. Omit both to create or reuse Inbox.
- **JSON-RPC**. A project manager or app admin in the project calls `jsonrpc.php` with their username and personal API token over HTTP Basic. Omit both destination IDs for Inbox, or pass `swimlaneId` and `columnId` together.

```json
{"jsonrpc":"2.0","id":1,"method":"createResendIntake","params":{"projectId":12,"name":"Website leads"}}
```

All three flows create a **disabled** intake. Settings shows the task destination and one-time token on creation, then requires explicit confirmation under **Accept submissions** to enable the form. MCP and JSON-RPC return `form_id`, `settings_url`, `action_url`, `base_url` and a one-time `token`. Invalid settings return `created: false` with an error. Save the Packet token directly in server-side secret storage. Creation and rotation responses contain the secret, so use a trusted client and exclude those results from transcripts and logs. Never put a real Resend key, personal API token or MCP token in a submission.

After saving the token and inspecting the destination, use `packet_enable` as in step 4 above or send this JSON-RPC request. The same confirmation applies to website forms. The [procedure list](README.md#native-kanboard-json-rpc) covers creating and updating website drafts.

```json
{"jsonrpc":"2.0","id":2,"method":"enablePacketForm","params":{"projectId":12,"formId":"<form_id>","confirm":"<form_id>"}}
```

### Switch the endpoint and key

For HTTP, replace the entire Send Email URL with `action_url` and use the Packet token as the bearer key. With URL rewriting enabled, the path is `/form-intake/resend/emails`. Otherwise use the exact query-string URL returned by Packet. Forward `Authorization` and `Idempotency-Key` to PHP. If you use the dedicated website proxy above, add a separate exact location for this path with the same body and rate limits.

```sh
curl -i "$PACKET_ACTION_URL" \
  -H "Authorization: Bearer $PACKET_TOKEN" \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: lead/123' \
  --data '{"from":"Website <forms@example.org>","to":["sales@example.org"],"reply_to":"visitor@example.org","subject":"Request a quote","text":"Please call tomorrow."}'
```

For [Node SDK versions with a baseUrl option](https://github.com/resend/resend-node/blob/main/src/resend.ts), use the returned `base_url`, which ends in `/form-intake/resend`. The SDK appends `/emails`. If `base_url` is null, use raw HTTP or enable URL rewriting. Check your installed SDK supports overriding the base URL before sending a Packet token.

```js
import { Resend } from 'resend';

const leads = new Resend(process.env.PACKET_TOKEN, { baseUrl: process.env.PACKET_BASE_URL });
const { data, error } = await leads.emails.send({
  from: 'Website <forms@example.org>',
  to: 'sales@example.org',
  replyTo: 'visitor@example.org',
  subject: 'Request a quote',
  html: '<p>Please call tomorrow.</p>',
}, { idempotencyKey: 'lead/123' });
```

### Supported requests

- POST one UTF-8 JSON object, at most 16 KiB, with `from`, `to`, a nonempty single-line `subject` and `text` or `html`. Use one address or `Name <address>` for `from`. Each of `to`, `cc`, `bcc` and `reply_to` accepts a string or up to 50 addresses. At least one To recipient is required.
- The token selects the destination. Multiple recipients create one task. The form name becomes its title. The description includes From, To, Cc, Reply to, subject, optional `tags` (name/value pairs) and the message. Packet prefers plain text and extracts text from HTML as a fallback. It omits blind recipients and custom `headers` from the task. Treat all message content as untrusted.
- A successful commit returns HTTP 200 and `{"id":"<uuid>"}`. The opaque receipt does not support delivery tracking. Batch sends, attachments, hosted templates, scheduling, other unknown fields and other Resend endpoints are outside this adapter.
- Use a unique [Idempotency-Key](https://resend.com/docs/dashboard/emails/idempotency-keys) per submission, up to 256 printable ASCII characters. Within 24 hours, the same form, key and identical JSON bytes return the original receipt. Changing the body returns 409. Concurrent retries wait for the first transaction. Without a key, each successful POST creates a task. Expired receipts are pruned on the next keyed send to the form.
- JSON errors include `statusCode`, `name` and `message`. Expect 400 for malformed JSON or an invalid retry key, 401 for missing, invalid or disabled credentials, 405 for a wrong method, 413 for size, 415 for content type, 422 for invalid or unsupported messages, 429 with `Retry-After` for quota, and 503 for unavailable routing or storage. The website limits of 10 attempts per source and 60 per form per minute apply after authentication, including retries.

### Manage and test externally

| Operation | MCP tool and action | JSON-RPC method |
| --- | --- | --- |
| Find form IDs | `packet_details list` | `getPacketForms` |
| Read endpoints and routing without credentials | `packet_details inspect` | `getPacketForm` |
| Check a synthetic JSON string without creating a task or consuming quota | `packet_forms validate` | `validatePacketForm` |
| Replace a lost or compromised token immediately | `packet_rotate rotate_resend` | `rotateResendIntakeToken` |
| Start or resume submissions | `packet_enable enable` | `enablePacketForm` |
| Stop submissions | `packet_disable disable` | `disablePacketForm` |

Use `project_id` and `form_id` on MCP, or `projectId` and `formId` on JSON-RPC. Listing takes the project and optional pagination. Validation takes the project, unique form `name` and `body` string. Members can validate. Other operations in the table require a project manager or app admin in the project. MCP reads accept read-only tokens. For each MCP write in the table, repeat `form_id` as `confirm`. Rotation preserves the enabled state.

```json
{"action":"validate","project_id":12,"name":"Website leads","body":"{\"from\":\"a@example.org\",\"to\":\"b@example.org\",\"subject\":\"Test\",\"text\":\"Hello\"}"}
```
