// Return goods to a supplier: Purchase Returns > New Return > pick the bill > Confirm & Post.
export default {
    name: 'purchase-return', file: 'BillIQ-supplier-ko-maal-wapas', start: '/app/inventory/current-stock',
    title: 'सप्लायर को माल वापस करना', subtitle: 'Purchase Return बनाइए, स्टॉक और हिसाब ठीक हो जाएगा',
    intro: 'अगर सप्लायर से आया माल ख़राब निकला या ज़्यादा आ गया, तो उसे वापस भेजने के लिए Purchase Return बनाइए। इससे स्टॉक भी घटेगा और सप्लायर का हिसाब भी ठीक होगा।',
    async scenes({ p, wait, moveTo, scene, base }) {
        await scene('1. पहले देखिए: Red Rice का स्टॉक अभी 19 है', 'पहले स्टॉक देख लीजिए। Red Rice का स्टॉक अभी उन्नीस है।',
            async () => { await wait(1200); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1200); });
        await scene('2. Purchase → "Purchase Returns" → "New Return"', 'अब Purchase में Purchase Returns खोलिए और New Return दबाइए।',
            async () => { await p.goto(base + '/app/purchase/returns'); await wait(1800); await moveTo(p.locator('button:has-text("New Return")').first(), { click: true }); await wait(1500); });
        await scene('3. ऊपर बिल का नंबर लिखकर वो खरीद का बिल चुनिए', 'ऊपर वाले डिब्बे में उस खरीद के बिल का नंबर लिखिए, और बिल चुन लीजिए। सप्लायर और गोदाम अपने आप भर जाएंगे।',
            async () => { await p.addStyleTag({ content: '.search-results{z-index:40!important}' }); const i = p.locator('input[placeholder="Search approved purchase voucher"]'); await moveTo(i, { click: true }); await p.keyboard.type('PUR-2026', { delay: 130 }); await wait(1800); await moveTo(p.locator('.search-results button').first(), { click: true }); await wait(2000); });
        await scene('4. जितना माल वापस जा रहा है, "Return Qty" में वही लिखिए (3)', 'अब Return Qty में लिखिए कि कितना माल वापस जा रहा है। यहाँ तीन।',
            async () => { const q = p.locator('.drawer-panel table input[type=number]').first(); await moveTo(q, { click: true }); await q.fill('3'); await wait(1500); }, { bottom: 24 });
        await scene('5. Settlement चुनिए, और वजह लिखिए', 'Settlement में चुनिए कि सप्लायर क्रेडिट देगा या पैसे वापस करेगा। वजह में लिख दीजिए, जैसे माल ख़राब था।',
            async () => { const r = p.locator('input[placeholder="Reason"]'); await moveTo(r, { click: true }); await p.keyboard.type('माल खराब था', { delay: 120 }); await wait(1200); }, { bottom: 24 });
        await scene('6. "Confirm & Post" दबाइए', 'सब सही हो तो Confirm and Post दबाइए।',
            async () => { await moveTo(p.locator('button:has-text("Confirm & Post")'), { click: true }); await wait(3000); }, { bottom: 90 });
        await scene('Return बन गया और सूची में "Posted" दिख रहा है', 'Return बन गया। सूची में इसका नाम और Posted लिखा दिख रहा है।', async () => { await wait(1500); });
        await scene('7. स्टॉक फिर देखिए: Red Rice अब 16 है', 'अब स्टॉक फिर देखिए। उन्नीस में से तीन कम होकर सोलह रह गया।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
    },
    outro: 'Return के बाद स्टॉक घटता है और सप्लायर का बकाया भी कम हो जाता है। पुराना खरीद का बिल वैसा ही रहता है।',
};
