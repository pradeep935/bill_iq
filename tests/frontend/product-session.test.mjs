import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import axios from 'axios';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const setup = new Function('axios', "let csrfToken = 'old'; const appBasePath = '';" +
    source.slice(source.indexOf('axios.interceptors.request.use'), source.indexOf('installGoodsConfirm(axios)')));

for (const scenario of ['renewed', 'expired', 'different company', 'different user', 'second rejection']) {
    test('Product save session: ' + scenario, async () => {
        const tokens = [];
        let refreshes = 0;
        const client = axios.create({ adapter: async config => {
            if (config.method === 'get') {
                assert.equal(config.url, '/app/csrf-token');
                refreshes++;
                if (scenario === 'expired') throw { config, response: { status: 401 } };
                return { config, data: {
                    token: 'fresh', user_id: scenario === 'different user' ? 3 : 1,
                    business_id: scenario === 'different company' ? 4 : 2,
                } };
            }
            tokens.push(config.headers.get('X-CSRF-TOKEN'));
            assert.equal(JSON.parse(config.data).name, 'Ubtan Soap 100gm');
            if (tokens.length === 1 || scenario === 'second rejection') throw { config, response: { status: 419 } };
            return { config, data: { success: true } };
        } });
        setup(client);
        const save = client.post('/app/inventory/products/save', { name: 'Ubtan Soap 100gm' },
            { productOwner: { user: 1, business: 2 } });
        if (scenario === 'renewed') assert.equal((await save).data.success, true);
        else await assert.rejects(save, error => error.response.status === 419);
        assert.equal(refreshes, 1);
        assert.deepEqual(tokens, ['renewed', 'second rejection'].includes(scenario) ? ['old', 'fresh'] : ['old']);
    });
}
