# Website form submission API

Packet sends text from your website to a Kanboard task. An instance administrator creates the intake, sets its allowed website origin, defines its fields, and selects a project, swimlane, and column. Copy the exact action URL from the intake settings and enable the intake when the form is ready.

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

## Request contract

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

## Deployment checklist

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

Install Packet 1.2 and McpServer 0.7.0 or newer on the same Kanboard instance.
Create a named read-write MCP token. Use a test project with public sharing
disabled. The calling account needs direct or group membership.

1. In a client connected to `/mcp/admin`, an app administrator can call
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

3. An administrator can read the settings with `packet_details` and
   `{"action":"inspect","project_id":12,"form_id":"<form_id>"}`. The result has
   the `action_url` and the `example_html` for the website. `destination_ok` is
   false when the project is closed or shared publicly, or the swimlane is
   inactive: submissions are then refused with status 503. The `list` action of
   the same tool finds forms that were made in the browser.

4. A person opens `settings_url`, checks the destination and origin, then
   enables submissions. To test the website, submit from the configured origin
   with synthetic data and confirm one task appears in the chosen column. This
   step exercises the origin policy, quota and task creation. Keep MCP
   credentials out of website code.

5. To stop a form, for example during a spam attack, an administrator calls
   `packet_disable` and repeats the form id as `confirm`. Visitors get status
   404 from then on. Only a person can turn the form on again.

   ```json
   {"action":"disable","project_id":12,"form_id":"<form_id>","confirm":"<form_id>"}
   ```
