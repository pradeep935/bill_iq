// Customer returns goods: Sales Returns > New Return > pick invoice > item > Approve Return.
export default {
    name: 'sales-return', file: 'BillIQ-customer-ne-maal-wapas-kiya', start: '/app/inventory/current-stock',
    title: 'ग्राहक ने माल वापस किया', subtitle: 'Sales Return और Credit Note बनाइए',
    intro: 'अगर ग्राहक ने माल वापस कर दिया, तो बिल में छेड़छाड़ मत कीजिए। Sales Return बनाइए। स्टॉक अपने आप वापस बढ़ जाएगा, और ग्राहक का हिसाब भी ठीक हो जाएगा।',
    async scenes({ p, wait, moveTo, scene, base }) {
        const opt = (t) => p.locator('li, [role=option], button, div').filter({ hasText: t }).filter({ has: p.locator('text=Returnable') }).last();
        await scene('1. पहले देखिए: Red Rice का स्टॉक अभी 19 है', 'पहले स्टॉक देख लीजिए। Red Rice का स्टॉक अभी उन्नीस है।',
            async () => { await wait(1200); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1200); });
        await scene('2. Sales → "Sales Returns" → "New Return"', 'अब Sales में Sales Returns खोलिए। New Return वाला पेज यहीं खुला मिलेगा।',
            async () => { await p.goto(base + '/app/sales/returns'); await wait(2000); });
        await scene('3. "Original Invoice" में बिल का नंबर लिखकर बिल चुनिए', 'Original Invoice में उस बिल का नंबर लिखिए जिसका माल लौटा है, और बिल चुन लीजिए।',
            async () => { const i = p.locator("input[placeholder^='Search invoice number']"); await moveTo(i, { click: true }); await p.keyboard.type('INV-2026', { delay: 120 }); await wait(1200); await moveTo(p.locator('text=INV-2026-00001').first(), { click: true }); await wait(1800); });
        await scene('4. नीचे वो item चुनिए जो वापस आया (Red Rice)', 'अब नीचे से वो item चुनिए जो वापस आया है। यहाँ Red Rice।',
            async () => { const s = p.locator('input[placeholder^="Search / scan invoice product"]'); await moveTo(s, { click: true }); await wait(900); await moveTo(p.locator('text=Red Rice').first(), { click: true }); await wait(1800); }, { bottom: 24 });
        await scene('5. वजह चुनिए, जैसे Damaged', 'ऊपर वजह चुनिए, जैसे Damaged यानी टूटा या ख़राब।',
            async () => { const r = p.locator('select').filter({ hasText: 'Select reason' }).first(); await moveTo(r); await r.selectOption({ label: 'Damaged' }); await wait(1500); });
        await scene('6. Settlement चुनिए: बिल में घटाना है, कैश लौटाना है, या ग्राहक का क्रेडिट', 'Settlement में चुनिए कि पैसे का क्या करना है। बिल का बकाया घटाना है, कैश या यू पी आई से लौटाना है, या ग्राहक के खाते में क्रेडिट रखना है।',
            async () => { await moveTo(p.locator('button:text-is("Cash")').first()); await wait(1400); await moveTo(p.locator('button:has-text("Adjust Invoice Balance")').first(), { click: true }); await wait(1200); }, { bottom: 90 });
        await scene('7. "Approve Return" दबाइए', 'सब ठीक हो तो Approve Return दबाइए।',
            async () => { await moveTo(p.locator('button.return-approve'), { click: true }); await wait(3000); }, { bottom: 90 });
        await scene('बन गया: Credit Note का "Print Credit Note" बटन यहीं है', 'Return बन गया। ग्राहक को देने के लिए Print Credit Note दबाकर क्रेडिट नोट निकाल सकते हैं।', async () => { await wait(1500); });
        await scene('8. स्टॉक फिर देखिए: Red Rice अब 20 है', 'अब स्टॉक फिर देखिए। Red Rice का स्टॉक एक बढ़कर बीस हो गया।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
    },
    outro: 'पुराना बिल जैसा था वैसा ही रहता है। वापसी अलग से Return के रूप में दर्ज होती है। इसलिए हिसाब और स्टॉक दोनों साफ़ रहते हैं।',
};
