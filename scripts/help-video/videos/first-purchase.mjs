// Enter a supplier's purchase bill: Purchases > New Purchase > Confirm & Post.
export default {
    name: 'first-purchase', file: 'BillIQ-kharid-ka-bill-kaise-chadhayein', start: '/app/inventory/current-stock',
    title: 'खरीद का बिल कैसे चढ़ाएँ?', subtitle: 'सप्लायर का बिल: stock बढ़ता है, पैसे देना बाकी दिखता है',
    intro: 'सप्लायर से माल आया और उसका बिल मिला, तो उसे Purchases में चढ़ाइए। इससे स्टॉक बढ़ जाता है, और सप्लायर को कितने पैसे देने हैं, वो भी दर्ज हो जाता है।',
    async scenes({ p, wait, moveTo, scene, base }) {
        await scene('1. पहले देखिए: Red Rice का स्टॉक अभी 19 है', 'पहले स्टॉक देख लीजिए। Red Rice का स्टॉक अभी उन्नीस है।',
            async () => { await wait(1200); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1200); });
        await scene('2. Purchase → "Purchases" → "New Purchase"', 'अब Purchase में Purchases खोलिए और New Purchase दबाइए।',
            async () => { await p.goto(base + '/app/purchases'); await wait(2000); await moveTo(p.locator('button:text-is("New Purchase")').first(), { click: true }); await wait(1500); });
        await scene('3. सप्लायर चुनिए और उसके बिल का नंबर लिखिए', 'सप्लायर का नाम लिखकर उसे चुनिए, और सप्लायर के कागज़ी बिल का नंबर लिखिए। तारीख़ भी बिल के हिसाब से रखिए।',
            async () => { const sp = p.locator('input[placeholder="Type supplier name"]'); await moveTo(sp, { click: true }); await sp.pressSequentially('Ashu', { delay: 150 }); await wait(900); await moveTo(p.locator('.search-select-option').first(), { click: true }); await wait(900);
                const n = p.locator('input[placeholder^="Bill number on supplier"]'); await moveTo(n, { click: true }); await n.pressSequentially('B-501', { delay: 150 }); await wait(1000); });
        await scene('4. Item का नाम लिखकर Enter दबाइए', 'नीचे item का नाम लिखिए और Enter दबाइए। चाहें तो बारकोड भी स्कैन कर सकते हैं।',
            async () => { const it = p.locator('input[placeholder^="Type item name or scan barcode"]'); await moveTo(it, { click: true }); await it.pressSequentially('Red Rice', { delay: 140 }); await wait(900); await p.keyboard.press('Enter'); await wait(1500); }, { bottom: 24 });
        await scene('5. Quantity और Rate वही भरिए जो सप्लायर के बिल पर है', 'अब quantity और rate वही भरिए जो सप्लायर के बिल पर लिखा है। यहाँ बीस किलो, अस्सी रुपये के भाव से। ऊपर Rate के पास चुनिए कि बिल में टैक्स जुड़ा है या नहीं।',
            async () => { const q = p.locator('input[aria-label="Quantity"]'); await moveTo(q, { click: true }); await q.fill('20'); await wait(600); const r = p.locator('input[aria-label="Purchase rate"]'); await moveTo(r, { click: true }); await r.fill('80'); await wait(1500); }, { bottom: 24 });
        await scene('6. कुल रकम सप्लायर के कागज़ी बिल से मिलाइए', 'नीचे कुल रकम देखिए, और सप्लायर के कागज़ी बिल से मिला लीजिए। भाड़ा या दूसरा ख़र्चा हो तो Transport वाले डिब्बे में लिखिए।',
            async () => { await moveTo(p.locator('text=Grand total').first()); await wait(1800); }, { bottom: 24 });
        await scene('7. पेमेंट चुनिए, और "Confirm & Post" दबाइए', 'पेमेंट चुनिए। अभी पैसे नहीं दिए तो Unpaid रहने दीजिए। फिर Confirm and Post दबाइए।',
            async () => { await wait(600); await moveTo(p.locator('button:has-text("Confirm & Post")').first(), { click: true }); await wait(3500); }, { bottom: 90 });
        await scene('8. "To Pay" में सप्लायर के देने वाले पैसे बढ़ गए हैं', 'ऊपर To Pay में अब ये रकम भी जुड़ गई है। यही सप्लायर को देना बाकी है।',
            async () => { await moveTo(p.locator('button:has-text("To Pay")').first()); await wait(1800); });
        await scene('9. स्टॉक भी बढ़ गया: Red Rice अब 39', 'स्टॉक भी बढ़ गया। उन्नीस में बीस जुड़कर उनतालीस हो गए।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
    },
    outro: 'खरीद का बिल चढ़ाते ही स्टॉक बढ़ता है, और सप्लायर का बकाया दर्ज होता है। बाद में पैसे देने के लिए Purchases में उस बिल की लाइन में Pay दबाइए।',
};
