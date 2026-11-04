'use strict';
// Run the actual registered script without network, credentials or a database.
const fs=require('node:fs'), vm=require('node:vm'), assert=require('node:assert/strict'), path=require('node:path');
const root=path.join(__dirname,'..');
const template=fs.readFileSync(path.join(root,'widgets/views/player.php'),'utf8').replace(/\r\n/g,'\n');
const source=template.split("$js = <<<'JS'\n")[1].split('\nJS;')[0]
 .replace('__PT_ID__','"test"').replace('__PT_PASSWORD_URL__','"/password"')
 .replace('__PT_EMBED_URL__','"https://video.example/embed/test"')
 .replace('__PT_TRANSCRIPT_URL__','"/transcript"').replace('__PT_TITLE__','"Test"');
assert.match(fs.readFileSync(path.join(root,'widgets/Player.php'),'utf8'),/clickToLoad = true/);
function fixture(){
 const nodes=new Map(),requests=[],timers=new Set();
 function node(id){const n={id,listeners:{},children:[],isConnected:true,hidden:true,dataset:{},style:{},
  classList:{toggle(){},add(){},remove(){}},setAttribute(){},querySelector(){return {textContent:''};},
  appendChild(c){this.children.push(c);if(c.id)nodes.set(c.id,c);},addEventListener(e,f){this.listeners[e]=f;},
  remove(){nodes.delete(this.id);this.isConnected=false;}};nodes.set(id,n);return n;}
 for(const s of ['load','container','transcript','transcript-dock','transcript-panel','transcript-copy','transcript-list'])node('test-'+s);
 vm.runInNewContext(source,{document:{getElementById:id=>nodes.get(id),createElement:()=>node(''),createTextNode:text=>({text})},
  fetch:async url=>{requests.push(url);return {ok:true,json:async()=>url==='/password'?{password:'test-only'}:{status:'processing'}};},
  window:{setInterval:f=>{timers.add(f);return f;},clearInterval:f=>timers.delete(f),
   setTimeout:f=>{timers.add(f);return f;},clearTimeout:f=>timers.delete(f),
   PeerTubePlayer:class{async setVideoPassword(){}async play(){}}}});
 return {nodes,requests,timers};
}
async function settle(){for(let i=0;i<10;i++)await Promise.resolve();}
(async()=>{
 const f=fixture();assert.deepEqual(f.requests,[],'No initial requests');assert.equal(f.nodes.has('test'),false,'No initial iframe');assert.equal(f.timers.size,0,'No initial polling');
 f.nodes.get('test-transcript').listeners.click();await settle();assert.deepEqual(f.requests,['/transcript'],'Transcript click must not load player');assert.equal(f.nodes.has('test'),false);
 f.nodes.get('test-transcript').listeners.click();assert.equal(f.timers.size,0,'Closing stops polling');
 const g=fixture(),click=g.nodes.get('test-load').listeners.click;click();click();await settle();
 assert.deepEqual(g.requests,['/password'],'Double-click creates only one player request');assert.equal(g.nodes.get('test').src,'https://video.example/embed/test');assert.equal(g.nodes.has('test-load'),false);assert.equal(g.timers.size,0,'Playback must not start transcript polling');
 console.log('Player loading regression checks passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
