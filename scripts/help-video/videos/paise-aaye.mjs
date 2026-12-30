// Customer paid some or all of an unpaid bill: Receive Payment on Sales Invoices.
export default {
    name: 'paise-aaye', file: 'BillIQ-customer-ne-paise-diye', start: '/app/sales/invoices',
    title: 'ग्राहक ने पैसे दिए, कहाँ चढ़ाएँ?', subtitle: 'उधार बिल पर पूरा या थोड़ा पैसा लेना',
    intro: 'जब कोई ग्राहक उधार वाले बिल के पैसे देता है, तो पैसा सीधे उसी बिल पर चढ़ाइए। इससे ग्राहक का बकाया अपने आप घट जाता है।',
    async scenes({ p, wait, moveTo, scene }) {
        await p.locator('button:text-is("All bills")').click(); await wait(1200);
        await scene('1. Sales Invoices में उस बिल की लाइन में "Receive" दबाइए', 'Sales Invoices में उस बिल की लाइन में Receive दबाइए।',
            async () => { await wait(900); await moveTo(p.locator('tbody button:has-text("Receive")').first(), { click: true }); await wait(800); });
        await scene('2. Amount में जितना पैसा मिला वही लिखिए (यहाँ ₹50)', 'ऊपर लाल डिब्बे में दिख रहा है कि इस बिल का कितना बकाया है। ग्राहक ने अभी पचास रुपये दिए, तो Amount में पचास लिखिए।',
            async () => { await wait(1500); const a = p.locator('input[type=number]').first(); await moveTo(a); await a.click({ clickCount: 3 }); await wait(300); await p.keyboard.type('50', { delay: 250 }); await wait(600); }, { bottom: 24 });
        await scene('3. पैसा कैसे मिला (Cash / UPI…) और किस खाते में गया, वो चुनिए', 'पैसा कैसे मिला, कैश या यूपीआई, वो चुनिए। और पैसा किस खाते में गया, वो भी देख लीजिए।',
            async () => { await moveTo(p.locator('button:text-is("UPI")'), { click: true }); await wait(1200); }, { bottom: 24 });
        await scene('4. "Save Payment" दबाइए', 'अब Save Payment दबाइए।',
            async () => { await moveTo(p.locator('button:has-text("Save Payment")'), { click: true }); await wait(2200); }, { bottom: 24 });
        await scene('बिल पर अब सिर्फ़ ₹67 बकाया है। स्टेटस भी बदल गया', 'बिल पर अब सड़सठ रुपये ही बकाया हैं, और स्टेटस भी बदल गया। बाकी पैसे आने पर यही फिर से कीजिए।', async () => { await wait(800); });
        await scene('5. बाकी पैसे आने पर फिर "Receive" दबाकर बाकी रकम चढ़ाइए', 'बाकी पैसे आने पर फिर से Receive दबाइए। अब Amount में बाकी सड़सठ रुपये अपने आप आ जाते हैं।',
            async () => { await moveTo(p.locator('tbody button:has-text("Receive")').first(), { click: true }); await wait(1800); await moveTo(p.locator('button:has-text("Save Payment")'), { click: true }); await wait(2200); }, { bottom: 24 });
        await scene('पूरे पैसे चढ़ गए: बिल अब "Paid" है, बकाया ज़ीरो', 'पूरे पैसे चढ़ गए, तो बिल Paid हो जाता है और ऊपर To Collect भी घट जाता है।', async () => { await wait(900); });
    },
    outro: 'पूरे पैसे चढ़ने पर बिल Paid हो जाता है। एक बिल पर थोड़े-थोड़े करके जितनी बार चाहें पैसे चढ़ा सकते हैं। Receive का बटन सिर्फ़ Admin या Sales लॉगिन को दिखता है।',
};
