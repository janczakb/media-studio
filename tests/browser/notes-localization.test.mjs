import {readFile} from 'node:fs/promises';
import {test} from 'node:test';
import {chromium,expect} from '@playwright/test';

const dist=new URL('../../packages/react/dist/',import.meta.url);

test('the note frame updates its language without losing the unsaved document',async()=>{
  const browser=await chromium.launch();
  try {
    const page=await browser.newPage();
    await page.route('http://studio.test/**',async route=>{
      const name=new URL(route.request().url()).pathname.slice(1);
      if(name==='note-editor.js'||name.startsWith('studio-locale-')){
        return route.fulfill({contentType:'text/javascript',body:await readFile(new URL(name,dist))});
      }
      await route.fulfill({contentType:'text/html',body:'<iframe title="Note"></iframe>'});
    });
    await page.goto('http://studio.test/');
    await page.evaluate(()=>{
      window.addEventListener('message',async event=>{
        const frame=document.querySelector('iframe');
        if(event.source!==frame.contentWindow||event.data?.type!=='flex-note-load')return;
        const {messages}=await import('/studio-locale-en.js');
        frame.contentWindow.postMessage({
          type:'flex-note-init',channel:'fixture',document:{type:'doc',content:[{type:'paragraph'}]},
          editable:true,background:'#fff',localization:{locale:'en',direction:'ltr',messages},
        },location.origin);
      });
      document.querySelector('iframe').srcdoc='<div id="note-root"></div><script type="module" src="/note-editor.js"></script>';
    });
    const frame=page.frameLocator('iframe[title="Note"]');
    await expect(frame.getByRole('button',{name:'Bold',exact:true})).toBeVisible();
    await frame.locator('[contenteditable="true"]').fill('Unsaved note');
    await page.evaluate(async()=>{
      const {messages}=await import('/studio-locale-pl.js');
      document.querySelector('iframe').contentWindow.postMessage({
        type:'flex-note-locale',channel:'fixture',
        localization:{locale:'pl-PL',direction:'ltr',messages:{...messages,noteEditorBold:'Pogrub tekst'}},
      },location.origin);
    });
    await expect(frame.getByRole('button',{name:'Pogrub tekst',exact:true})).toBeVisible();
    await expect(frame.locator('html')).toHaveAttribute('lang','pl-PL');
    await expect(frame.locator('[contenteditable="true"]')).toHaveText('Unsaved note');
  } finally {
    await browser.close();
  }
});
