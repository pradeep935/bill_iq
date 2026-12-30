// Quote first, bill later: Proforma Invoice > Save > Make Bill > Confirm & Post.
export default {
    name: 'proforma-bill', file: 'BillIQ-pehle-rate-phir-bill-proforma', start: '/app/inventory/current-stock',
    title: 'पहले भाव बताना, बाद में बिल', subtitle: 'Proforma Invoice बनाइए, ग्राहक हाँ कहे तो "Make Bill"',
    intro: 'ग्राहक ने पूछा कि इतने माल का भाव क्या होगा। तो पहले Proforma Invoice बनाइए। इससे स्टॉक या हिसाब में कुछ नहीं बदलता। ग्राहक हाँ कहे, तो एक क्लिक में असली बिल बन जाता है।',
    async scenes({ p, wait, moveTo, scene, base }) {
        await scene('1. पहले देखिए: Red Rice का स्टॉक अभी 19 है', 'पहले स्टॉक देख लीजिए। Red Rice का स्टॉक अभी उन्नीस है।',
            async () => { await wait(1200); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1200); });
        await scene('2. Sales → "Proforma Invoices" → "+ New Proforma Invoice"', 'अब Sales में Proforma Invoices खोलिए और New Proforma Invoice दबाइए।',
            async () => { await p.goto(base + '/app/sales/proforma'); await wait(2000); await moveTo(p.locator('button:has-text("New Proforma Invoice")').first(), { click: true }); await wait(1500); });
        await scene('3. ग्राहक चुनिए', 'पहले ग्राहक का नाम या मोबाइल लिखकर ग्राहक चुनिए।',
            async () => { const c = p.locator('input[placeholder="Type customer name or mobile"]'); await moveTo(c, { click: true }); await c.pressSequentially('Noida', { delay: 140 }); await wait(1200); await moveTo(p.getByText('Noida Mart', { exact: true }).first(), { click: true }); await wait(1200); }, { bottom: 24 });
        await scene('4. Item चुनिए और quantity लिखिए (6)', 'अब item का नाम लिखकर उसे चुनिए, और quantity लिखिए। यहाँ छह किलो।',
            async () => { const i = p.locator('input[placeholder="Scan barcode or search product"]').first(); await moveTo(i, { click: true }); await i.pressSequentially('Red', { delay: 140 }); await wait(1200); await moveTo(p.locator('text="Red Rice"').first(), { click: true }); await wait(1200);
                const q = p.locator('label:has-text("Qty") input, input[aria-label^="Qty"]').first(); await moveTo(q, { click: true }); await q.fill('6'); await wait(1200); }, { bottom: 24 });
        await scene('5. "Item detail" में साइज़ या packing लिख सकते हैं, जो प्रिंट में नाम के नीचे आएगी', 'चाहें तो Item detail में साइज़ या पैकिंग लिख दीजिए। वो प्रिंट में item के नाम के नीचे छपेगी।',
            async () => { const d = p.locator('input[placeholder^="Example"]').first(); await moveTo(d, { click: true }); await d.pressSequentially('500GM packet', { delay: 120 }); await wait(1200); }, { bottom: 24 });
        await scene('6. "Save & Print" या "Save" दबाइए', 'अब Save दबाइए। चाहें तो Save and Print से सीधे प्रिंट निकालिए, या व्हाट्सऐप पर भेज दीजिए।',
            async () => { await moveTo(p.locator('button:text-is("Save")').last(), { click: true }); await wait(2800); }, { bottom: 90 });
        await scene('Proforma बन गया। इससे स्टॉक या हिसाब में कुछ नहीं बदला', 'Proforma बन गया। ध्यान रहे, इससे स्टॉक या हिसाब में कुछ नहीं बदला।', async () => { await wait(1500); });
        await scene('7. ग्राहक हाँ कहे, तो उसी proforma की लाइन में "Make Bill"', 'जब ग्राहक हाँ कह दे, तो उसी proforma की लाइन में Make Bill दबाइए। ये एक बार पूछेगा, तो OK दबा दीजिए।',
            async () => { p.once('dialog', (d) => d.accept()); await moveTo(p.locator('tbody button:has-text("Make Bill")').first(), { click: true }); await wait(3500); });
        await scene('बिल का ड्राफ़्ट खुला: वही items और वही Item detail', 'बिल का ड्राफ्ट खुल गया। वही items और वही Item detail आ गए हैं। एक बार देख लीजिए।', async () => { await wait(1500); }, { bottom: 24, left: true });
        await scene('8. "Confirm & Post" दबाइए। स्टॉक अब घटेगा', 'अब Confirm and Post दबाइए। असली बिल अब बना है, इसलिए स्टॉक भी अब घटेगा।',
            async () => { await moveTo(p.locator('button:has-text("Confirm & Post")').first(), { click: true }); await wait(3000); }, { bottom: 24, left: true });
        await scene('9. स्टॉक देखिए: Red Rice अब 13 है', 'स्टॉक देखिए। उन्नीस में से छह घटकर तेरह रह गया।',
            async () => { await p.goto(base + '/app/inventory/current-stock'); await wait(1800); await moveTo(p.locator('tbody tr').first().locator('td').nth(3)); await wait(1500); });
    },
    outro: 'Proforma सिर्फ़ भाव का कागज़ है। जब तक Make Bill नहीं दबाते, स्टॉक और हिसाब नहीं बदलते।',
};
