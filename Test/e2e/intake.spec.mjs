import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { mkdir } from 'node:fs/promises';
import { createServer, request as httpRequest } from 'node:http';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT ?? 'playwright');
const board = process.env.PACKET_TEST_BOARD ?? 'http://127.0.0.1:8148/';
const token = process.env.PACKET_TEST_TOKEN;
const evidence = process.env.PACKET_TEST_EVIDENCE;
assert.ok(token && evidence, 'Set PACKET_TEST_TOKEN and PACKET_TEST_EVIDENCE for the throwaway board.');
await mkdir(evidence, { recursive: true });

async function rpc(method, params = {}) {
    const response = await fetch(new URL('jsonrpc.php', board), {
        method: 'POST',
        headers: {
            Authorization: 'Basic ' + Buffer.from('jsonrpc:' + token).toString('base64'),
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
    });
    const result = await response.json();
    assert.ok(!result.error, method + ' failed');
    return result.result;
}

function settings(action = 'index', fields = {}) {
    const query = new URLSearchParams({ controller: 'PacketSettingsController', action, plugin: 'Packet', ...fields });
    return new URL('?' + query, board).href;
}

async function snapshot(page, name) {
    const png = join(evidence, name + '.png');
    const webp = join(evidence, name + '.webp');
    await page.screenshot({ path: png, fullPage: true });
    execFileSync('convert', [png, '-strip', '-quality', '80', webp]);
}

async function adminLogin(page) {
    await page.goto(board);
    await page.getByLabel('Username').fill('admin');
    await page.getByLabel('Password').fill('admin');
    await page.locator('form button[type=submit], form input[type=submit]').first().click();
    await page.waitForURL(url => !url.pathname.startsWith('/login'));
}

function send(action, origin, body, method = 'POST') {
    return fetch(action, {
        method,
        headers: { Origin: origin, Accept: 'application/json' },
        body: method === 'POST' ? new URLSearchParams(body) : undefined,
        redirect: 'manual',
    });
}

function postMeasured(action, origin, body, chunked) {
    return new Promise((resolve, reject) => {
        const headers = { Origin: origin, 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' };
        if (chunked) {
            headers['Transfer-Encoding'] = 'chunked';
        } else {
            headers['Content-Length'] = Buffer.byteLength(body);
        }
        const request = httpRequest(action, { method: 'POST', headers }, response => {
            response.resume();
            response.on('end', () => resolve(response.statusCode));
        });
        request.on('error', reject);
        request.end(body);
    });
}

const existing = await rpc('getAllProjects');
assert.ok(!existing.some(project => project.name === 'Packet browser fixture'), 'Run on a fresh board.');
const projectId = Number(await rpc('createProject', { name: 'Packet browser fixture' }));
let html = '';
const website = createServer((_request, response) => {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    response.end('<!doctype html><html lang="en"><title>Website fixture</title><main>' + html + '</main></html>');
});
website.listen(0, '127.0.0.1');
await once(website, 'listening');
const origin = 'http://127.0.0.1:' + website.address().port;
const browser = await chromium.launch({ headless: true });
try {
    const administrator = await browser.newContext({ viewport: { width: 1280, height: 800 }, colorScheme: 'light' });
    const admin = await administrator.newPage();
    const pageErrors = [];
    admin.on('pageerror', error => pageErrors.push(error.message));
    await adminLogin(admin);
    await admin.goto(settings());
    await admin.getByLabel('Project').selectOption(String(projectId));
    await admin.getByRole('button', { name: 'Configure form' }).click();
    await admin.getByLabel('Form name').fill('Website contact');
    await admin.getByLabel('Allowed website origin').fill(origin);
    await admin.getByLabel('Routing').selectOption('inbox');
    await admin.getByRole('button', { name: 'Create form' }).click();
    await admin.getByLabel('Form action URL').waitFor();
    await admin.getByLabel('Accept submissions').check();
    await admin.getByRole('button', { name: 'Save form' }).click();
    await admin.getByLabel('Accept submissions').waitFor();
    assert.equal(await admin.getByLabel('Accept submissions').isChecked(), true);

    const action = await admin.getByLabel('Form action URL').inputValue();
    assert.equal(new URL(action).origin, new URL(board).origin);
    assert.match(new URL(action).pathname, /^\/form-intake\/v1\/[a-f0-9]{32}$/);
    html = await admin.getByLabel('Example HTML').inputValue();
    const editUrl = admin.url();

    for (const [device, viewport] of [['desktop', { width: 1280, height: 800 }], ['phone', { width: 375, height: 812 }]]) {
        for (const scheme of ['light', 'dark']) {
            await admin.setViewportSize(viewport);
            await admin.emulateMedia({ colorScheme: scheme });
            assert.equal(await admin.evaluate(() => getComputedStyle(document.documentElement).colorScheme), scheme);
            await snapshot(admin, 'settings-' + device + '-' + scheme);
        }
    }

    const visitor = await browser.newContext();
    const page = await visitor.newPage();
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.goto(origin);
    await page.getByLabel('Reply email').fill('visitor@example.org');
    await page.getByLabel('Message').fill('Please contact me about the site redesign.');
    const [native] = await Promise.all([
        page.waitForResponse(response => response.url() === action && response.request().method() === 'POST'),
        page.getByRole('button', { name: 'Send' }).click(),
    ]);
    assert.equal(native.status(), 202);
    assert.equal(native.headers()['set-cookie'], undefined);
    await page.getByRole('heading', { name: 'Your submission was received.' }).waitFor();

    for (const [device, viewport] of [['desktop', { width: 1280, height: 800 }], ['phone', { width: 375, height: 812 }]]) {
        for (const scheme of ['light', 'dark']) {
            await page.setViewportSize(viewport);
            await page.emulateMedia({ colorScheme: scheme });
            await snapshot(page, 'confirmation-' + device + '-' + scheme);
        }
    }

    await page.goto(origin);
    const inline = await page.evaluate(async url => {
        const result = await fetch(url, {
            method: 'POST',
            credentials: 'omit',
            headers: { Accept: 'application/json' },
            body: new URLSearchParams({ email: 'visitor@example.org', message: 'Second inquiry' }),
        });
        return [result.status, await result.json()];
    }, action);
    assert.deepEqual(inline, [202, { message: 'Your submission was received.' }]);

    const formId = new URL(action).pathname.split('/').at(-1);
    const fallback = new URL('?' + new URLSearchParams({
        controller: 'PacketSubmissionController', action: 'submit', plugin: 'Packet', form_id: formId,
    }), board);
    await admin.goto(editUrl);
    const sidBefore = (await administrator.cookies()).find(cookie => cookie.name === 'KB_SID');
    assert.ok(sidBefore);
    const withSession = await administrator.request.post(fallback.href, {
        headers: { Origin: origin, Accept: 'application/json' },
        form: { email: 'visitor@example.org', message: 'Third inquiry' },
    });
    assert.equal(withSession.status(), 202);
    assert.equal(withSession.headers()['set-cookie'], undefined);
    const sidAfter = (await administrator.cookies()).find(cookie => cookie.name === 'KB_SID');
    assert.deepEqual(sidAfter, sidBefore);
    await admin.reload();
    await admin.getByLabel('Form action URL').waitFor();

    const column = (await rpc('getColumns', { project_id: projectId })).find(row => row.title === 'Inbox');
    const lane = (await rpc('getAllSwimlanes', { project_id: projectId })).find(row => row.name === 'Inbox');
    const tasks = await rpc('getAllTasks', { project_id: projectId });
    assert.equal(tasks.length, 3);
    for (const task of tasks) {
        assert.equal(task.title, 'Website contact');
        assert.equal(Number(task.creator_id), 0);
        assert.equal(Number(task.column_id), Number(column.id));
        assert.equal(Number(task.swimlane_id), Number(lane.id));
    }
    assert.match(tasks.map(task => task.description).join('\n'), /site redesign/);
    const existingTask = await rpc('createTask', { title: 'Website redesign project', project_id: projectId });
    const relationship = (await rpc('getAllLinks'))[0];
    const linkId = await rpc('createTaskLink', { task_id: Number(tasks[0].id), opposite_task_id: Number(existingTask), link_id: Number(relationship.id) });
    assert.ok(Number(linkId) > 0);
    const taskLinks = await rpc('getAllTaskLinks', { task_id: Number(tasks[0].id) });
    assert.ok(taskLinks.some(row => Number(row.task_id) === Number(existingTask)));

    const fields = { email: 'visitor@example.org', message: 'Example' };
    assert.equal((await send(action, 'https://other.example', fields)).status, 403);
    assert.equal((await send(action, origin, fields, 'GET')).status, 405);
    assert.equal((await send(action, origin, { message: 'Missing email' })).status, 422);
    assert.equal((await send(action, origin, { ...fields, _intake_trap: 'Filled' })).status, 202);
    const atLimit = 'email=visitor%40example.org&message=' + '%61'.repeat(5449) + 'a';
    const exact = atLimit + 'a'.repeat(16384 - Buffer.byteLength(atLimit));
    assert.equal(Buffer.byteLength(exact), 16384);
    assert.equal(await postMeasured(action, origin, exact, false), 202);
    assert.equal(await postMeasured(action, origin, exact + 'a', false), 413);
    assert.equal(await postMeasured(action, origin, exact + 'a', true), 413);

    const quota = await page.evaluate(async url => {
        for (let attempt = 0; attempt < 25; ++attempt) {
            const result = await fetch(url, {
                method: 'POST', credentials: 'omit', headers: { Accept: 'application/json' },
                body: new URLSearchParams({ message: 'Missing email' }),
            });
            if (result.status === 429) {
                return Number(result.headers.get('Retry-After'));
            }
        }
        return 0;
    }, action);
    assert.ok(quota > 0 && quota <= 60);

    await admin.getByLabel('Accept submissions').uncheck();
    await admin.getByRole('button', { name: 'Save form' }).click();
    assert.equal((await send(action, origin, fields)).status, 404);
    assert.equal((await rpc('getAllTasks', { project_id: projectId })).length, 5);
    assert.deepEqual(pageErrors, []);
    console.log('PASS: setup, Inbox task routing, HTML form, credentialless fetch, cookie isolation, native task link, limits, and disable');
    console.log('PASS: 8 screenshots across desktop and phone, light and dark');
} finally {
    await browser.close();
    await new Promise(resolve => website.close(resolve));
}
