// Write size / packing under an item so it prints on the bill.
export default {
    name: 'item-detail', file: 'BillIQ-bill-par-size-packing-likhna', start: '/app/sales/invoices',
    title: 'बिल पर size या packing कैसे लिखें?', subtitle: 'item के नीचे "Item detail", जो बिल पर छपता है',
    intro: 'कभी-कभी बिल पर item के नीचे साइज़ या पैकिंग लिखनी होती है, जैसे पाँच सौ ग्राम का जार। इसके लिए हर item के नीचे Item detail का डिब्बा है।',
    async scenes({ p, wait, moveTo, scene }) {
        await p.locator('button:text-is("All bills")').click(); await wait(1200);
        await scene('1. बिल की लाइन में "More" → "Edit"', 'नए बिल में तो ये डिब्बा हर item के नीचे दिखता है। पुराने बिल में लिखना हो तो उस बिल की More दबाकर Edit चुनिए।',
            async () => { await wait(900); await moveTo(p.locator('tbody tr').first().locator('button:has-text("More")'), { click: true }); await wait(500); await moveTo(p.locator('button:has-text("Edit")').first(), { click: true }); await wait(2200); });
        await scene('2. Item के नीचे "Item detail" डिब्बे में साइज़ या पैकिंग लिखिए', 'जिस item के बारे में लिखना है, उसके नीचे Item detail के डिब्बे में साइज़ या पैकिंग लिख दीजिए। जैसे, फ़ाइव हंड्रेड ग्राम जार, रैप्ड।',
            async () => { await wait(800); const box = p.locator('input.detail, input[aria-label="Item detail"]').first(); await moveTo(box, { click: true }); await p.keyboard.type('500GM jar, wrapped', { delay: 140 }); await wait(900); }, { bottom: 80, left: true });
        await scene('3. "Save Changes" दबाइए', 'अब Save Changes दबाइए।',
            async () => { await moveTo(p.locator('button:has-text("Save Changes")'), { click: true }); await wait(2500); }, { bottom: 80, left: true });
        await scene('यही लाइन बिल की प्रिंट में item के नाम के नीचे छपती है', 'यही लाइन अब बिल की प्रिंट में item के नाम के नीचे छपेगी।', async () => { await wait(900); });
    },
    outro: 'हर item के नीचे Item detail का डिब्बा है। नए बिल में "+ Item detail" दबाने पर ये खुलता है। जो भी लिखेंगे, वो बिल पर item के नीचे छपेगा। डिब्बा खाली छोड़ें तो कुछ नहीं छपता।',
};
