import {after, before, test} from 'node:test';
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import {chromium, expect} from '@playwright/test';
import {localeAssets} from './locale-assets.mjs';

let browser, server, origin;
before(async () => {
  const assets = new Map(await Promise.all(['studio.js', 'studio.css'].map(async name =>
    ['/' + name, await readFile(new URL('../../packages/react/dist/' + name, import.meta.url))])));
  for (const [name, value] of await localeAssets({raw: true})) assets.set('/' + name, value);
  server = createServer((request, response) => {
    const path = new URL(request.url, 'http://localhost').pathname;
    response.setHeader('Content-Type', path.endsWith('.js') ? 'text/javascript' : path.endsWith('.css') ? 'text/css' : 'text/html');
    response.end(assets.get(path) ?? '<!doctype html><div id="studio" style="height:100vh"></div>');
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  origin = 'http://127.0.0.1:' + server.address().port;
  browser = await chromium.launch();
});
after(async () => {
  await browser?.close();
  await new Promise(resolve => server?.close(resolve));
});

test('file actions send revision and idempotency headers and refresh the library', async () => {
  const page = await browser.newPage({viewport: {width: 1280, height: 900}});
  try {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const original = {id: 'asset', name: 'Brief.txt', kind: 'file', mediaType: 'text', mimeType: 'text/plain',
      size: 9, versionId: 'v1', revision: 1, updatedAt: '2026-11-29T09:00:00Z', readOnly: false, trashedAt: null};
    const items = [original];
    const mutations = [];
    await page.route('**/api/workspaces/**', async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (path.endsWith('/duplicate-file')) {
        mutations.push(request.headers()['idempotency-key']);
        assert.deepEqual(request.postDataJSON(), {revision: 1, name: 'Separate copy.txt'});
        const copy = {...original, id: 'copy', versionId: 'copy-v1', name: 'Separate copy.txt'};
        items.push(copy);
        return route.fulfill({status: 201, json: copy});
      }
      if (path.endsWith('/replace-file')) {
        mutations.push(request.headers()['idempotency-key']);
        assert.match(request.postData(), /name="revision"\r\n\r\n1/);
        assert.match(request.postData(), /New text content/);
        items[0] = {...original, versionId: 'v2', revision: 2};
        return route.fulfill({json: items[0]});
      }
      return route.fulfill({json: {items: [...items], nextCursor: null, hasMore: false, canWrite: true}});
    });
    await page.goto(origin);
    await page.evaluate(async () => {
      const {mountMediaStudio, createHttpTransport} = await import('/studio.js');
      const http = createHttpTransport({baseUrl: '/api', csrfToken: () => 'test-csrf'});
      const workspace = {id: 'w', name: 'Workspace', role: 'owner'};
      mountMediaStudio(document.querySelector('#studio'), {theme: 'light', transport: {
        workspaces: async () => ({items: [workspace], canCreate: false}),
        workspace: async () => workspace,
        browse: async (id, query) => query.view === 'folders'
          ? {items: [], canWrite: true, nextCursor: null, hasMore: false}
          : (await fetch('/api/workspaces/' + id + '/entries')).json(),
        contentUrl: http.contentUrl,
        duplicateFile: http.duplicateFile,
        replaceFile: http.replaceFile,
      }});
    });
    const actions = page.getByRole('button', {name: 'More actions: Brief.txt', exact: true});
    await actions.click();
    await page.getByRole('menuitem', {name: 'Duplicate file', exact: true}).click();
    const duplicate = page.getByRole('dialog', {name: 'Duplicate file', exact: true});
    await duplicate.getByRole('textbox').fill('Separate copy.txt');
    await duplicate.getByRole('button', {name: 'Duplicate file', exact: true}).click();
    await expect(duplicate).toHaveCount(0);
    await expect(page.getByRole('button', {name: 'More actions: Separate copy.txt', exact: true})).toBeVisible();

    await actions.click();
    await page.getByRole('menuitem', {name: 'Replace file', exact: true}).click();
    const replace = page.getByRole('dialog', {name: 'Replace file', exact: true});
    const save = replace.getByRole('button', {name: 'Replace file', exact: true});
    await expect(save).toBeDisabled();
    await replace.locator('input[type=file]').setInputFiles({name: 'new.txt', mimeType: 'text/plain', buffer: Buffer.from('New text content')});
    await save.click();
    await expect(replace).toHaveCount(0);

    assert.equal(new Set(mutations).size, 2);
    for (const key of mutations) assert.match(key, /^[a-z0-9-]{16,128}$/i);
    assert.deepEqual(errors, []);
  } finally {
    await page.close();
  }
});
