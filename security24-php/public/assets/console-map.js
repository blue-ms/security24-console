'use strict';

/* ================= 道路ルート（OSRM）＋直線フォールバック =================
   待機所→物件の経路は、通常は公開ルーティングサービス（OSRM）で実際の道路に
   沿った経路を取得して使う。取得できない場合（通信失敗・経路なし・タイムアウト・
   形式不正）は従来の直線にフォールバックする。距離・所要時間の表示も、道路
   ルートが取れていればその実距離・実時間を使い、取れていなければ直線距離
   ベースの概算を使う（正本 admin.html と同じ）。
   PHP版では世界をサーバー側に1つ持ち、卓・端末で共有するため、取得結果は
   サーバーへ報告して保持する（route_report）。以後の出動指令の ETA と動態は
   サーバー側の保持済み経路を使い、取得完了時点で移動中の隊の現着予定も
   サーバー側で道路の実時間へ再計算される。この画面のキャッシュは候補表示
   （線・距離・所要時間）用で、失敗したペアも fail として保持し、再描画の
   たびに再試行して通信を繰り返さない（正本と同じ） */
var routeCache = {};
var ROUTE_TIMEOUT_MS = 7000;
function routeKeyFor(st, p) { return st.id + '>' + p.id; }
function routeEntryFor(st, p) {
    if (!st || !p) return null;
    return routeCache[routeKeyFor(st, p)] || null;
}
function ensureRoadRoute(st, p) {
    if (!st || !p || p.id == null || p.lat == null) return null;
    var key = routeKeyFor(st, p);
    var entry = routeCache[key];
    if (entry) return entry;
    entry = { status: 'pending', coords: null, km: null, mins: null, reported: false };
    routeCache[key] = entry;
    var url = 'https://router.project-osrm.org/route/v1/driving/' +
        st.lng + ',' + st.lat + ';' + p.lng + ',' + p.lat +
        '?overview=full&geometries=geojson&steps=false';
    var settled = false;
    var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    var timer = setTimeout(function () {
        if (settled) return;
        settled = true;
        entry.status = 'fail';
        try { if (controller) controller.abort(); } catch (e) {}
        onRouteSettled(st, p, entry);
    }, ROUTE_TIMEOUT_MS);
    function onRouteSettled(st, p, entry) {
        if (!entry.reported) {
            entry.reported = true;
            var data = { action: 'route_report', station_id: st.id, property_id: p.id, status: entry.status };
            if (entry.status === 'ok') {
                data.km = entry.km;
                data.mins = entry.mins;
                data.coords = JSON.stringify(entry.coords);
            }
            api(data).catch(function () {});
        }
        if (map) renderMap();
    }
    var fetchOpts = controller ? { signal: controller.signal } : {};
    var fp;
    try { fp = fetch(url, fetchOpts); } catch (e) { fp = null; }
    if (!fp || typeof fp.then !== 'function') {
        clearTimeout(timer);
        if (!settled) { settled = true; entry.status = 'fail'; onRouteSettled(st, p, entry); }
        return entry;
    }
    fp.then(function (res) {
        if (!res || !res.ok) throw new Error('http');
        return res.json();
    }).then(function (data) {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        var route = data && data.code === 'Ok' && data.routes && data.routes[0] ? data.routes[0] : null;
        var coords = route && route.geometry && route.geometry.coordinates ? route.geometry.coordinates : null;
        if (!route || !coords || coords.length < 2 || typeof route.distance !== 'number' || typeof route.duration !== 'number') {
            entry.status = 'fail';
        } else {
            entry.coords = coords.map(function (c) { return [c[1], c[0]]; });
            entry.km = Math.max(0.1, Math.round(route.distance / 100) / 10);
            entry.mins = Math.max(1, Math.round(route.duration / 60));
            entry.status = 'ok';
        }
        onRouteSettled(st, p, entry);
    }).catch(function () {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        entry.status = 'fail';
        onRouteSettled(st, p, entry);
    });
    return entry;
}
/* 表示用距離・所要時間（正本 dispKm／dispEta／etaFor と同じ） */
function distKmC(st, p) { var d = Math.round(havKm(st.lat, st.lng, p.lat, p.lng) * 10) / 10; return d < 0.8 ? 0.8 : d; }
function etaForC(km) { return Math.max(5, Math.round(km * 1.6) + 4); }
function dispKm(st, p) { var e = ensureRoadRoute(st, p); return (e && e.status === 'ok') ? e.km : distKmC(st, p); }
function dispEta(st, p) { var e = ensureRoadRoute(st, p); return (e && e.status === 'ok') ? e.mins : etaForC(distKmC(st, p)); }
function routeSrcLabel(st, p) {
    var e = routeEntryFor(st, p);
    if (e && e.status === 'ok') return '道路';
    if (e && e.status === 'pending') return '直線・道路取得中';
    return '直線概算';
}
function routeIsRoad(st, p) { var e = routeEntryFor(st, p); return !!(e && e.status === 'ok'); }
function routeCoordsFor(st, p) {
    var e = ensureRoadRoute(st, p);
    if (e && e.status === 'ok' && e.coords && e.coords.length >= 2) return e.coords;
    return [[st.lat, st.lng], [p.lat, p.lng]];
}
function nearestStations(p, n) {
    var sts = (S.stations || []).slice();
    sts.sort(function (a, b) { return havKm(a.lat, a.lng, p.lat, p.lng) - havKm(b.lat, b.lng, p.lat, p.lng); });
    return sts.slice(0, n || 3);
}
/* 道路ルートの取得を開始しておくペア: 出動中の隊のペア（取得が完了すれば
   サーバー側で現着予定が道路の実時間へ再計算される）と、受信確認済みで
   選択中の案件の周辺3待機所（出動指令の ETA を道路ベースにするため） */
function ensureRoutesForActive() {
    if (!S) return;
    var stById = {};
    (S.stations || []).forEach(function (s) { stById[s.id] = s; });
    var caseById = {};
    (S.cases || []).forEach(function (c) { caseById[c.id] = c; });
    (S.units || []).forEach(function (u) {
        if (u.status !== 'enroute' || !u.case_id) return;
        var c = caseById[u.case_id];
        var st = stById[u.station_id];
        if (c && st) ensureRoadRoute(st, { id: c.property_id, lat: c.prop_lat, lng: c.prop_lng });
    });
    if (detail && detail.state === 'claimed' && detail.property_id != null) {
        var p = { id: detail.property_id, lat: detail.prop_lat, lng: detail.prop_lng };
        nearestStations(p, 3).forEach(function (st) { ensureRoadRoute(st, p); });
    }
}

/* ================= 地図 ================= */
/* タイルは正本と同じく OpenStreetMap のデフォルトのみを使う（CARTOは使わない）。
   ダーク時はタイルURLを切り替えず、#map の data-map-theme 属性で
   タイル面だけにCSSフィルタをかけて暗色化する（console.css 側に正本と同じ規則がある） */
var MAP_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
function ensureMap() {
    if (map || !window.L) { if (!window.L) $('map-fallback').hidden = false; return; }
    map = L.map('map').setView([35.7, 139.75], 9);
    mapTile = L.tileLayer(MAP_TILE_URL, { attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors' }).addTo(map);
    mapLayers = { props: L.layerGroup().addTo(map), units: L.layerGroup().addTo(map), stations: L.layerGroup().addTo(map), lines: L.layerGroup().addTo(map) };
    applyMapTheme();
}
function applyMapTheme() {
    var el = $('map');
    if (el) el.setAttribute('data-map-theme', document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light');
}
[['map-show-props', 'props'], ['map-show-stations', 'stations'], ['map-show-units', 'units']].forEach(function (pair) {
    $(pair[0]).addEventListener('click', function () {
        mapShow[pair[1]] = !mapShow[pair[1]];
        this.setAttribute('aria-pressed', mapShow[pair[1]] ? 'true' : 'false');
        renderMap();
    });
});
/* 物件ピンの状態クラス（正本 admin.html の pinState と同じ優先順位・色対応）。
   自分の案件があればそれを代表にし、開いているのが他管制員の案件だけなら other（スレート）。
   種別: intrusion/fire/emergency→alarm（赤）、facility→facility（紫）、それ以外（機器故障・停電）→trouble（amber）。
   案件が無い物件は警戒状態で決める: 解除中は off（灰）、警戒中・一部警戒は ok（緑） */
function pinStateFor(p, casesByProp) {
    var opens = casesByProp[p.id] || [];
    var own = null, other = null;
    opens.forEach(function (c) { if (isNpc(c)) { if (!other) other = c; } else if (!own) own = c; });
    var shown = own || other;
    if (shown && !own) return 'other';
    if (shown) {
        if (shown.type === 'intrusion' || shown.type === 'fire' || shown.type === 'emergency') return 'alarm';
        if (shown.type === 'facility') return 'facility';
        return 'trouble';
    }
    return p.sr === 'off' ? 'off' : 'ok';
}
/* 隊員マーカーのクラス（正本 unitMarkerClass と同じ: 移動中=moving（緑＋発光）、帰投中=returning（スレート）、
   現地=busy（amber）、待機中=無印（青）。視点の待機所の隊には persp（amberリング） */
function unitMarkerClass(u) {
    var cls = 'munit';
    if (perspStation && u.station_id === perspStation) cls += ' persp';
    if (u.status === 'accident') cls += ' accident';
    else if (u.status === 'enroute') cls += ' moving';
    else if (u.status === 'returning') cls += ' returning';
    else if (u.status === 'onscene' || u.status === 'searching' || u.status === 'reported') cls += ' busy';
    return cls;
}
/* 選択中の事案・物件の場所（地図のズーム先） */
function selectionLatLng() {
    if (selPropId) {
        var p = (allProps || []).find(function (x) { return x.id === selPropId; });
        if (p && p.lat != null) return [p.lat, p.lng];
    }
    if (detail && detail.prop_lat != null) return [detail.prop_lat, detail.prop_lng];
    return null;
}
/* 事案や物件を選んだ状態で地図を出したら、その場所へズームする（ブルーの指示）。
   地図を開く操作のときだけ寄せる。ポーリングの再描画では視点を動かさない。
   ズーム具合は、最寄りの待機所からのルートが見える範囲に合わせる（ブルーの指示）:
   物件と最寄り待機所の両方が収まるように寄せ、近すぎる場合は上限を付ける */
function zoomToSelection() {
    if (!map) return;
    var ll = selectionLatLng();
    if (!ll) return;
    var selP = null;
    if (selPropId) selP = (allProps || []).find(function (x) { return x.id === selPropId; }) || null;
    if (!selP && detail && detail.prop_lat != null) selP = { lat: detail.prop_lat, lng: detail.prop_lng };
    var nu = selP ? nearestStations(selP, 1)[0] : null;
    if (nu && (nu.lat !== ll[0] || nu.lng !== ll[1])) {
        map.fitBounds([[ll[0], ll[1]], [nu.lat, nu.lng]], { padding: [50, 50], maxZoom: 15 });
    } else {
        map.setView(ll, Math.max(map.getZoom(), 14));
    }
}
function renderMap() {
    if (view !== 'map' && !map) return;
    ensureMap();
    if (!map || !S) return;
    mapLayers.props.clearLayers(); mapLayers.units.clearLayers(); mapLayers.stations.clearLayers(); mapLayers.lines.clearLayers();
    if (mapShow.stations) (S.stations || []).forEach(function (s) {
        var cls = 'mstation ' + (s.standby_count > 0 ? 'present' : 'empty') + (perspStation && s.id === perspStation ? ' persp' : '');
        var icon = L.divIcon({ className: 'mstation-wrap', html: '<div class="' + cls + '">所</div>', iconSize: [26, 26], iconAnchor: [13, 13] });
        L.marker([s.lat, s.lng], { icon: icon }).addTo(mapLayers.stations).bindTooltip(s.name + '（' + (s.standby_count > 0 ? '隊員在所' : '隊員は出動中・不在') + '）');
    });
    var casesByProp = {};
    (S.cases || []).forEach(function (c) { if (c.state !== 'closed' && c.property_id) (casesByProp[c.property_id] = casesByProp[c.property_id] || []).push(c); });
    if (mapShow.props) (allProps || []).forEach(function (p) {
        var icon = L.divIcon({ className: 'mpin-wrap', html: '<div class="mpin ' + pinStateFor(p, casesByProp) + '"><span class="dot"></span></div>', iconSize: [22, 22], iconAnchor: [11, 11] });
        var mk = L.marker([p.lat, p.lng], { icon: icon }).addTo(mapLayers.props);
        mk.bindTooltip(p.name + (p.active_case_id ? ' ― ' + esc(p.active_type_label || '') + '（' + stateLabel(p.active_state) + '）' : ''));
        mk.on('click', function () {
            var cs = (casesByProp[p.id] || [])[0];
            if (cs) { clearPropSel(); selCase = cs.id; renderAlarms(); loadDetail(cs.id, false); }
            else { selPropId = p.id; propDetail = null; loadPropertyDetail(p.id); $('view-detail').click(); }
        });
    });
    if (mapShow.units) {
        var byCase = {};
        (S.cases || []).forEach(function (c) { byCase[c.id] = c; });
        var stById = {};
        (S.stations || []).forEach(function (s) { stById[s.id] = s; });
        (S.units || []).forEach(function (u) {
            if (u.status === 'offduty') return;
            var isAcc = u.status === 'accident';
            if ((u.status === 'enroute' || u.status === 'returning' || isAcc) && u.from_lat != null && u.to_lat != null) {
                var isRet = u.status === 'returning';
                /* 動態ライン: 正本の移動ラインと同じ色（移動中=#0da35e／帰投中=#4d6376／
                   交通事故=#d92c2c、太さ3・不透明度0.75）。道路ルートが取れている移動は
                   その経路を実線で引き、直線の場合は破線（6 5）にする（正本と同じ）。
                   経路座標はサーバー側の保持済み経路（卓・端末で共有）を使う */
                var coords = (u.route && u.route.length >= 2) ? u.route : [[u.from_lat, u.from_lng], [u.to_lat, u.to_lng]];
                var isRoad = u.route_kind === 'road';
                var line = L.polyline(coords, { color: isAcc ? '#d92c2c' : isRet ? '#4d6376' : '#0da35e', weight: 3, dashArray: isRoad ? null : '6 5', opacity: 0.75 }).addTo(mapLayers.lines);
                var c = u.case_id ? byCase[u.case_id] : null;
                line.bindTooltip(esc(u.label) + (isAcc ? ' 活動不可' : isRet ? ' 帰投中' : ' → ' + (c ? esc(c.prop_name) : '')) + ' ' + Math.round((u.progress || 0) * 100) + '%' + (isRoad ? '（道路）' : '（直線）'), { permanent: false, direction: 'center', className: 'dist-tip' });
            }
            var lat = u.lat, lng = u.lng;
            var st = stById[u.station_id];
            if ((u.status === 'standby' || u.status === 'keyout') && st && lat === st.lat && lng === st.lng) {
                /* 待機中と出納中は、正本どおり待機所マーカーの少し横に出す（表示だけの
                   ずらしで、位置計算には影響させない）。ずらし先は隊員番号ごとに変える
                   （正本 unitDisplayPos のオフセット表） */
                var offs = [[0.0016, 0.0022], [0.0029, -0.0019], [-0.0021, 0.0025]];
                var off = offs[(((u.slot || 1) - 1) % offs.length + offs.length) % offs.length];
                lat = lat + off[0];
                lng = lng + off[1];
            }
            var icon = L.divIcon({ className: 'munit-wrap', html: '<div class="' + unitMarkerClass(u) + '"><span>' + esc(u.label) + '</span></div>', iconSize: [48, 22], iconAnchor: [24, 11] });
            L.marker([lat, lng], { icon: icon }).addTo(mapLayers.units).bindTooltip(u.label + '（' + unitStatusLabel(u.status) + '）');
        });
    }
    /* 選択中物件 → 周辺の待機所へのルートラインと距離情報（正本と同じ）:
       通常は OSRM で取得した道路ルート（実線）を引き、取得できない場合
       （失敗・経路なし・タイムアウト）は直線（破線）にフォールバックする。
       取得中も暫定で直線を出し、取得が完了したら道路ルートへ描き替える。
       ルートラインは周辺の待機所（近い順に最大3か所）だけに引く */
    var selP = null;
    if (selPropId) selP = (allProps || []).find(function (p) { return p.id === selPropId; }) || null;
    if (!selP && detail && detail.property_id != null) {
        selP = { id: detail.property_id, lat: detail.prop_lat, lng: detail.prop_lng, name: detail.prop_name, area: detail.prop_area };
    }
    if (selP && selP.lat != null) {
        var near3 = nearestStations(selP, 3);
        var nu = near3[0];
        near3.forEach(function (st) {
            var isNear = nu && st.id === nu.id;
            var isRoad = routeIsRoad(st, selP);
            var km = dispKm(st, selP);
            var line = L.polyline(routeCoordsFor(st, selP), {
                color: isNear ? '#0da35e' : (isRoad ? '#1668c4' : '#8595a1'),
                weight: isNear ? 3 : 1.5,
                dashArray: isRoad ? null : '5 5',
                opacity: 0.9
            }).addTo(mapLayers.lines);
            line.bindTooltip(esc(st.name) + ' ' + km + 'km（' + routeSrcLabel(st, selP) + '）', { permanent: true, direction: 'center', className: 'dist-tip' });
        });
        var info = $('map-info');
        if (info && nu) {
            var nuEntry = routeEntryFor(nu, selP);
            var routeNote = (nuEntry && nuEntry.status === 'ok')
                ? '最寄りへは<b>道路ルート</b>で表示しています（距離・所要時間は道路ベースの実距離・実時間）。'
                : (nuEntry && nuEntry.status === 'pending')
                    ? '道路ルートを<b>取得中</b>です。暫定で直線を表示しています（取得できたら道路ルートに切り替わります）。'
                    : '道路ルートを取得できなかったため、<b>直線表示</b>にフォールバックしています（距離・所要時間は直線ベースの概算）。';
            info.innerHTML = '選択中：<b>' + esc(selP.name) + '</b>（' + esc(selP.area || '') + '） ／ 最寄り待機所：<b>' + esc(nu.name) + '</b>（' + dispKm(nu, selP) + 'km（' + routeSrcLabel(nu, selP) + '） ／ 現着まで約' + dispEta(nu, selP) + '分）<br>' + routeNote;
        }
    }
}
setInterval(function () { if (map && view === 'map') renderMap(); }, 5000);

refresh();
setInterval(refresh, 3000);