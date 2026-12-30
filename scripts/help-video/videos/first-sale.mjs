// Make a sales bill at the counter (POS Billing).
export default {
    name: 'first-sale', file: 'BillIQ-pehla-bill-kaise-banayein', start: '/app/sales/pos',
    title: 'पहला बिल कैसे बनाएँ?', subtitle: 'POS Billing: ग्राहक, item, पेमेंट, Complete Sale',
    intro: 'दुकान पर बिल बनाने का सबसे आसान तरीका है POS Billing। ग्राहक चुनिए, item जोड़िए, पेमेंट का तरीका चुनिए, और Complete Sale दबा दीजिए।',
    async scenes({ p, wait, moveTo, scene, base }) {
        await scene('1. Sales → "POS Billing" खोलिए', 'Sales में POS Billing खोलिए। बिल बनाने का पेज यही है।', async () => { await wait(1800); });
        await scene('2. ग्राहक चुनिए। पुराना ग्राहक नहीं हो तो "Walk-in Customer" ही रहने दीजिए', 'ग्राहक का नाम या मोबाइल लिखकर ग्राहक चुनिए। अगर नाम नहीं चाहिए, तो वॉक-इन कस्टमर ही रहने दीजिए।',
            async () => { await moveTo(p.locator('input[placeholder="Type customer name or mobile"]'), { click: true }).catch(() => {}); await wait(900); await p.keyboard.type('Noida', { delay: 150 }); await wait(1400); const o = p.locator('li, [role=option], button').filter({ hasText: 'Noida Mart' }).first(); if (await o.count()) await moveTo(o, { click: true }); await wait(1200); });
        await scene('3. Item का नाम या बारकोड लिखिए, और उस पर दबाइए', 'नीचे डिब्बे में item का नाम या बारकोड लिखिए, और नतीजे पर दबाइए। चाहें तो बारकोड स्कैनर से भी स्कैन कर सकते हैं।',
            async () => { const sb = p.locator('input[placeholder="Search products or barcode"]'); await sb.evaluate((e) => e.scrollIntoView({ block: 'center' })); await wait(600); await moveTo(sb, { click: true }); await sb.fill('Red'); await wait(1500); await moveTo(p.locator('button:has-text("Red Rice")').first(), { click: true }); await wait(1600); }, { bottom: 90 });
        await scene('4. मात्रा (Qty) बदलनी हो तो + या - दबाइए। भाव भी यहीं बदल सकते हैं', 'मात्रा बदलनी हो तो प्लस या माइनस दबाइए। भाव भी यहीं बदल सकते हैं। यहाँ एक किलो ही रहने देते हैं।',
            async () => { await moveTo(p.locator('button:text-is("+")').first()); await wait(1800); }, { bottom: 90 });
        await scene('5. पेमेंट चुनिए: Cash, UPI, Card, Split, Part Paid या Unpaid', 'अब पेमेंट का तरीका चुनिए। कैश, यू पी आई, कार्ड, या उधार के लिए Unpaid। आधे पैसे मिले हों तो Part Paid।',
            async () => { await moveTo(p.locator('button:text-is("UPI")').first()); await wait(900); await moveTo(p.locator('button:text-is("Cash")').first(), { click: true }); await wait(1500); }, { bottom: 90 });
        await scene('6. "Complete Sale" दबाइए', 'सब सही हो तो नीचे Complete Sale दबाइए।',
            async () => { await moveTo(p.locator('button:has-text("Complete Sale")').first(), { click: true }); await wait(3500); }, { bottom: 90 });
        await scene('बिल बन गया। यहाँ से Print या WhatsApp पर भेज सकते हैं', 'बिल बन गया। यहाँ से प्रिंट निकाल सकते हैं, या व्हाट्सऐप पर भेज सकते हैं।', async () => { await wait(1800); }, { bottom: 90 });
        await scene('7. जाँचिए: बिल "Sales Invoices" में दिखता है', 'अब Sales Invoices खोलिए। नया बिल सबसे ऊपर दिखेगा।',
            async () => { await p.goto(base + '/app/sales/invoices'); await wait(2200); await moveTo(p.locator('tbody tr').first()); await wait(1500); });
        await scene('8. और स्टॉक भी घट गया है', 'और स्टॉक भी अपने आप घट गया। Red Rice का स्टॉक अब अठारह है।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
    },
    outro: 'हर बिल के साथ स्टॉक और हिसाब अपने आप ठीक होते हैं। अलग से कुछ चढ़ाने की ज़रूरत नहीं।',
};
