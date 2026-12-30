// Record a shop expense: Accounting > Expenses > + New Expense > Approve and Post.
export default {
    name: 'expense', file: 'BillIQ-dukan-ka-kharcha-likhna', start: '/app/accounting/expenses',
    title: 'दुकान का ख़र्चा कैसे लिखें?', subtitle: 'भाड़ा, बिजली, किराया: Expenses में दर्ज कीजिए',
    intro: 'दुकान के रोज़ के ख़र्चे, जैसे भाड़ा, कूरियर, बिजली या किराया, Expenses में लिखिए। इससे मुनाफ़े का हिसाब सही रहता है, और कैश या बैंक का बैलेंस भी अपने आप घट जाता है।',
    async scenes({ p, wait, moveTo, scene }) {
        const pick = async (sel, label, opts = {}) => { const s = p.locator(sel).first(); await moveTo(s); await wait(500); await s.selectOption(opts.index !== undefined ? { index: opts.index } : { label }); await wait(900); };
        await scene('1. Accounting → "Expenses" में "+ New Expense" दबाइए', 'Accounting में Expenses खोलिए, और New Expense दबाइए।',
            async () => { await wait(1500); await moveTo(p.locator('button:text-is("+ New Expense")'), { click: true }); await wait(1500); });
        await scene('2. तारीख़ देखिए, और ख़र्चे की category व account चुनिए', 'तारीख़ देख लीजिए। फिर चुनिए कि ये किस तरह का ख़र्चा है, जैसे भाड़ा। इसकी category और account दोनों चुनिए।',
            async () => { await pick('select[aria-label="Expense category"], label:has-text("Expense category") select', null, { index: 1 }); await pick('label:has-text("Expense account") select', null, { index: 5 }); }, { bottom: 24 });
        await scene('3. "Paid from" में चुनिए कि पैसे कहाँ से गए: Cash या Bank', '"Paid from" में चुनिए कि पैसे कहाँ से गए। कैश से, या बैंक से। साथ में payment mode भी देख लीजिए।',
            async () => { await pick('label:has-text("Paid from account") select', null, { index: 1 }); const pn = p.locator('input[placeholder="Party Name"]'); await moveTo(pn, { click: true }); await pn.pressSequentially('Safe Express Courier', { delay: 100 }); await wait(900); }, { bottom: 24 });
        await scene('4. नीचे वजह (Description), मात्रा और रेट लिखिए', 'नीचे लिख दीजिए कि ख़र्चा किस चीज़ का है, और कितने का। यहाँ एक बार का कूरियर, तीन सौ रुपये।',
            async () => { const c = p.locator('select').filter({ hasText: 'Category' }).last(); await moveTo(c); await c.selectOption({ index: 1 }).catch(() => {}); await wait(600);
                const d = p.locator('input[placeholder="Description"]'); await moveTo(d, { click: true }); await d.pressSequentially('Courier charge', { delay: 100 }); const r = p.locator('label:has-text("Rate") input').first(); await moveTo(r, { click: true }); await r.fill('300'); await wait(1400); }, { bottom: 24 });
        await scene('5. नीचे कुल रकम देखिए, और "Approve and Post" दबाइए', 'नीचे कुल रकम देख लीजिए, और Approve and Post दबाइए। अगर अभी पक्का नहीं करना, तो Save Draft दबाइए।',
            async () => { await moveTo(p.locator('button:has-text("Approve and Post")'), { click: true }); await wait(3000); }, { bottom: 24 });
        await scene('6. ख़र्चा सूची में आ गया, और status "Posted" है', 'ख़र्चा सूची में आ गया, और उसका status Posted है। यानी हिसाब में चढ़ गया।', async () => { await p.evaluate(() => window.scrollBy(0, 520)); await wait(2400); }, { bottom: 24 });
    },
    outro: 'ख़र्चा Post होते ही मुनाफ़े में से घट जाता है, और कैश या बैंक का बैलेंस भी कम हो जाता है। हर महीने के ख़र्चे Reports में देखे जा सकते हैं।',
};
