// Where to see today's sale and profit, each bill's profit, and the month's profit.
export default {
    name: 'profit-kahan', file: 'BillIQ-profit-kahan-dikhega', start: '/app/sales/invoices',
    title: 'आज की बिक्री और profit कहाँ दिखेगा?', subtitle: 'रोज़ का, हर बिल का और पूरे महीने का',
    intro: 'आज कितनी बिक्री हुई और उसमें कितना मुनाफ़ा हुआ, यह तीन जगह देखा जा सकता है। हर बिल का, आज का, और पूरे महीने का।',
    async scenes({ p, wait, moveTo, scene, base }) {
        await scene('1. Sales Invoices के ऊपर: "Today\'s Sales" आज की बिक्री, "Today\'s Profit" आज का मुनाफ़ा', 'Sales Invoices खोलिए। ऊपर Today\'s Sales में आज की बिक्री दिखती है, और उसके बगल में Today\'s Profit में आज का मुनाफ़ा।',
            async () => { await wait(1200); await moveTo(p.locator('text=Today\'s Profit').first()); await wait(1400); });
        await scene('2. हर बिल के आगे "Profit" कॉलम: उस बिल पर कितना कमाया', 'हर बिल के आगे Profit वाला कॉलम है। उसमें हरे रंग में उस बिल पर हुई कमाई दिखती है।',
            async () => { await moveTo(p.locator('tbody tr').first().locator('td').nth(4)); await wait(1500); });
        await scene('Profit = बिक्री (GST छोड़कर) − माल की खरीद लागत। यह अंदाज़ा (estimate) है', 'ध्यान रहे, यह मुनाफ़ा GST छोड़कर, बिक्री में से माल की खरीद लागत घटाकर निकाला जाता है। इसलिए इसे अंदाज़ा समझिए।', async () => { await wait(800); });
        await scene('3. Home (Dashboard) के "Money" बॉक्स में भी "Today\'s profit" है', 'यही आज का मुनाफ़ा Home पर, यानी Dashboard के Money बॉक्स में भी दिखता है।',
            async () => { await p.goto(base + '/app/dashboard'); await wait(2500); await p.evaluate(() => window.scrollTo(0, document.body.scrollHeight)); await wait(900); });
        await scene('4. पूरे महीने का: Reports → "Profit And Loss"', 'पूरे महीने का मुनाफ़ा देखना हो तो Reports खोलिए, और Profit And Loss चुनिए।',
            async () => { await p.addInitScript(() => { document.addEventListener('DOMContentLoaded', () => { const st = document.createElement('style'); st.textContent = '.alert{display:none!important}'; document.head.append(st); }); }); await p.goto(base + '/app/reports'); await wait(2200); await moveTo(p.locator('button:has-text("Profit And Loss")').first(), { click: true }); await wait(1500); });
        await scene('5. From date में महीने की पहली तारीख़ डालिए, To date में आख़िरी, फिर "Apply"', 'From date में महीने की पहली तारीख़ डालिए, To date में आख़िरी तारीख़, और Apply दबाइए।',
            async () => { const from = p.locator('input[type=date]').first(); await moveTo(from); await from.fill('2026-12-01'); await wait(900); await moveTo(p.locator('button:text-is("Apply")'), { click: true }); await wait(1800); }, { bottom: 24 });
        await scene('नीचे: बिक्री, खर्चे और Net Profit महीने के हिसाब से', 'नीचे पूरे महीने की बिक्री, खर्चे और मुनाफ़ा आ जाता है।', async () => { await p.evaluate(() => window.scrollBy(0, 330)); await wait(2200); }, { bottom: 24 });
    },
    outro: 'आज का: Sales Invoices के ऊपर। हर बिल का: Profit कॉलम। पूरे महीने का: Reports, Profit And Loss। Profit सिर्फ़ मालिक या Admin को दिखता है, बिल बनाने वाले स्टाफ़ को नहीं।',
};
