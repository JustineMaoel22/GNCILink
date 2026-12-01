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
    await visit('?page=home');
    await evaluate(`(()=>{const doc=VE.state.doc, video=doc.querySelector('.hero-slide video[data-autoplay-on-active]');if(!video)throw Error('Editor autoplay video missing');window.testVideo=video;const i=[...doc.querySelectorAll('.hero-slide')].indexOf(video.closest('.hero-slide'));doc.querySelectorAll('.hero-dots span')[i]?.click();})()`);
    await until(()=>evaluate('testVideo.muted && !testVideo.paused && testVideo.currentTime>0'),'Editor video did not autoplay muted');
    assert.equal(await evaluate(`testVideo.closest('.hero-slide').querySelector('.media-play-control').hidden`),true);
    console.log('PASS: authenticated homepage preview autoplays muted with the Pause button hidden.');
    assert.deepEqual(errors,[],'No browser runtime errors');
})().catch(e=>{console.error(e);process.exitCode=1;}).finally(()=>{
    for(const auth of sessions) fixture(['destroy',auth.value]);
    if(socket)socket.close();browser.kill();
});




