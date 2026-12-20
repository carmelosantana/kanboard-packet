// Launched by mcp.sh against a new loopback fixture. Never print a token.
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT ?? 'playwright');
const board = process.env.BOARD;
const { project, other, tokens } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
let id = 0;

async function rpc(who, path, method, params = {}) {
    const response = await fetch(new URL(path, board), {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokens[who]}`, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
        body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }),
    });
    return { status: response.status, ...(await response.json().catch(() => ({}))) };
}

async function call(who, name, args, path = 'mcp/admin') {
    const reply = await rpc(who, path, 'tools/call', { name, arguments: { project_id: project, ...args } });
    if (reply.error || !reply.result || reply.result.isError) {
        return { refused: reply.error?.message ?? reply.result?.content[0].text ?? `HTTP ${reply.status}` };
    }
    return JSON.parse(reply.result.content[0].text);
}

async function ok(...args) {
    const result = await call(...args);
    assert.ok(!('refused' in result), `${args[0]} ${args[1]} ${args[2].action}: ${result.refused}`);
    return result;
}

async function refused(pattern, ...args) {
    const result = await call(...args);
    assert.match(result.refused ?? 'not refused', pattern, `${args[0]} ${args[1]} ${args[2].action}`);
}

// What each credential sees.
const ALL = ['packet_admin', 'packet_details', 'packet_disable', 'packet_enable', 'packet_forms', 'packet_rotate'];
for (const [who, path, names] of [['operator', 'mcp/admin', ALL], ['operatorRead', 'mcp/admin', ['packet_details', 'packet_forms']],
    ['manager', 'mcp', ALL], ['member', 'mcp', ALL], ['memberRead', 'mcp', ['packet_details', 'packet_forms']]]) {
    const tools = (await rpc(who, path, 'tools/list')).result.tools.filter(tool => tool.name.startsWith('packet_'));
    assert.deepEqual(tools.map(tool => tool.name).sort(), names, who);
    for (const tool of tools) {
        assert.equal(tool.annotations.readOnlyHint, ['packet_details', 'packet_forms'].includes(tool.name));
        assert.equal(tool.annotations.destructiveHint, ['packet_disable', 'packet_enable', 'packet_rotate'].includes(tool.name));
        const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
        assert.ok(bytes < 5000, tool.name);
        if (who === 'operator') {
            console.log(`  ${tool.name}: "${tool.title ?? tool.annotations.title}", schema ${bytes} bytes, description ${Buffer.byteLength(tool.description)} bytes`);
        }
    }
}
console.log('PASS tools/list: 6 tools for write tokens, 2 for read-only tokens');

const website = createServer((_request, response) => {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    response.end(`<!doctype html><html lang="en"><title>Website</title><main>${html}</main></html>`);
});
let html = '';
website.listen(0, '127.0.0.1');
await once(website, 'listening');
const origin = `http://127.0.0.1:${website.address().port}`;
const browser = await chromium.launch();
try {
    // The agent prepares a draft.
    const draft = await ok('operator', 'packet_admin', { action: 'create_draft', name: 'Contact', origin: 'https://old.example', fields: 'email|Email|email|required' });
    const form = { form_id: draft.form_id };
    assert.deepEqual([draft.public_id, draft.enabled, draft.swimlane, draft.column, draft.destination_ok], [draft.form_id, false, 'Inbox', 'Inbox', true]);
    const updated = await ok('operator', 'packet_admin', { action: 'update_draft', ...form, origin });
    assert.deepEqual([updated.origin, updated.name, updated.fields], [origin, 'Contact', draft.fields]);
    await ok('operator', 'packet_admin', { action: 'update_draft', ...form, fields: 'email|Email|email|required\nmessage|Your "message"|textarea|required' });
    const seen = await ok('operatorRead', 'packet_details', { action: 'inspect', ...form });
    assert.equal(new URL(seen.action_url).origin, new URL(board).origin);
    const body = 'email=visitor%40example.org&message=Hello';
    assert.deepEqual(await ok('member', 'packet_forms', { action: 'validate', name: 'Contact', body }, 'mcp'), { valid: true, errors: [] });
    assert.deepEqual((await ok('memberRead', 'packet_forms', { action: 'validate', name: 'Contact', body: 'email=x' }, 'mcp')).errors, { email: 'invalid', message: 'required' });
    assert.deepEqual(await ok('memberRead', 'packet_forms', { action: 'list' }, 'mcp'), [{ name: 'Contact', enabled: false }]);
    assert.deepEqual(await ok('operator', 'packet_admin', { action: 'create_draft', name: 'Bad', origin: 'nowhere', fields: 'a|A|text|required' }),
        { created: false, error: 'Enter a form name and one valid website origin.' });
    console.log('PASS create_draft, update_draft, inspect, validate and list');

    // Who is refused.
    await refused(/Access denied/, 'outside', 'packet_details', { action: 'list' });
    await refused(/Access denied/, 'outside', 'packet_admin', { action: 'update_draft', ...form, name: 'Taken' });
    await refused(/Access denied/, 'outside', 'packet_disable', { action: 'disable', ...form, confirm: form.form_id });
    await refused(/Access denied/, 'outside', 'packet_details', { action: 'inspect', ...form, project_id: other });
    await refused(/Access denied/, 'member', 'packet_forms', { action: 'list', project_id: other }, 'mcp');
    await refused(/Access denied/i, 'member', 'packet_details', { action: 'list' }, 'mcp');
    await refused(/40[13]|admin|denied/i, 'member', 'packet_details', { action: 'list' });
    await refused(/not found|unknown|read/i, 'operatorRead', 'packet_admin', { action: 'update_draft', ...form, name: 'Taken' });
    await refused(/not found|unknown|read/i, 'operatorRead', 'packet_disable', { action: 'disable', ...form, confirm: form.form_id });
    await refused(/Send at least one setting/, 'operator', 'packet_admin', { action: 'update_draft', ...form });
    console.log('PASS an outside admin, a member and read-only tokens are refused');

    // A person turns the form on at settings_url.
    const admin = await (await browser.newContext()).newPage();
    await admin.goto(board);
    await admin.getByLabel('Username').fill('operator');
    await admin.getByLabel('Password').fill('fixture-operator');
    await admin.locator('form button[type=submit], form input[type=submit]').first().click();
    await admin.waitForURL(url => !url.pathname.startsWith('/login'));
    await admin.goto(seen.settings_url);
    assert.equal(await admin.getByLabel('Form action URL').inputValue(), seen.action_url);
    assert.equal(await admin.getByLabel('Example HTML').inputValue(), seen.example_html);
    await admin.getByLabel('I have reviewed this form and want to accept submissions').check();
    await admin.getByRole('button', { name: 'Enable form' }).click();
    await admin.getByText('Form enabled.').waitFor();
    await admin.getByRole('button', { name: 'Disable form' }).waitFor();
    await refused(/turned on/, 'operator', 'packet_admin', { action: 'update_draft', ...form, origin: 'https://evil.example' });

    // A visitor sends the markup the tool returned.
    html = seen.example_html;
    const visitor = await (await browser.newContext()).newPage();
    const send = async () => {
        await visitor.goto(origin);
        await visitor.getByLabel('Email').fill('visitor@example.org');
        await visitor.getByLabel('Your "message"').fill('Hello');
        const [response] = await Promise.all([
            visitor.waitForResponse(reply => reply.request().method() === 'POST'),
            visitor.getByRole('button', { name: 'Send' }).click(),
        ]);
        return response.status();
    };
    assert.equal(await send(), 202);
    const found = JSON.stringify(await ok('member', 'search_tasks', { query: 'title:Contact' }, 'mcp'));
    assert.match(found, /visitor@example\.org|Contact/);
    console.log('PASS a person turned the form on, update_draft is refused, and the returned markup makes a task search_tasks finds');

    await refused(/confirm/, 'operator', 'packet_disable', { action: 'disable', ...form });
    await refused(/confirm must repeat/, 'operator', 'packet_disable', { action: 'disable', ...form, confirm: 'Contact' });
    assert.equal(await send(), 202);
    const off = await ok('operator', 'packet_disable', { action: 'disable', ...form, confirm: form.form_id });
    assert.deepEqual([off.enabled, off.already_disabled, off.settings_url], [false, false, seen.settings_url]);
    assert.equal(await send(), 404);
    assert.equal((await ok('operator', 'packet_disable', { action: 'disable', ...form, confirm: form.form_id })).already_disabled, true);
    console.log('PASS packet_disable needs the right confirm, and the website form then answers 404');

    // A form made in the browser can be found and opened.
    await admin.goto(new URL('?' + new URLSearchParams({ controller: 'PacketSettingsController', action: 'create', plugin: 'Packet', destination: project }), board).href);
    await admin.getByLabel('Form name').fill('By hand');
    await admin.getByLabel('Allowed website origin').fill(origin);
    await admin.getByLabel('Routing').selectOption('inbox');
    await admin.getByRole('button', { name: 'Create form' }).click();
    await admin.getByLabel('Form action URL').waitFor();
    const listed = await ok('operator', 'packet_details', { action: 'list', limit: 1 });
    assert.deepEqual([listed.forms[0].name, listed.next_offset], ['By hand', 1]);
    assert.equal((await ok('operator', 'packet_details', { action: 'list', offset: 1 })).forms[0].form_id, form.form_id);
    assert.equal((await ok('operator', 'packet_details', { action: 'inspect', form_id: listed.forms[0].form_id })).name, 'By hand');
    console.log('PASS packet_details lists and inspects a form made in the browser');
    const manager = (tool, args) => ok('manager', tool, args, 'mcp');
    const activation = {action: 'enable', ...form, confirm: form.form_id};
    await refused(/Access denied/i, 'member', 'packet_enable', activation, 'mcp');
    await refused(/not found|unknown|read/i, 'managerRead', 'packet_enable', activation, 'mcp');
    await refused(/confirm/i, 'manager', 'packet_enable', {action: 'enable', ...form}, 'mcp');
    await refused(/confirm/i, 'manager', 'packet_enable', {...activation, confirm: 'wrong'}, 'mcp');
    assert.equal(await send(), 404);
    await manager('packet_enable', activation);
    assert.equal(await send(), 202);
    await manager('packet_disable', {...activation, action: 'disable'});
    console.log('PASS confirmed project manager website activation over /mcp');
    const mail = await manager('packet_admin', { action: 'create_resend', name: 'Leads' });
    assert.ok(mail.token?.startsWith('pkt_'));
    assert.equal(mail.action_url, board + 'form-intake/resend/emails');
    assert.equal(mail.action_url, mail.base_url + '/emails');
    const message = JSON.stringify({from: 'Contact <from@example.org>', to: ['leads@example.org'], subject: 'Info', html: '<p>Call me</p>'});
    assert.equal((await ok('member', 'packet_forms', { action: 'validate', name: 'Leads', body: message }, 'mcp')).valid, true);
    const post = async (token, status) => {
        const response = await fetch(mail.action_url, {
            method: 'POST', body: message, headers: {Authorization: 'Bearer ' + token, 'Content-Type': 'application/json', 'Idempotency-Key': 'lead/123'},
        });
        assert.equal(response.status, status);
        assert.equal(response.headers.has('set-cookie'), false);
        return response.json();
    };
    assert.equal(mail.enabled, false);
    await post(mail.token, 401);
    await manager('packet_enable', {action: 'enable', form_id: mail.form_id, confirm: mail.form_id});
    const receipt = await post(mail.token, 200);
    assert.ok(receipt.id);
    assert.deepEqual(await post(mail.token, 200), receipt);
    const target = {form_id: mail.form_id};
    const details = await ok('operatorRead', 'packet_details', { action: 'inspect', ...target });
    assert.ok(!('token' in details) && !('resend_token_hash' in details));
    await refused(/confirm/, 'operator', 'packet_rotate', { action: 'rotate_resend', ...target });
    const rotated = await manager('packet_rotate', { action: 'rotate_resend', ...target, confirm: mail.form_id });
    await post(mail.token, 401);
    assert.deepEqual(await post(rotated.token, 200), receipt);
    await ok('operator', 'packet_disable', { action: 'disable', ...target, confirm: mail.form_id });
    await post(rotated.token, 401);
    console.log('PASS Resend MCP setup, POST, retry, read-only inspection, rotation and disable');

    const api = async (method, params) => {
        const reply = await fetch(new URL('jsonrpc.php', board), {
            method: 'POST', headers: {Authorization: 'Basic ' + tokens.rpc, 'Content-Type': 'application/json'},
            body: JSON.stringify({jsonrpc: '2.0', id: ++id, method, params: {projectId: project, ...params}}),
        });
        const data = await reply.json();
        assert.equal(data.error, undefined);
        return data.result;
    };
    const created = await api('createResendIntake', {name: 'RPC Mail'});
    assert.equal(created.enabled, false);
    await api('enablePacketForm', {formId: created.form_id, confirm: created.form_id});
    const site = await api('createPacketFormDraft', {name: 'RPC site', origin, fields: 'email|Email|email|required'});
    assert.equal(site.enabled, false);
    assert.equal((await api('updatePacketFormDraft', {formId: site.form_id, name: 'Site edited'})).name, 'Site edited');
    await post(created.token, 200);
    assert.equal((await api('getPacketForm', {formId: created.form_id})).enabled, true);
    assert.equal((await api('disablePacketForm', {formId: created.form_id})).enabled, false);
    await post(created.token, 401);
    console.log('PASS personal JSON-RPC setup, inspect, send and disable');

    await admin.goto(mail.settings_url);
    assert.equal(await admin.getByLabel('Resend POST URL').count(), 1);
    assert.equal(await admin.getByLabel('Resend POST URL').inputValue(), mail.action_url);
    assert.equal(await admin.getByLabel('Example HTML').count(), 0);
    await admin.getByLabel('I have reviewed this form and want to accept submissions').check();
    await admin.getByRole('button', { name: 'Enable form' }).click();
    await admin.getByText('Form enabled.').waitFor();
    await post(rotated.token, 200);
    await admin.getByText('Back to forms').click();
    await admin.getByLabel('Form type').selectOption('resend');
    await admin.getByRole('button', {name: 'Configure form'}).click();
    await admin.getByLabel('Form name').fill('Manual');
    await admin.getByLabel('Routing').selectOption('inbox');
    await admin.getByRole('button', { name: 'Create form' }).click();
    const manual = await admin.getByLabel('Server token').inputValue();
    await post(manual, 401);
    await admin.getByLabel('I have reviewed this form and want to accept submissions').check();
    await admin.getByRole('button', { name: 'Enable form' }).click();
    await admin.getByText('Form enabled.').waitFor();
    await post(manual, 200);
    console.log('PASS Resend settings start disabled, require confirmation to activate, and issue a working token');
} finally {
    await browser.close();
    website.close();
}
