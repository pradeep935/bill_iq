// Give a staff member a login: Setup > Users & Roles > + Add User.
export default {
    name: 'new-user', file: 'BillIQ-staff-ko-login-dein', start: '/app/setup/users',
    title: 'स्टाफ़ को अलग login कैसे दें?', subtitle: 'हर आदमी का अपना login, और सिर्फ़ उसका काम दिखे',
    intro: 'दुकान पर काम करने वाले हर आदमी को अपना अलग login दीजिए। इससे पता रहता है कि बिल किसने बनाया, और हर किसी को सिर्फ़ उसके काम का हिस्सा दिखता है।',
    async scenes({ p, wait, moveTo, scene }) {
        const f = p.locator('form').filter({ has: p.locator('input[type=email]') });
        await scene('1. Setup → "Users & Roles" में "+ Add User" दबाइए', 'Setup में Users and Roles खोलिए। यहाँ अभी जिन लोगों का login है, उनकी सूची दिख रही है। नया login बनाने के लिए Add User दबाइए।',
            async () => { await wait(1500); await moveTo(p.locator('button:has-text("Add User")').first(), { click: true }); await wait(1200); });
        await scene('2. नाम और email लिखिए। इसी email से वो login करेगा', 'पूरा नाम लिखिए, और उसका ईमेल लिखिए। इसी ईमेल से वो login करेगा।',
            async () => { const n = f.locator('input').first(); await moveTo(n, { click: true }); await n.pressSequentially('Ramesh Kumar', { delay: 120 }); const e = f.locator('input[type=email]'); await moveTo(e, { click: true }); await e.pressSequentially('ramesh@example.com', { delay: 90 }); await wait(900); }, { bottom: 24 });
        await scene('3. Role चुनिए: जिस काम के लिए login दे रहे हैं', 'अब Role चुनिए। Admin को सब कुछ दिखता है। Staff बिल, ग्राहक और स्टॉक देखता है। Sales सिर्फ़ बिक्री का काम करता है, और Purchase सिर्फ़ खरीद का। नीचे नीले डिब्बे में लिखा आ जाता है कि वो क्या-क्या खोल सकेगा।',
            async () => { const s = f.locator('select'); await moveTo(s); await wait(1200); await s.selectOption({ index: 2 }).catch(() => {}); await wait(2500); }, { bottom: 24 });
        await scene('4. कम से कम 8 अक्षर का password रखिए, और "Save" दबाइए', 'कम से कम आठ अक्षर का पासवर्ड रखिए, और Save दबाइए।',
            async () => { const w = f.locator('input').last(); await moveTo(w, { click: true }); await w.pressSequentially('Ramesh@2026', { delay: 110 }); await wait(900); await moveTo(f.locator('button[type=submit]'), { click: true }); await wait(2500); }, { bottom: 24 });
        await scene('5. सूची में नया आदमी आ गया। उसे email और password दे दीजिए', 'सूची में नया नाम आ गया। अब उस आदमी को उसका ईमेल और पासवर्ड बता दीजिए।', async () => { await wait(1800); });
    },
    outro: 'बाद में किसी का role बदलना हो, या उसे बंद करना हो, तो उसकी लाइन में Edit दबाइए। ये सब सिर्फ़ Admin कर सकता है।',
};
