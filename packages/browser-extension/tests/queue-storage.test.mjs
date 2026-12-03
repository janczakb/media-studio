import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {fileURLToPath} from 'node:url';
import {test} from 'node:test';
import {chromium} from '@playwright/test';
import {build} from 'esbuild';

test('Capture preserves receipts and reclaims only screenshots without references', async t => {
  const app = createServer((request, response) => response.end('<!doctype html><title>Capture queue</title>'));
  await new Promise(resolve => app.listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise(resolve => app.close(resolve)));
  const browser = await chromium.launch({channel: 'chromium'});
  t.after(() => browser.close());
  const {outputFiles} = await build({
    entryPoints: [fileURLToPath(new URL('../src/core/storage.ts', import.meta.url))],
    bundle: true,
    format: 'iife',
    globalName: 'queueStorage',
    write: false,
  });
  const page = await browser.newPage();
  await page.goto(`http://127.0.0.1:${app.address().port}`);
  await page.addScriptTag({content: outputFiles[0].text});

  const job = await page.evaluate(async () => {
    const {read, save, updateJob} = window.queueStorage;
    await save('jobs', {id: 'demo', attemptId: 'a', state: 'uploading', loaded: 0, session: null});
    await Promise.all([
      updateJob('demo', job => ({...job, session: 'session-receipt'})),
      updateJob('demo', job => ({...job, attemptId: null, state: 'paused'})),
      updateJob('demo', job => job.attemptId === 'a' ? {...job, loaded: 100} : undefined),
    ]);
    return read('jobs', 'demo');
  });
  assert.deepEqual(job, {id: 'demo', attemptId: null, state: 'paused', loaded: 0, session: 'session-receipt'});

  const retained = await page.evaluate(async () => {
    const {list, readBlob, rememberBatch, save, updateJob} = window.queueStorage;
    function storeScreenshot(id, createdAt) {
      return rememberBatch({id, createdAt, assets: [{localBlobId: id}]}, {id, blob: new Blob([id])});
    }
    await save('jobs', {id: 'demo', state: 'paused', asset: {localBlobId: 'screenshot-0'}});
    await save('blobs', {id: 'old-orphan', blob: new Blob(['orphan'])});
    for (let index = 0; index < 7; index++) await storeScreenshot('screenshot-' + index, index);
    const before = {
      batches: (await list('batches')).length,
      ids: (await list('blobs')).map(value => value.id),
      resumed: await (await readBlob('screenshot-0')).text(),
    };
    await updateJob('demo', job => ({...job, state: 'cancelled'}));
    await storeScreenshot('screenshot-7', 7);
    return {before, removedAfterCancellation: await readBlob('screenshot-0') === undefined};
  });
  assert.deepEqual(retained, {
    before: {batches: 5, ids: ['screenshot-0', 'screenshot-2', 'screenshot-3', 'screenshot-4', 'screenshot-5', 'screenshot-6'], resumed: 'screenshot-0'},
    removedAfterCancellation: true,
  });
});
