// Short #1 (vertical 9:16): "दुकान में उधार का हिसाब याद रखना अब बंद करो!" Customer Master -> To collect -> Unpaid bills -> Receive payment.
const hook = `<style>
@keyframes u{from{opacity:0;transform:translateX(-14px)}to{opacity:1;transform:none}}
@keyframes st{0%{opacity:0;transform:rotate(-9deg) scale(2.6)}60%{opacity:1;transform:rotate(-9deg) scale(.94)}100%{opacity:1;transform:rotate(-9deg) scale(1)}}
.nb{position:absolute;inset:0;background:#f7efd3 repeating-linear-gradient(transparent 0 33px,#9db7d8 33px 34px);font-family:'Kohinoor Devanagari','Noto Sans Devanagari',sans-serif;color:#1d2a4a}
.nb:before{content:'';position:absolute;left:46px;top:0;bottom:0;width:2px;background:#d9534f}
.nb h2{margin:40px 0 4px 64px;font-size:30px}.nb .r{margin-left:64px;font-size:22px;line-height:34px;opacity:0;animation:u .45s forwards;display:flex;justify-content:space-between;padding-right:26px}
.nb .r span:last-child{font-weight:800}.nb .x{position:absolute;left:0;right:0;top:46%;text-align:center;font-size:58px;font-weight:900;color:#c62828;background:rgba(255,255,255,.88);padding:14px 0;border-top:5px solid #c62828;border-bottom:5px solid #c62828;opacity:0;animation:st .5s 1.5s forwards}
.nb .y{position:absolute;left:0;right:0;top:58%;text-align:center;font-size:30px;font-weight:800;opacity:0;animation:u .5s 2.1s forwards}</style>
<div class="nb"><h2>उधार की कॉपी</h2>
<div class="r" style="animation-delay:.1s"><span>राजू जनरल स्टोर</span><span>₹12,400</span></div>
<div class="r" style="animation-delay:.3s"><span>पहाड़ी किराना</span><span>₹9,250</span></div>
<div class="r" style="animation-delay:.5s"><span>गंगा होलसेल</span><span>₹22,900</span></div>
<div class="r" style="animation-delay:.7s"><span>सुनील कपड़ा भंडार</span><span>₹5,100</span></div>
<div class="r" style="animation-delay:.9s"><span>नेगी हार्डवेयर</span><span>₹2,750</span></div>
<div class="x">कॉपी खो गई तो?</div><div class="y">कितना उधार डूबेगा? 😰</div></div>`;
const end = `<style>@keyframes up{from{opacity:0;transform:translateY(20px)}to{opacity:1;transform:none}}@keyframes pu{0%,100%{transform:scale(1)}50%{transform:scale(1.06)}}
.en{position:absolute;inset:0;background:radial-gradient(circle at 50% 35%,#1d4fb8,#08122b);color:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;text-align:center;font-family:'Kohinoor Devanagari','Noto Sans Devanagari',-apple-system,sans-serif}
.en img{width:92px;height:92px;border-radius:22px;animation:up .6s both}.en h1{margin:0;font-size:40px;animation:up .6s .2s both}
.en .b{background:#25d366;color:#fff;font-weight:800;font-size:25px;padding:14px 26px;border-radius:40px;animation:up .6s .45s both,pu 1.2s 1.1s infinite}
.en p{margin:0;font-size:21px;color:#cfe0ff;animation:up .6s .7s both}.en .w{font-size:24px;font-weight:800;color:#ffc400;animation:up .6s .9s both}</style>
<div class="en"><img src="/assets/images/billiq-app-512.png"><h1>Bill IQ</h1><div class="b">Free Demo के लिए WhatsApp करें</div><p>दुकान का हिसाब, हिंदी में</p><div class="w">billiq.co.in</div></div>`;
export default {
    name: 'short-udhaar', file: 'BillIQ-Short-01-udhaar', start: '/app/sales/customers', vertical: true, noBrand: true, rate: 180,
    title: hook, subtitle: '',
    intro: 'ये वाली कॉपी खो जाए, तो कितना उधार डूबेगा?',
    async scenes({ p, wait, moveTo, scene }) {
        await p.addStyleTag({ content: '.aic-fab{display:none!important}' });
        await scene('कॉपी में लिखा, पन्ना पलटा... कितना बाकी?', 'दुकान पर रोज़ उधार चलता है। कॉपी में लिखा, पन्ना पलटा, और बाद में याद नहीं कि कितना बाकी है। अब देखिए Bill IQ में।', async () => { await wait(200); });
        await scene('कुल बाकी रकम: एक नज़र में', 'यहाँ To collect में कुल बाकी रकम दिखती है, और कितने ग्राहक पर उधार है।',
            async () => { await moveTo(p.locator('.bq-card.due')); await p.evaluate(() => document.querySelector('.bq-card.due').classList.add('__hl')); await wait(900); });
        await scene('सिर्फ़ उधार वाले ग्राहक', 'उस पर क्लिक कीजिए, तो सिर्फ़ उधार वाले ग्राहक आएँगे, नाम के साथ रकम।',
            async () => { await p.evaluate(() => document.querySelector('.bq-card.due').classList.remove('__hl')); await p.locator('.bq-card.due').click(); await p.waitForSelector('.bq-chips button.active:has-text("To collect")', { timeout: 8000 }); await wait(500); await p.evaluate(() => window.scrollTo({ top: 330, behavior: 'smooth' })); await wait(900); });
        await scene('बिल-वार हिसाब: "Unpaid bills"', 'किसी एक ग्राहक का Unpaid bills खोलिए: कौन सा बिल, कब का, कितना बाकी।',
            async () => { const card = p.locator('article, tr, li, .bq-row').filter({ hasText: 'गंगा होलसेल' }).first();
                await moveTo(card.locator('button:has-text("More")').first(), { click: true }); await wait(300);
                await moveTo(p.locator('button:text-is("Unpaid bills")').first(), { click: true }); await wait(1000);
                const h = p.locator('h3:has-text("Outstanding invoices")').first(); await moveTo(h); await p.evaluate(() => { const t = [...document.querySelectorAll('h3')].find((x) => /Outstanding invoices/.test(x.textContent)); t?.nextElementSibling?.classList.add('__hl'); }); await wait(1300); });
        await scene('पैसे मिले? "Receive Payment"', 'पैसे मिले तो Receive Payment से चढ़ा दीजिए।',
            async () => { await moveTo(p.locator('.drawer-actions button:has-text("Receive Payment")').first(), { click: true }); await wait(1400); });
    },
    outroTitle: end, outro: '', outroSay: 'अब उधार याद नहीं रखना पड़ेगा। Free Demo के लिए WhatsApp कीजिए, या billiq.co.in पर जाइए।',
};
