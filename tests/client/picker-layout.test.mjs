import {test} from 'node:test';
import assert from 'node:assert/strict';
import {build} from 'esbuild';
import {fileURLToPath} from 'node:url';
const output=await build({entryPoints:[fileURLToPath(new URL('../../packages/react/src/components/layout/layout-config.ts',import.meta.url))],bundle:true,write:false,format:'esm',platform:'node'});
const {resolveViewLayout}=await import('data:text/javascript;base64,'+Buffer.from(output.outputFiles[0].text).toString('base64'));
test('picker navigation is opt-in and never exposes the management rail',()=>{
 assert.equal(resolveViewLayout('files',undefined,true).panel,false);
 for(const picker of ['folders','workspaces']){
  const layout=resolveViewLayout('files',{picker,panelWidth:300},true);
  assert.equal(layout.panel,'library');assert.equal(layout.rail,false);assert.equal(layout.panelWidth,300);
 }
 assert.equal(resolveViewLayout('files',{picker:'compact',views:{files:{panel:'library'}}},true).panel,false);
 assert.equal(resolveViewLayout('files',undefined,false).panel,'library');
});
