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
    for (const role of ['Super Admin','Content Editor']) {
        const auth=JSON.parse(fixture([role])); sessions.push(auth);
        await send('Network.clearBrowserCookies');
        await send('Network.setCookie',{name:auth.name,value:auth.value,url:base,httpOnly:true});
        await visit('?page=college-departments');
        const option=await evaluate(`Array.from(document.querySelectorAll('#veSubSelect option, select option')).find(o=>o.textContent.includes('Criminology'))?.value`);
        if(option) await visit('?page=college-departments&sub='+encodeURIComponent(new URL(option,base).searchParams.get('slug')));
        for (const width of [1920,1440,1366,1024,768,480,390,360]) {
            await send('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<500});
            await delay(200);
            assert.ok(await evaluate('document.querySelector(".ve-top").scrollWidth <= innerWidth'), 'Toolbar fits viewport');
            assert.ok(await evaluate('[...document.querySelectorAll(".ve-top button:not([hidden]),.ve-top select")].filter(e=>e.getClientRects().length).every(e=>{const r=e.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1})'), 'Controls fit viewport');
            await evaluate('document.querySelector(".ve-devices [data-device=mobile]").click()');
            assert.equal(await evaluate('document.querySelector(".ve-stage").dataset.device'),'mobile');
            await evaluate('document.querySelector(".ve-devices [data-device=desktop]").click()');
            assert.deepEqual(await evaluate('(()=>{const all=[...document.querySelectorAll(".ve-top button,.ve-top summary,.ve-top select,.ve-top a")].filter(e=>e.getClientRects().length&&(e.tagName==="SUMMARY"||!e.closest("details:not([open])")));return all.flatMap((e,i)=>all.slice(i+1).filter(f=>{let a=e.getBoundingClientRect(),b=f.getBoundingClientRect();return Math.min(a.right,b.right)-Math.max(a.left,b.left)>=1&&Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>=1;}).map(f=>[e.id||e.outerHTML.slice(0,85),f.id||f.outerHTML.slice(0,85)]));})()'),[],'Controls overlap at '+width);
            assert.equal(await evaluate('document.querySelector("#vePrimary").getBoundingClientRect().top < document.querySelector(".ve-actions").getBoundingClientRect().top'),true,'Publish above editing tools');
            if (width <= 900) {
                await evaluate('document.querySelector("#veWorkspaceMore summary").click()');
                assert.ok(await evaluate('(()=>{const r=document.querySelector(".ve-workspace-links").getBoundingClientRect();return r.width>0&&r.left>=0&&r.right<=innerWidth;})()'),'Workspace menu fits '+width);
                await evaluate('document.dispatchEvent(new KeyboardEvent("keydown",{key:"Escape",bubbles:true}))');
                assert.equal(await evaluate('document.querySelector("#veWorkspaceMore").open'),false);
            }
            await evaluate('document.getElementById("veOutlineBtn").click()');
            assert.ok(await evaluate('Boolean(document.querySelector(".ve-outline-row"))'));
            await evaluate('document.querySelector(".ve-outline-row").click()');
            assert.ok(await evaluate('document.getElementById("vePop").hidden'));
            const toolbarTop=await evaluate('document.querySelector(".ve-top").getBoundingClientRect().top');
            await evaluate('VE.state.win.scrollTo(0,400)');
            assert.equal(await evaluate('document.querySelector(".ve-top").getBoundingClientRect().top'),toolbarTop);
            await evaluate('document.getElementById("veSettingsBtn").click()');
            assert.equal(await evaluate('document.getElementById("veDrawer").hidden'),false);
            assert.ok(await evaluate('document.querySelectorAll("#veDrawer .dept-media-card").length>0'));
            await evaluate(`(()=>{const c=[...document.querySelectorAll('#veDrawer .dept-media-card')].find(c=>c.textContent.includes('Criminology'))||document.querySelector('#veDrawer .dept-media-card');window.checkCard=c;c.open=true;c.querySelector('[data-tab="more"]').click();})()`);
            assert.ok(await evaluate('checkCard.querySelector(".btn-dept-archive").getClientRects().length>0'));
            assert.ok(await evaluate('checkCard.querySelector(".btn-dept-delete").getClientRects().length>0'));
            await evaluate('checkCard.querySelector(".btn-dept-delete").click()');
            assert.equal(await evaluate('document.body.classList.contains("gnc-confirm-open")'),true);
            await evaluate('document.querySelector(".gnc-confirm-cancel").click()');
            assert.equal(await evaluate('document.body.classList.contains("gnc-confirm-open")'),false);
            await evaluate('checkCard.querySelector(".btn-dept-archive").scrollIntoView({block:"center"})'); await delay(350);
            await evaluate('document.querySelector("#veDrawer [data-ve-drawer-close]").click()');
            await until(()=>evaluate('document.getElementById("veLoader").hidden'),'Preview reload');
        }
        await visit('?page=updates');
        await evaluate('document.querySelector("#veWorkspaceMore summary").click()');
        await evaluate('document.getElementById("vePostsBtn").click()');
        assert.ok(await evaluate('!document.getElementById("vePop").hidden'));
        assert.ok(await evaluate('document.getElementById("vePop").textContent.includes("Announcements")'));
        console.log('PASS: '+role+' settings open; Hide/Show and Delete visible; deletion confirmation cancels on desktop and mobile.');
    }
    assert.deepEqual(errors,[],'No browser runtime errors');
})().catch(e=>{console.error(e);process.exitCode=1;}).finally(()=>{
    for(const auth of sessions) fixture(['destroy',auth.value]);
    if(socket)socket.close();browser.kill();
});






