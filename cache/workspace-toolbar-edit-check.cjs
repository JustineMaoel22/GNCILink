const assert = require('node:assert/strict');
const fs = require('node:fs'), os = require('node:os'), path = require('node:path');
const {spawn, spawnSync} = require('node:child_process');
const base = 'http://localhost:8080';
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'gnci-editor-removal-'));
const browser = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', ['--headless=new', '--disable-gpu', '--no-first-run', '--remote-debugging-port=0', '--user-data-dir='+profile, 'about:blank'], {windowsHide:true, stdio:'ignore'});
const delay = ms => new Promise(r => setTimeout(r, ms));
const sessions = [];
let socket, serial = 0;
const pending = new Map(), errors = [];
function fixture(args) {
    const r = spawnSync('docker', ['compose','exec','-T','--user','www-data','web','php','tests/editor-presence-session.php',...args], {encoding:'utf8',windowsHide:true});
    if (r.status !== 0) throw Error(r.stderr || r.stdout);
    return r.stdout;
}
async function until(fn, message) {
    for (let end = Date.now()+25000; Date.now()<end;) { if (await fn()) return; await delay(100); }
    throw Error(message);
}
function send(method, params={}) {
    return new Promise((resolve,reject) => {
        const id = ++serial;
        pending.set(id, d => d.error ? reject(Error(JSON.stringify(d.error))) : resolve(d.result));
        socket.send(JSON.stringify({id,method,params}));
    });
}
async function evaluate(expression) {
    const r = await send('Runtime.evaluate', {expression,returnByValue:true,awaitPromise:true});
    if (r.exceptionDetails) throw Error(JSON.stringify(r.exceptionDetails));
    return r.result.value;
}
async function visit(page) {
    await evaluate('window.__previousEditor=true');
    await send('Page.navigate',{url:base+'/admin/content-edit.php'+page});
    await until(() => evaluate('!window.__previousEditor && !!window.VE && !!VE.state.doc && document.getElementById("veLoader").hidden'), 'Editor did not load '+page);
    assert.equal(await evaluate(`!!document.querySelector('#ceTable, #page-panel-hub, a[href*="page=hub"]')`),false,'Retired list absent');
}
async function request(auth, url, redirect='follow') {
    return fetch(new URL(url,base), {headers:{Cookie:auth.name+'='+auth.value},redirect});
}
(async () => {
    await until(() => fs.existsSync(path.join(profile,'DevToolsActivePort')), 'Chrome unavailable');
    const port = fs.readFileSync(path.join(profile,'DevToolsActivePort'),'utf8').split('\n')[0];
    const tabs = await (await fetch('http://127.0.0.1:'+port+'/json/list')).json();
    socket = new WebSocket(tabs.find(t => t.type==='page').webSocketDebuggerUrl);
    await new Promise(r => socket.addEventListener('open',r,{once:true}));
    socket.addEventListener('message',e => {
        const d = JSON.parse(e.data);
        if (pending.has(d.id)) { pending.get(d.id)(d); pending.delete(d.id); }
        if (d.method==='Runtime.exceptionThrown') errors.push(d.params.exceptionDetails.text);
    });
    await send('Page.enable'); await send('Runtime.enable');
    const auth=JSON.parse(fixture(['Super Admin'])); sessions.push(auth);
    await send('Network.setCookie',{name:auth.name,value:auth.value,url:base,httpOnly:true});
    await visit('?page=history');
    await until(()=>evaluate('Boolean(VE.presence().token())'),'Presence connected');
    await evaluate('document.getElementById("vePresenceButton").click()');
    await until(()=>evaluate('!document.getElementById("vePresencePanel").hidden && document.querySelector("#vePresenceList li") !== null'),'Presence list opens');
    await evaluate('document.getElementById("vePresenceButton").click()');
    await evaluate('[...document.querySelectorAll(".ve-edit-tools button")].find(b=>b.textContent==="Start editing").click()');
    await until(()=>evaluate('Boolean(document.querySelector(".ve-edit-tools .is-editing")) && !VE.state.preview'),'Start editing enables the canvas');
    await evaluate(`window.testField=[...VE.state.doc.querySelectorAll('[contenteditable]')].find(e=>e.isContentEditable&&e.__ve&&!e.closest('header,footer'));window.testOriginal=testField.innerHTML;testField.textContent='Toolbar verification';testField.dispatchEvent(new VE.state.win.Event('input',{bubbles:true}));`);
    await until(()=>evaluate('!document.getElementById("veUndo").disabled'),'Undo enabled');
    await evaluate('document.getElementById("veUndo").click()');
    assert.equal(await evaluate('testField.innerHTML===testOriginal'),true);
    await evaluate('document.getElementById("veRedo").click()');
    assert.equal(await evaluate('testField.textContent'),'Toolbar verification');
    await evaluate(`window.testDraftCount=0;const presence=VE.presence(), currentFetch=presence.fetch;presence.fetch=function(url,opts){if(String(url).includes('editor-draft-handler')&&opts.body.get('action')==='save'){testDraftCount++;return new Promise(resolve=>window.finishTestDraft=()=>resolve(new Response(JSON.stringify({success:false,error:'Simulated draft failure'}),{status:422})));}return currentFetch(url,opts);};document.getElementById('veSaveDraft').click();`);
    await until(()=>evaluate('testDraftCount===1'),'Draft request started');
    assert.deepEqual(await evaluate('["veSaveDraft","vePrimary"].map(id=>document.getElementById(id).disabled)'),[true,true]);
    assert.equal(await evaluate('document.getElementById("veSaveDraft").getAttribute("aria-busy")'),'true');
    await evaluate('document.getElementById("veSaveDraft").click();finishTestDraft()');
    await until(()=>evaluate('!VE.state.busy && document.body.textContent.includes("Simulated draft failure")'),'Draft failure surfaced');
    assert.equal(await evaluate('testDraftCount'),1);
    await evaluate('document.getElementById("veUndo").click();document.querySelector(".ve-edit-tools .is-editing").click()');
    await until(()=>evaluate('!document.querySelector(".ve-edit-tools .is-editing") && VE.state.preview'),'Exit editing returns to preview');
    console.log('PASS: presence, Start/Exit editing, Undo/Redo, and draft loading, duplicate protection, and failure feedback.');
    assert.deepEqual(errors,[],'No browser runtime errors');
})().catch(e=>{console.error(e);process.exitCode=1;}).finally(()=>{
    for(const auth of sessions) fixture(['destroy',auth.value]);
    if(socket)socket.close();browser.kill();
});







