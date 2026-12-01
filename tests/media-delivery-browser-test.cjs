const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {spawn}=require('node:child_process');
const profile=fs.mkdtempSync(path.join(os.tmpdir(),'gnci-media-browser-'));
const browser=spawn(process.env.CHROME_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless=new','--disable-gpu','--no-first-run','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});
const delay=ms=>new Promise(r=>setTimeout(r,ms));let socket;
async function until(fn,message){for(let end=Date.now()+20000;Date.now()<end;){if(await fn())return;await delay(100);}throw Error(message);}
(async()=>{
    await until(()=>fs.existsSync(path.join(profile,'DevToolsActivePort')),'Chrome unavailable');
    const port=fs.readFileSync(path.join(profile,'DevToolsActivePort'),'utf8').split('\n')[0];
    const tabs=await(await fetch('http://127.0.0.1:'+port+'/json/list')).json();
    socket=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise(r=>socket.addEventListener('open',r,{once:true}));
    let serial=0;const pending=new Map(),videoRequests=[];
    socket.addEventListener('message',event=>{const data=JSON.parse(event.data);if(data.id&&pending.has(data.id)){pending.get(data.id)(data);pending.delete(data.id);}if(data.method==='Network.requestWillBeSent'&&/\.(mp4|webm|mov)(?:$|\?)/i.test(data.params.request.url))videoRequests.push(data.params.request.url);});
    const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++serial;pending.set(id,d=>d.error?reject(Error(JSON.stringify(d.error))):resolve(d.result));socket.send(JSON.stringify({id,method,params}));});
    const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(JSON.stringify(r.exceptionDetails));return r.result.value;};
    await send('Network.enable');await send('Page.enable');
    for(const width of [1440,768,390]){
        await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<500});videoRequests.length=0;
        await send('Page.navigate',{url:'http://localhost:8080/'});
        await until(()=>evaluate(`document.readyState==='complete' && !!document.querySelector('.media-play-control')`),'Video controls missing');
        assert.ok(await evaluate(`[...document.querySelectorAll('.hero-slide:not(.active) video')].every(v=>!v.hasAttribute('src'))`),'Inactive videos load only when selected');
        await evaluate(`(()=>{const slides=[...document.querySelectorAll('.hero-slide')],index=slides.findIndex(s=>s.querySelector('video'));document.querySelectorAll('.hero-dots span')[index]?.click();})()`);
        await until(()=>evaluate(`(()=>{const v=document.querySelector('.hero-slide.active video');return v&&v.muted&&v.playsInline&&!v.paused&&v.currentTime>0;})()`),'Active slide did not autoplay muted at '+width);
        assert.ok(videoRequests.length>0);
        assert.equal(await evaluate(`document.documentElement.scrollWidth<=innerWidth`),true,'Horizontal overflow');

        await evaluate(`window.testVideo=document.querySelector('.hero-slide.active video');document.querySelector('#slide-next')?.click()`);
        assert.equal(await evaluate('testVideo.paused'),true,'Leaving the slide pauses playback');
        await evaluate(`document.querySelector('#slide-prev')?.click()`);
        await until(()=>evaluate('!testVideo.paused'),'Returning to the video resumes autoplay');
        assert.equal(await evaluate(`testVideo.closest('.hero-slide').querySelector('.media-play-control').hidden`),true,'Autoplay hides the playback button');
        console.log(width+'px: muted autoplay, inactive slide pause, and hidden playback button verified.');
    }
    await send('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'}]});
    await send('Page.navigate',{url:'http://localhost:8080/'});
    await until(()=>evaluate(`document.readyState==='complete' && !!document.querySelector('.media-play-control')`),'Reduced-motion page not ready');
    await evaluate(`(()=>{const slides=[...document.querySelectorAll('.hero-slide')],index=slides.findIndex(s=>s.querySelector('video'));document.querySelectorAll('.hero-dots span')[index]?.click();})()`);
    await delay(300);
    assert.equal(await evaluate(`(()=>{const v=document.querySelector('.hero-slide.active video');return v&&v.paused&&!v.hasAttribute('src');})()`),true,'Reduced motion skips autoplay and loading');
    await evaluate(`document.querySelector('.hero-slide.active .media-play-control').click()`);
    await until(()=>evaluate(`(()=>{const v=document.querySelector('.hero-slide.active video');return v&&!v.paused&&v.currentTime>0;})()`),'Manual playback unavailable with reduced motion');
    assert.equal(await evaluate(`document.querySelector('.hero-slide.active .media-play-control').hidden`),false,'Manual playback retains its pause button');
    console.log('Reduced motion preserves manual playback.');
    for(const route of ['/admin/action/page-content-handler.php','/admin/action/program-page-handler.php','/admin/action/payment-guide-handler.php']){
        const r=await fetch('http://localhost:8080'+route,{method:'POST',redirect:'manual',body:new URLSearchParams({action:'save',csrf_token:'invalid'})});assert([301,302,401,403].includes(r.status),'Unauthenticated upload route accepted: '+route);
    }
    assert.equal((await fetch('http://localhost:8080/config/image-originals/uploads/probe.png')).status,403,'Original archive publicly readable');
    console.log('Unauthenticated routes and private originals denied. No content changed.');
})().catch(error=>{console.error(error);process.exitCode=1;}).finally(()=>{socket?.close();browser.kill();});
