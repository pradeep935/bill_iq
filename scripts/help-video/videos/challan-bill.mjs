// Goods sent before the bill: delivery challan, then "Create Bill" later.
export default {
    name: 'challan-bill', file: 'BillIQ-pehle-maal-bhejna-bill-baad-me', start: '/app/inventory/current-stock',
    title: 'पहले माल भेजना, बिल बाद में', subtitle: 'Delivery Challan बनाइए, फिर "Create Bill" से बिल',
    intro: 'कई बार माल पहले भेज देते हैं और बिल बाद में बनाते हैं। इसके लिए पहले Delivery Challan बनाइए। माल का स्टॉक तभी घट जाएगा, और बिल बाद में एक क्लिक से बन जाएगा।',
    async scenes({ p, wait, moveTo, scene, base }) {
        await scene('1. पहले देखिए: Red Rice का स्टॉक अभी 19 है', 'सबसे पहले Current Stock में देख लीजिए। Red Rice का स्टॉक अभी उन्नीस है।',
            async () => { await wait(1200); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1200); });
        await scene('2. Sales → "Sales Orders & Challans" → "Challans" → "+ New Delivery Challan"', 'अब Sales में Sales Orders and Challans खोलिए। Challans दबाइए, और New Delivery Challan।',
            async () => { await p.goto(base + '/app/sales/orders'); await wait(1800); await moveTo(p.locator('button:has-text("Challans")').first(), { click: true }); await wait(1200); await moveTo(p.locator('button:has-text("New Delivery Challan")').first(), { click: true }); await wait(1200); });
        await scene('3. पार्टी चुनिए, item चुनिए, quantity 5 लिखिए', 'पार्टी चुनिए, फिर item चुनिए और quantity पाँच लिखिए। गोदाम अपने आप भर जाता है।',
            async () => {
                await moveTo(p.locator('.dc-top .dc-search input'), { click: true }); await wait(700); await moveTo(p.locator('.search-select-option, [role=option], li').filter({ hasText: 'Noida Mart' }).first(), { click: true }); await wait(800);
                await moveTo(p.locator('.dc-line .search-select-control').first(), { click: true }); await wait(700); await moveTo(p.locator('.search-select-option, [role=option], li').filter({ hasText: 'Red Rice' }).first(), { click: true }); await wait(800);
                const q = p.locator('.dc-line input[type=number]').first(); await moveTo(q, { click: true }); await q.fill('5'); await wait(1200);
            }, { bottom: 24 });
        await scene('4. "Save & Reduce Stock" दबाइए', 'अब Save and Reduce Stock दबाइए। माल गया, तो स्टॉक उसी समय घट जाएगा।',
            async () => { await moveTo(p.locator('button:has-text("Save & Reduce Stock")'), { click: true }); await wait(2600); });
        await scene('Challan बन गया। "Print" से माल के साथ भेजिए', 'Challan बन गया। इसका Print निकालकर माल के साथ भेज दीजिए।', async () => { await wait(1500); });
        await scene('5. स्टॉक देखिए: अब 14 है, यानी 5 घट गया', 'अब फिर से स्टॉक देखिए। उन्नीस में से पाँच घटकर चौदह रह गया।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
        await scene('6. जब बिल बनाना हो: Challans में उसी challan पर "Create Bill"', 'जब बिल बनाना हो, तो Challans में उसी challan की लाइन में Create Bill दबाइए।',
            async () => { await p.goto(base + '/app/sales/orders'); await wait(1800); await p.locator('button:has-text("Challans")').first().click(); await wait(1500); await moveTo(p.locator('tbody button:has-text("Create Bill")').first(), { click: true }); await wait(3000); });
        await scene('बिल का ड्राफ़्ट खुला। हर item का rate देख लीजिए', 'बिल का ड्राफ्ट खुल गया है। हर item का rate देख लीजिए। जिस item का भाव भरा नहीं है, वहाँ शून्य दिखेगा।', async () => { await wait(1500); }, { bottom: 24, left: true });
        await scene('7. Cash या Credit चुनकर "Confirm & Post" दबाइए', 'Cash या Credit चुनिए, और Confirm and Post दबाइए।',
            async () => { await moveTo(p.locator('button:has-text("Confirm & Post")').first(), { click: true }); await wait(3000); }, { bottom: 24, left: true });
        await scene('8. स्टॉक फिर देखिए: अब भी 14 है। दूसरी बार नहीं घटा', 'स्टॉक फिर देखिए। अब भी चौदह है। बिल बनने पर माल दोबारा नहीं घटता, क्योंकि वो challan पर ही घट चुका था।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
        await scene('9. Challans में उस challan पर अब "Billed" लिखा है', 'अब Challans में देखिए। उस challan के आगे Billed लिखा आ गया है, यानी इसका बिल बन चुका है।',
            async () => { await p.goto(base + '/app/sales/orders'); await wait(1800); await p.locator('button:has-text("Challans")').first().click(); await wait(1500); await moveTo(p.locator('tbody tr').first().locator('td').last()); await wait(1500); });
    },
    outro: 'Challan पर माल घटता है, बिल पर नहीं। इसलिए एक ही माल का स्टॉक दो बार नहीं घटता। बिल बनने के बाद challan पर "Billed" लिखा दिखेगा।',
};
