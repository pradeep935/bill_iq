const scope = self.registration.scope;
const scopedUrl = (path) => new URL(path, scope).href;
const version = new URL(self.location.href).searchParams.get('v');
const cachePrefix = `billiq-pos:${scope}:`;
const cacheName = `${cachePrefix}2:${version}`;
const shell = scopedUrl('pos-offline.html');
const posPath = new URL('app/sales/pos', scope).pathname;

const staticFiles = [
    'manifest.webmanifest',
    'assets/images/billiq-app-192.png',
    'assets/images/billiq-app-512.png',
    'assets/images/billiq-favicon.svg',
];

async function fetchStatic(url) {
    const response = await fetch(url, { credentials: 'omit', redirect: 'error', cache: 'reload' });
    const type = response.headers.get('content-type') || '';
    if (!response.ok || (url === shell ? !type.startsWith('text/html') : type.includes('text/html'))) {
        throw new Error(`Invalid POS static asset: ${url}`);
    }
    return response;
}

async function precache() {
    const manifestUrl = scopedUrl('build/manifest.json');
    const manifest = await (await fetchStatic(manifestUrl)).json();
    const visited = new Set();
    const assets = new Set();
    function include(key) {
        if (visited.has(key)) return;
        visited.add(key);
        const entry = manifest[key];
        if (!entry) throw new Error(`Missing POS build entry: ${key}`);
        for (const file of [entry.file, ...(entry.css || []), ...(entry.assets || [])]) {
            if (!/^assets\/[a-z0-9_.\/-]+$/i.test(file) || file.includes('..')) {
                throw new Error(`Unexpected POS asset path: ${file}`);
            }
            assets.add(scopedUrl(`build/${file}`));
        }
        (entry.imports || []).forEach(include);
    }
    include('resources/css/app.css');
    include('resources/js/app.js');
    // The offline page must link the styles of every part it loads (nothing adds them for it), and needs the camera
    // reader on disk, which is otherwise fetched only when the camera is first opened.
    const styles = [manifest['resources/css/app.css'].file];
    const walked = new Set();
    function includeOffline(key) {
        if (walked.has(key)) return;
        walked.add(key);
        include(key);
        const entry = manifest[key];
        [...(entry.imports || []), ...(entry.dynamicImports || [])].forEach(includeOffline);
        styles.push(...(entry.css || []));
    }
    includeOffline('resources/js/offlinePos.js');

    const files = [...staticFiles.map(scopedUrl), ...assets];
    const cache = await caches.open(cacheName);
    for (const url of files) {
        await cache.put(url, await fetchStatic(url));
    }
    const script = scopedUrl(`build/${manifest['resources/js/offlinePos.js'].file}`);
    const links = [...new Set(styles)].map((file) => `<link rel="stylesheet" href="${scopedUrl(`build/${file}`)}">`).join('');
    const template = await (await fetchStatic(shell)).text();
    await cache.put(shell, new Response(template.replace('<!-- OFFLINE_ASSETS -->',
        `${links}<script type="module" src="${script}"></script>`), {
        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' },
    }));
}

self.addEventListener('install', (event) => {
    event.waitUntil(precache().catch((error) => {
        console.error('Bill IQ POS precache failed.', error);
        throw error;
    }));
});
self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys.filter((key) => key.startsWith(cachePrefix) && key !== cacheName).map((key) => caches.delete(key)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET' || request.headers.has('X-Inertia')) return;
    const url = new URL(request.url);
    if (!url.href.startsWith(scope)) return;

    if (request.mode === 'navigate' && url.href === shell) {
        event.respondWith(caches.open(cacheName).then(async (cache) => (await cache.match(shell)) || fetch(request)));
        return;
    }

    if (request.mode === 'navigate' && url.pathname === posPath) {
        event.respondWith((async () => {
            try {
                const response = await fetch(request, { cache: 'no-store' });
                if (response.status < 500) return response;
            } catch {
                // The dedicated shell contains no session or catalog data.
            }
            return (await (await caches.open(cacheName)).match(shell)) || Response.error();
        })());
        return;
    }

    if (['script', 'style', 'image', 'font', 'manifest'].includes(request.destination)) {
        event.respondWith((async () => {
            const cached = await (await caches.open(cacheName)).match(request);
            return cached || fetch(request);
        })());
    }
});
