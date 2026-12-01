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
        for (const width of [1914,390]) {
            await send('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<500});
            await evaluate('document.getElementById("veSettingsBtn").click()');
            assert.equal(await evaluate('document.getElementById("veDrawer").hidden'),false);
            assert.ok(await evaluate('document.querySelectorAll("#veDrawer .dept-media-card").length>0'));
            await evaluate(`(()=>{const c=[...document.querySelectorAll('#veDrawer .dept-media-card')].find(c=>c.textContent.includes('Criminology'))||document.querySelector('#veDrawer .dept-media-card');window.checkCard=c;c.open=true;c.querySelector('[data-tab="more"]').click();})()`);
            assert.deepEqual(await evaluate('[...checkCard.querySelectorAll(".dept-tab")].map(t=>t.dataset.label)'),['Colors','Hide or Delete']);
            assert.equal(await evaluate('checkCard.querySelectorAll("textarea,input[type=file],.details-name-input,.details-office-input,.details-facebook-input").length'),0);
            await evaluate('checkCard.querySelector("[data-tab=text]").click()');
            const original=await evaluate('checkCard.querySelector(".details-theme-input").value');
            await evaluate('checkCard.querySelectorAll("[data-color]")[5].click()');
            assert.equal(await evaluate('checkCard.querySelector(".details-theme-input").value'),'#5B3A8C');
            assert.equal(await evaluate('checkCard.querySelector(".dpv-card").style.getPropertyValue("--accent")'),'#5B3A8C');
            await evaluate('checkCard.querySelector(".btn-details-reset").click()');
            assert.equal(await evaluate('checkCard.querySelector(".details-theme-input").value'),original);
            await evaluate('checkCard.querySelector(".btn-theme-clear").click()');
            assert.equal(await evaluate('checkCard.querySelector(".details-theme-input").value'),'');
            await evaluate('checkCard.querySelector(".btn-details-reset").click();checkCard.querySelector(".details-theme-picker").value="#123456";checkCard.querySelector(".details-theme-picker").dispatchEvent(new Event("input",{bubbles:true}))');
            assert.equal(await evaluate('checkCard.querySelector(".details-theme-input").value'),'#123456');
            await evaluate(`(()=>{window.checkFetch=window.fetch;window.checkPayload=null;window.fetch=async(url,options)=>{if(String(url).includes('page-content-handler')){window.checkPayload=Object.fromEntries(options.body.entries());return {json:async()=>({success:true,department:{...JSON.parse(checkCard.dataset.current),theme_color:checkPayload.theme_color}})};}return checkFetch(url,options);};checkCard.querySelector('.btn-details-save').removeAttribute('data-content-publish');})()`);
            await send('Runtime.evaluate',{expression:'getEventListeners(checkCard.querySelector(".btn-details-save")).click[0].listener.call(checkCard.querySelector(".btn-details-save"))',includeCommandLineAPI:true});
            await until(()=>evaluate('!!window.checkPayload'),'Mock color save received');
            assert.ok(await evaluate(`['dept_name','description','about_text','hero_text','facebook_url','office_label'].every(k=>checkPayload[k]===(JSON.parse(checkCard.dataset.current)[k]||''))`),'Color save preserves department text');
            await evaluate('window.fetch=window.checkFetch');
            assert.equal(await evaluate('checkCard.querySelector(".btn-details-save").disabled'),true);
            await evaluate('checkCard.querySelector(".dept-swatches").scrollIntoView({block:"center"})');await delay(350);
            fs.writeFileSync(path.join(__dirname,'department-colors-'+role.replaceAll(' ','-')+'-'+width+'.png'),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'));
            await evaluate('checkCard.querySelector("[data-tab=more]").click()');
            assert.ok(await evaluate('checkCard.querySelector(".btn-dept-archive").getClientRects().length>0'));
            assert.ok(await evaluate('checkCard.querySelector(".btn-dept-delete").getClientRects().length>0'));
            await evaluate('checkCard.querySelector(".btn-dept-delete").click()');
            assert.equal(await evaluate('document.body.classList.contains("gnc-confirm-open")'),true);
            await evaluate('document.querySelector(".gnc-confirm-cancel").click()');
            assert.equal(await evaluate('document.body.classList.contains("gnc-confirm-open")'),false);
            await evaluate('checkCard.querySelector(".btn-dept-archive").scrollIntoView({block:"center"})'); await delay(350);
            fs.writeFileSync(path.join(__dirname,'department-settings-'+role.replaceAll(' ','-')+'-'+width+'.png'),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'));
            await evaluate('document.querySelector("#veDrawer [data-ve-drawer-close]").click()');
            await until(()=>evaluate('document.getElementById("veLoader").hidden'),'Preview reload');
        }
        console.log('PASS: '+role+' settings open; Hide/Show and Delete visible; deletion confirmation cancels on desktop and mobile.');
    }
    assert.deepEqual(errors,[],'No browser runtime errors');
})().catch(e=>{console.error(e);process.exitCode=1;}).finally(()=>{
    for(const auth of sessions) fixture(['destroy',auth.value]);
    if(socket)socket.close();browser.kill();
});




