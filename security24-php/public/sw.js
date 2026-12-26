/* SECURITY24 PHP版 サービスワーカー
   キャッシュするのは静的アセット（CSS/JS/アイコン/manifest）のみ。
   API（api.php）やHTMLは常にネットワークから取得し、状態をキャッシュしない。
   アセットを更新したら CACHE_NAME の版数を上げること。 */
const CACHE_NAME = 's24php-assets-v78';
const ASSETS = [
    'assets/style.css',
    'assets/console.css',
    'assets/terminal.css',
    'assets/console.js',
    'assets/console-views.js',
    'assets/console-panel.js',
    'assets/console-map.js',
    'assets/terminal.js',
    'assets/terminal-views.js',
    'assets/terminal-map.js',
    'assets/terminal-ui.js',
    'assets/icons/icon-192.png',
    'assets/icons/icon-512.png',
    'manifest.webmanifest'
];

self.addEventListener('install', (e) => {
    e.waitUntil(caches.open(CACHE_NAME).then((c) => c.addAll(ASSETS)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
    e.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});
self.addEventListener('fetch', (e) => {
    const url = new URL(e.request.url);
    if (e.request.method !== 'GET') return;
    if (url.pathname.includes('/assets/') || url.pathname.endsWith('manifest.webmanifest')) {
        e.respondWith(
            caches.match(e.request).then((hit) => hit || fetch(e.request).then((res) => {
                const copy = res.clone();
                caches.open(CACHE_NAME).then((c) => c.put(e.request, copy));
                return res;
            }))
        );
    }
    // それ以外（HTML・API）はネットワーク優先（何もしない＝通常取得）
});
