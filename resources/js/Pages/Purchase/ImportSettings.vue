<script setup>
import { onMounted, ref } from 'vue'
import axios from 'axios'
const props = defineProps({ info: Object, tab: String })
const emit = defineEmits(['refresh'])
const can = (key) => props.info.permissions.includes(key)
const path = '/app/purchase/imports/'
const receiptBase = (axios.defaults.baseURL || '') + path + 'receipts/'
const qr = ref('')
const options = ref(structuredCloneSafe(props.info.options)),
    pricing = ref(structuredCloneSafe(props.info.pricing))
function structuredCloneSafe(value) {
    return JSON.parse(JSON.stringify(value))
}
const message = ref(''),
    error = ref(''),
    busy = ref(false),
    usage = ref(null),
    selection = ref(null),
    upi = ref('')
const permissions = [
    'history',
    'upload',
    'review',
    'retry',
    'submit',
    'supplier',
    'product',
    'wallet',
    'cloud',
    'export',
]
const limits = {
    mb: 'Max MB per file',
    pages: 'Max pages',
    confidence: 'Confidence warning %',
    rate_change: 'Rate change warning %',
    retention_days: 'Retention days (0 keeps originals)',
}
async function load() {
    if (can('usage')) usage.value = (await axios.get(path + 'usage')).data
}
async function post(endpoint, payload) {
    busy.value = true
    error.value = message.value = ''
    try {
        const { data } = await axios.post(path + endpoint, payload)
        if (endpoint === 'payment') {
            upi.value = data.upi || ''
            qr.value = data.qr || ''
            message.value = data.status
                ? 'Payment status · ' + data.status
                : 'Complete payment in your UPI app, then verify the payment here.'
        } else message.value = 'Settings saved.'
        emit('refresh')
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})
                .flat()
                .join(' ') ||
            e.response?.data?.message ||
            'Request failed'
    } finally {
        busy.value = false
        await load().catch(() => (error.value = 'Could not load payment status.'))
    }
}
function checkout() {
    const pack = pricing.value.packages[selection.value]
    post('payment', { action: 'checkout', package: selection.value, id: crypto.randomUUID(), ...pack })
}
onMounted(() => load().catch(() => (error.value = 'Unable to load usage.')))
</script>
<template>
    <main>
        <div class="warn" v-if="error">{{ error }}</div>
        <div class="ok" v-if="message">{{ message }}</div>
        <template v-if="tab === 'settings'">
            <section class="card">
                <h3>Purchase automation</h3>
                <p>
                    Review and duplicate checks are always required. Cloud processing requires approval for each
                    invoice.
                </p>
                <div class="fields">
                    <label
                        >OCR mode<select v-model="options.mode">
                            <option value="manual">Manual review</option>
                            <option value="local">Local only</option>
                            <option value="hybrid">Local + paid fallback</option>
                        </select></label
                    >
                    <label v-for="(label, key) in limits" :key="key"
                        >{{ label }}<input type="number" v-model="options[key]"
                    /></label>
                </div>
                <div class="flow">
                    <label><input type="checkbox" v-model="options.recognize" />Recognize suppliers</label>
                    <label><input type="checkbox" v-model="options.prepare_products" />Suggest new products</label>
                    <label><input type="checkbox" v-model="options.convert" />Convert configured packs</label>
                </div>
                <h3>Purchase department permissions</h3>
                <small
                    >History opens this panel. Enable review for file access. Cloud approval also requires wallet
                    access.</small
                >
                <div class="flow">
                    <label v-for="p in permissions" :key="p"
                        ><input type="checkbox" v-model="options.permissions" :value="p" />{{ p }}</label
                    >
                </div>
                <button class="main" :disabled="busy" @click="post('settings', options)">
                    Save company settings
                </button>
            </section>
            <section v-if="can('pricing')" class="card">
                <h3>Global credit pricing</h3>
                <p>
                    Cloud processing is priced per successful page. Local OCR is free. Configure provider endpoints
                    and credentials on the server.
                </p>
                <div class="fields">
                    <label>Normal credits<input type="number" v-model="pricing.normal" /></label
                    ><label>Advanced credits<input type="number" v-model="pricing.advanced" /></label>
                </div>
                <div v-for="(p, i) in pricing.packages" :key="i" class="flow">
                    <label>Credits<input type="number" v-model="p.credits" /></label>
                    <label>Price in paise<input type="number" v-model="p.paise" /></label>
                    <span>₹{{ p.paise / 100 }}</span>
                    <button @click="pricing.packages.splice(i, 1)">Remove</button>
                </div>
                <div class="flow">
                    <button @click="pricing.packages.push({ credits: null, paise: null })">Add package</button
                    ><button :disabled="busy" class="main" @click="post('pricing', pricing)">
                        Save global prices
                    </button>
                </div>
            </section>
        </template>
        <template v-else>
            <section class="card">
                <h3>AI credits · {{ info.wallet.balance - info.wallet.reserved }} available</h3>
                <p>
                    {{ info.wallet.balance }} credits · {{ info.wallet.reserved }} reserved · Purchased credits
                    never expire.
                </p>
                <div v-if="can('buy')">
                    <p v-if="!info.gateway" class="warn">
                        Verified UPI checkout is unavailable. No payment will be collected.
                    </p>
                    <div class="flow" v-else>
                        <label
                            >Credit package<select v-model="selection" @change="upi = ''">
                                <option v-for="(p, i) in pricing.packages" :key="i" :value="i">
                                    {{ p.credits }} credits · ₹{{ p.paise / 100 }}
                                </option>
                            </select></label
                        >
                        <button class="main" :disabled="selection === null || busy || !!upi" @click="checkout">
                            Pay with UPI
                        </button>
                        <a v-if="upi" :href="upi">Open UPI app</a>
                        <img v-if="upi && qr" :src="qr" width="180" alt="UPI payment QR" />
                    </div>
                </div>
            </section>
            <template v-if="usage">
                <section class="card">
                    <h3>Payments and receipts</h3>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Transaction</th>
                                    <th>Credits</th>
                                    <th>Amount</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in usage.payments" :key="p.id">
                                    <td>{{ p.created_at }}</td>
                                    <td>
                                        {{ p.transaction_id || p.id }}<small>{{ p.refund_id }}</small>
                                    </td>
                                    <td>{{ p.credits }}</td>
                                    <td>₹{{ p.paise / 100 }}</td>
                                    <td>{{ p.status }}</td>
                                    <td>
                                        <button
                                            :disabled="busy"
                                            v-if="['pending', 'failed', 'refunding'].includes(p.status)"
                                            @click="post('payment', { id: p.id, action: 'verify' })"
                                        >
                                            Verify
                                        </button>
                                        <a
                                            v-if="p.transaction_id"
                                            :href="receiptBase + p.id"
                                            target="_blank"
                                            rel="noopener"
                                            >Receipt</a
                                        >
                                        <button
                                            :disabled="busy"
                                            v-if="p.status === 'paid'"
                                            @click="post('payment', { id: p.id, action: 'request' })"
                                        >
                                            Request full refund
                                        </button>
                                        <button
                                            :disabled="busy"
                                            v-if="can('pricing') && ['requested', 'refunding'].includes(p.status)"
                                            @click="post('payment', { id: p.id, action: 'approve' })"
                                        >
                                            Approve refund
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
                <section class="card">
                    <h3>Monthly usage</h3>
                    <p v-for="m in usage.months" :key="m.month">{{ m.month }} · {{ m.used }} credits</p>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Import</th>
                                    <th>Activity</th>
                                    <th>Credits</th>
                                    <th>Reserved</th>
                                    <th>Balance</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="e in usage.entries" :key="e.id">
                                    <td>{{ e.created_at }}</td>
                                    <td>
                                        {{ e.invoice_number || e.filename || e.import_id
                                        }}<small>{{ e.ocr_type }} {{ e.status }}</small>
                                    </td>
                                    <td>{{ e.type }}</td>
                                    <td>{{ e.delta }}</td>
                                    <td>{{ e.reserved }}</td>
                                    <td>{{ e.balance }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
                <section v-if="can('pricing')" class="card">
                    <h3>Tenant usage and revenue</h3>
                    <p v-for="t in usage.tenants" :key="t.business_id">
                        Business #{{ t.business_id }} · {{ t.used }} credits · ₹{{ t.revenue / 100 }}
                    </p>
                </section>
            </template>
        </template>
    </main>
</template>
