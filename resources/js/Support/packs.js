import axios from 'axios';
import { reactive } from 'vue';

// Products bought in bags or boxes, by product id, shared by the purchase screens.
const packs = reactive({});
let loadedAt = 0;

export const usePacks = () => {
    // Many lines ask at once; a pack changed in Product Master shows after a few seconds.
    if (Date.now() - loadedAt > 10000) {
        loadedAt = Date.now();
        axios.get('/app/purchase/packs')
            .then((response) => {
                const latest = response.data.packs || {};
                Object.keys(packs).forEach((id) => { if (!latest[id]) delete packs[id]; });
                Object.assign(packs, latest);
            })
            .catch(() => { loadedAt = 0; });
    }
    return packs;
};
