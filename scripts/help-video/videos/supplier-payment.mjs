// Pay many supplier bills at once: Purchases > To pay > tick bills > Pay selected.
export default {
    name: 'supplier-payment', file: 'BillIQ-supplier-ko-ek-saath-payment', start: '/app/purchases',
    title: 'सप्लायर को एक साथ पेमेंट', subtitle: 'कई बिल चुनिए, एक बार में चुका दीजिए',
    intro: 'कई सप्लायर के बिल चुकाने हों, तो हर बिल अलग-अलग खोलने की ज़रूरत नहीं। सारे बिल एक साथ चुनकर एक बार में पेमेंट किया जा सकता है।',
    async scenes({ p, wait, moveTo, scene }) {
        await scene('1. Purchases में "To pay" दबाइए, यानी जिन बिलों के पैसे देने हैं', 'Purchases खोलिए और To pay दबाइए। यहाँ वही बिल आएंगे जिनके पैसे अभी देने हैं।',
            async () => { await wait(1000); await moveTo(p.locator('.bq-chips button:has-text("To pay"), button:text-is("To pay")').last(), { click: true }); await wait(1500); });
        await scene('2. ऊपर वाले चौकोर डिब्बे से इस पेज के सारे बिल चुन जाते हैं', 'अब ऊपर वाला चौकोर डिब्बा दबाइए। इस पेज के सारे बिल एक साथ चुन जाएंगे। चाहें तो हर बिल के आगे का डिब्बा दबाकर सिर्फ़ कुछ बिल भी चुन सकते हैं।',
            async () => { await moveTo(p.locator('thead .bp-pick input'), { click: true }); await wait(1500); });
        await scene('ऊपर दिख रहा है: कितने बिल, कितने सप्लायर और कुल कितना देना है', 'ऊपर लिखा आ गया कि कितने बिल चुने हैं, कितने सप्लायर के हैं, और कुल कितने रुपये देने हैं।', async () => { await wait(800); });
        await scene('3. "Pay selected" दबाइए', 'अब Pay selected दबाइए।',
            async () => { await moveTo(p.locator('.bp-go'), { click: true }); await wait(1500); });
        await scene('हर सप्लायर के आगे उसका कुल देना दिख रहा है', 'यहाँ हर सप्लायर के आगे उसका कुल बकाया दिख रहा है। हर सप्लायर का एक अलग पेमेंट बनेगा। तारीख़ देख लीजिए, और कैश या बैंक चुनिए।',
            async () => { await wait(1200); await moveTo(p.locator('.bp-drawer select').first()); await wait(800); }, { bottom: 90, left: false });
        await scene('4. नीचे "Pay ₹…" दबाइए', 'सब सही हो तो नीचे Pay वाला बटन दबाइए।',
            async () => { await moveTo(p.locator('.bp-drawer footer button'), { click: true }); await wait(2600); }, { bottom: 90 });
        await scene('हो गया: हर सप्लायर का पेमेंट सेव हुआ, और सारे बिल Paid हो गए', 'पेमेंट सेव हो गए, और ये सारे बिल अब Paid हैं। To Pay का आँकड़ा भी घट गया।', async () => { await wait(1200); });
    },
    outro: 'हर बिल का पूरा बकाया चुकता होता है। अगर किसी एक बिल में गड़बड़ हो, तो कोई भी पेमेंट सेव नहीं होता। थोड़ा पेमेंट करना हो तो उस बिल की लाइन में Pay से अलग से कीजिए।',
};
