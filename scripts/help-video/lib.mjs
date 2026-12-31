// Makes one help video: logo intro, title card, the scenes you describe (screen + Hindi voice + captions), closing card.
// Needs: the app running (BASE), a login (USER/PASS), `say` (macOS Hindi voice "Lekha"), ffmpeg, Chrome.
// Usage:  BASE=http://127.0.0.1:8777 node scripts/help-video/run.mjs <video-name>
import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

export async function makeVideo(spec, { base, user, pass, outDir }) {
    const work = join(tmpdir(), `billiq-video-${spec.name}`);
    rmSync(work, { recursive: true, force: true }); mkdirSync(work, { recursive: true }); mkdirSync(outDir, { recursive: true });
    const browser = await chromium.launch({ channel: 'chrome' });
    const V = !!spec.vertical; const VW = V ? 405 : 1280, VH = V ? 720 : 720; // vertical (Shorts): a phone-shaped window recorded at 1080x1920
    const login = await browser.newContext({ viewport: { width: VW, height: VH }, serviceWorkers: 'block' });
    const lp = await login.newPage();
    await lp.goto(base + '/login'); await lp.waitForSelector('input[name=username]', { state: 'attached' });
    await Promise.all([lp.waitForURL(/\/app/), lp.evaluate(([u, w]) => { const f = document.querySelector('input[name=username]').form; f.querySelector('input[name=username]').value = u; f.querySelector('input[name=password]').value = w; f.querySelector('input[name=app_mode]').value = '1'; f.submit(); }, [user, pass])]);
    const state = await login.storageState(); await login.close();
    const ctx = await browser.newContext({ viewport: { width: VW, height: VH }, serviceWorkers: 'block', storageState: state, recordVideo: { dir: work, size: { width: VW, height: VH } } });
await ctx.addInitScript((v) => { window.__V = v; }, V);
await ctx.addInitScript(()=>{
  const boot=()=>{
    if(document.getElementById('__cap')) return;
    const st=document.createElement('style'); st.textContent=`
    #__cap{position:fixed;left:50%;transform:translateX(-50%);max-width:1020px;z-index:2147483647;padding:14px 26px;color:#fff;background:rgba(15,23,42,.93);border-radius:14px;font:700 26px/1.45 -apple-system,'Noto Sans Devanagari','Kohinoor Devanagari',sans-serif;text-align:center;box-shadow:0 10px 30px rgba(0,0,0,.35);display:none}
    #__card{position:fixed;inset:0;z-index:2147483646;display:none;place-items:center;align-content:center;gap:18px;background:linear-gradient(135deg,#173b77,#2457d6);color:#fff;text-align:center;padding:60px;font-family:-apple-system,'Noto Sans Devanagari','Kohinoor Devanagari',sans-serif}
    #__card h1{margin:0;font-size:54px;line-height:1.3}#__card p{margin:0;font-size:28px;line-height:1.6;color:#dbe6ff;max-width:980px}
    #__cur{position:fixed;z-index:2147483647;width:22px;height:22px;margin:-4px 0 0 -4px;border-radius:50%;background:rgba(255,196,0,.9);border:3px solid #fff;box-shadow:0 2px 8px rgba(0,0,0,.4);pointer-events:none;transition:transform .08s}
    .__rip{position:fixed;z-index:2147483647;width:20px;height:20px;margin:-10px 0 0 -10px;border-radius:50%;border:4px solid #ffb400;pointer-events:none;animation:__r .6s ease-out forwards}
    @keyframes __r{to{transform:scale(3.4);opacity:0}}
    #__brand{position:fixed;inset:0;z-index:2147483646;display:none;place-items:center;align-content:center;gap:14px;background:radial-gradient(circle at 50% 40%,#16305f,#08122b);color:#fff;font-family:-apple-system,'Noto Sans Devanagari',sans-serif;text-align:center}
    #__brand img{width:150px;height:150px;border-radius:34px;box-shadow:0 20px 60px rgba(36,87,214,.6);animation:__pop .9s cubic-bezier(.2,1.4,.4,1) both}
    #__brand h1{margin:6px 0 0;font-size:64px;letter-spacing:1px;animation:__up .8s .35s both}#__brand p{margin:0;font-size:24px;color:#9fb6e8;letter-spacing:2px;animation:__up .8s .6s both}
    @keyframes __pop{from{transform:scale(.3);opacity:0}to{transform:scale(1);opacity:1}}@keyframes __up{from{transform:translateY(16px);opacity:0}to{transform:none;opacity:1}}
    .__hl{outline:4px solid #ffb400!important;outline-offset:3px;border-radius:8px}`;
    document.documentElement.append(st);
    if(window.__V){ const sv=document.createElement('style'); sv.textContent=`#__cap{max-width:350px!important;font-size:19px!important;line-height:1.35!important;padding:10px 16px!important;left:50%!important;transform:translateX(-50%)!important;bottom:104px!important;background:rgba(8,18,43,.92)!important;border:2px solid #ffc400;border-radius:16px!important}#__card{padding:0;background:none}#__card h1{font-size:30px}#__card p{font-size:18px;max-width:340px}#__brand img{width:96px;height:96px}#__brand h1{font-size:38px}#__brand p{font-size:13px}#__cur{width:16px;height:16px}.__hl{transform:scale(1.06);transition:transform .25s;box-shadow:0 0 0 4px #ffb400,0 8px 24px rgba(0,0,0,.25)!important;outline:none!important;position:relative;z-index:5}`; document.documentElement.append(sv); }
    for (const [id] of [['__cap'],['__card'],['__brand'],['__cur']]) { const d=document.createElement('div'); d.id=id; document.documentElement.append(d); }
    document.addEventListener('mousemove',(e)=>{const c=document.getElementById('__cur'); if(c){c.style.left=e.clientX+'px'; c.style.top=e.clientY+'px';}},true);
    document.addEventListener('mousedown',(e)=>{const r=document.createElement('div'); r.className='__rip'; r.style.left=e.clientX+'px'; r.style.top=e.clientY+'px'; document.documentElement.append(r); setTimeout(()=>r.remove(),700);},true);
  };
  window.__ui={
    cap(text,bottom=28,left=false){boot(); const c=document.getElementById('__cap'); if(!text){c.style.display='none';return;} c.textContent=text; c.style.bottom=bottom+'px'; c.style.display='block'; if(left){c.style.left='200px';c.style.transform='none';c.style.maxWidth='660px';c.style.fontSize='22px';}else{c.style.left='50%';c.style.transform='translateX(-50%)';c.style.maxWidth='1020px';c.style.fontSize='26px';}},
    card(title,line){boot(); const c=document.getElementById('__card'); if(!title){c.style.display='none';return;} if(title.startsWith('<')){c.innerHTML=title; c.style.display='block'; return;} c.innerHTML=`<h1>${title}</h1><p>${line||''}</p>`; c.style.display='grid';},
    brand(on){boot(); const c=document.getElementById('__brand'); if(!on){c.style.display='none';c.innerHTML='';return;} c.innerHTML='<img src="/assets/images/billiq-app-512.png" alt=""><h1>Bill IQ</h1><p>BILLING + ACCOUNTING</p>'; c.style.display='grid';},
    hl(sel,on=true){document.querySelectorAll(sel).forEach(e=>e.classList.toggle('__hl',on));},
  };
  document.addEventListener('DOMContentLoaded',boot);
});

    const p = await ctx.newPage();
    const t0 = Date.now(); const clips = []; let n = 0;
    const wait = (ms) => p.waitForTimeout(ms);
    const talk = (text) => { n += 1; const f = join(work, `n${n}.aiff`); execFileSync('say', ['-v', 'Lekha', '-r', String(spec.rate || 150), '-o', f, text]);
        const dur = parseFloat(execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', f]).toString());
        clips.push({ f, at: Date.now() - t0 }); return new Promise((r) => setTimeout(r, dur * 1000 + (V ? 250 : 600))); };
    const cap = (text, bottom, left) => p.evaluate(([t, b, l]) => window.__ui.cap(t, b, l), [text, bottom, left]);
    const card = (t, l) => p.evaluate(([x, y]) => window.__ui.card(x, y), [t, l]);
    const hl = (sel, on = true) => p.evaluate(([s, o]) => window.__ui.hl(s, o), [sel, on]);
    const moveTo = async (loc, { click = false } = {}) => { try { await loc.scrollIntoViewIfNeeded({ timeout: 8000 }); } catch (e) { console.error('moveTo failed for', String(loc)); await p.screenshot({ path: process.env.FAILSHOT || '/tmp/fail.png' }).catch(() => {}); throw e; } const bx = await loc.boundingBox(); await p.mouse.move(bx.x + bx.width / 2, bx.y + bx.height / 2, { steps: V ? 14 : 28 }); await wait(V ? 250 : 450); if (click) { await p.mouse.down(); await wait(80); await p.mouse.up(); await wait(V ? 350 : 600); } };
    // One scene: the voice says `say`, the caption shows `text`, and `act` does the clicking while the voice speaks.
    const scene = async (text, say, act, { bottom = 28, left = false } = {}) => { await cap(text, bottom, left); const s = talk(say); if (act) await act(); await s; };
    const H = { p, wait, talk, cap, card, hl, moveTo, scene, base };

    await p.goto(base + (spec.start || '/app/dashboard')); await wait(1500);
    if (!spec.noBrand) { await p.evaluate(() => window.__ui.brand(true)); await wait(2800); await p.evaluate(() => window.__ui.brand(false)); }
    await card(spec.title, spec.subtitle); await talk(spec.intro); await card('');
    await spec.scenes(H);
    await cap('');
    await card(spec.outroTitle || 'याद रखिए', spec.outro); await talk(spec.outroSay || spec.outro);
    await ctx.close(); await browser.close();
    const webm = readdirSync(work).find((x) => x.endsWith('.webm')); renameSync(join(work, webm), join(work, 'screen.webm'));
    const args = ['-y', '-loglevel', 'error', '-i', join(work, 'screen.webm')]; clips.forEach((c) => args.push('-i', c.f));
    const fl = clips.map((c, i) => `[${i + 1}:a]adelay=${c.at}|${c.at},volume=1.6[a${i}];`).join('') + clips.map((_, i) => `[a${i}]`).join('') + `amix=inputs=${clips.length}:normalize=0:dropout_transition=0[aout]`;
    const out = join(outDir, `${spec.file || spec.name}.mp4`);
    execFileSync('ffmpeg', [...args, '-filter_complex', fl, ...(V ? ['-vf', 'scale=1080:1920:flags=lanczos,unsharp=5:5:0.9'] : []), '-map', '0:v', '-map', '[aout]', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-crf', '22', '-c:a', 'aac', '-b:a', '128k', '-shortest', out]);
    return out;
}
