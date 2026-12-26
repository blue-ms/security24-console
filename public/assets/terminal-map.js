'use strict';

/* ================= 位置情報 ================= */
function sendGps() {
    if (gpsMode !== 'real' || !gpsLast) return;
    api({ action: 'gps', lat: gpsLast.lat, lng: gpsLast.lng }).catch(function () {});
}
function startGps() {
    gpsError = '';
    gpsMode = 'real'; saveGpsMode();
    if (!navigator.geolocation) {
        gpsMode = 'sim'; gpsError = 'この端末では位置情報（geolocation）に対応していません。';
        render(); return;
    }
    if (gpsWatchId !== null) return;
    gpsWatchId = navigator.geolocation.watchPosition(function (pos) {
        gpsError = '';
        gpsLast = {
            lat: pos.coords.latitude, lng: pos.coords.longitude,
            acc: pos.coords.accuracy != null ? pos.coords.accuracy : null,
            at: Math.floor(pos.timestamp / 1000)
        };
        sendGps();
        if (view === 'position') renderGps();
        var sb = $('sb-gps'); if (sb) sb.textContent = 'GPS 実測';
    }, function (err) {
        gpsError = '位置情報を取得できませんでした' + (err && err.message ? '：' + err.message : '') + '（許可設定を確認してください）';
        if (view === 'position') renderGps();
    }, { enableHighAccuracy: true, maximumAge: 10000, timeout: 20000 });
    if (gpsTimer) clearInterval(gpsTimer);
    gpsTimer = setInterval(sendGps, 15000);
}
function stopGps(keepSetting) {
    gpsMode = 'sim'; gpsError = '';
    if (!keepSetting) saveGpsMode(); // 勤務終了での停止では保持した設定を消さない
    if (gpsWatchId !== null && navigator.geolocation) navigator.geolocation.clearWatch(gpsWatchId);
    gpsWatchId = null;
    if (gpsTimer) { clearInterval(gpsTimer); gpsTimer = null; }
}
function renderGps() {
    var u = S.unit; if (!u) return;
    document.querySelectorAll('#gps-seg [data-gps]').forEach(function (b) {
        b.classList.toggle('on', b.getAttribute('data-gps') === (gpsMode === 'real' ? 'real' : 'sim'));
    });
    var note = $('gps-note');
    if (gpsMode === 'real') {
        $('gps-kind').textContent = '実GPS';
        $('gps-area').textContent = S.station_name || '―';
        $('gps-coord').textContent = gpsLast ? gpsLast.lat.toFixed(5) + ', ' + gpsLast.lng.toFixed(5) : '―';
        $('gps-acc').textContent = gpsLast && gpsLast.acc != null ? Math.round(gpsLast.acc) + ' m' : '―';
        $('gps-updated').textContent = gpsLast ? clockOf(gpsLast.at) : '―';
        $('gps-station').textContent = S.station_name || '―';
        if (note) note.textContent = gpsError || '実GPS：端末の位置情報を表示し、サーバーへ送信しています。';
        return;
    }
    var pos = interpPos(u);
    $('gps-kind').textContent = 'シミュレーション';
    $('gps-area').textContent = S.station_name || '―';
    $('gps-coord').textContent = pos ? pos[0].toFixed(5) + ', ' + pos[1].toFixed(5) : '―';
    $('gps-acc').textContent = '―';
    $('gps-updated').textContent = clockOf(nowSrv());
    $('gps-station').textContent = S.station_name || '―';
    if (note) note.textContent = gpsError || 'シミュレーション位置：サーバー側の動態記録から表示しています。';
}

/* ================= 地図・全隊動態 ================= */
/* 他隊の状態色（正本 mobile.html の OTHER_COLOR と同じ固定値。テーマ変数では置き換えない。
   交通事故の活動不可は正本コンソールの凡例と同じ赤 #d92c2c） */
function otherColor(st) {
    return { enroute: '#58a6ff', onscene: '#ffb02e', searching: '#ffb02e', reported: '#ffb02e', returning: '#a371f7', accident: '#d92c2c' }[st] || '#8b9ca9';
}
function renderMap() {
    var u = S.unit, c = S.my_case;
    var pos = interpPos(u);
    if (pos && c && (u.status === 'enroute' || u.status === 'returning')) {
        var target = u.status === 'returning' ? pos : [c.prop_lat, c.prop_lng];
        $('dist-main').textContent = fmtDist(havKm(pos[0], pos[1], target[0], target[1]));
        $('dist-label').textContent = u.status === 'returning' ? '帰投中' : esc(c.prop_name);
        var remain = u.move_eta ? Math.max(0, Math.round(u.move_eta * (1 - unitProgress(u)) / 60)) : null;
        $('eta-main').textContent = remain != null ? '約' + remain + '分' : '―';
    } else {
        $('dist-main').textContent = '―';
        $('dist-label').textContent = u ? (STATE_LABEL[u.status] || '') : '待機中';
        $('eta-main').textContent = '―';
    }
    if (!window.L) return;
    var el = $('tmap'); if (!el) return;
    if (!tmap) {
        tmap = L.map('tmap').setView(pos || [35.68, 139.69], 14);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(tmap);
    }
    mapMarkers.forEach(function (m) { tmap.removeLayer(m); }); mapMarkers = [];
    var pin = function (latlng, cls, label) {
        var m = L.marker(latlng, { icon: L.divIcon({ className: '', html: '<div class="pin-dot ' + cls + '"></div>', iconSize: [18, 18], iconAnchor: [9, 9] }) }).addTo(tmap);
        if (label) m.bindTooltip(label);
        mapMarkers.push(m); return m;
    };
    /* 地図で選択（タップ／ホバー）したら状態も表示する（ブルーの指示） */
    if (pos) pin(pos, 'pin-me', u.label + '（' + (STATE_LABEL[u.status] || u.status) + '）');
    if (c) pin([c.prop_lat, c.prop_lng], 'pin-prop', c.prop_name + '（' + (CASE_STATE_LABEL[c.state] || c.state) + '）');
    /* 自隊の動態ライン: 道路ルートが取れている移動はその経路を実線で、直線は破線で引く
       （色は正本コンソールの移動ラインと同じ。交通事故は赤） */
    if (u && (u.status === 'enroute' || u.status === 'returning' || u.status === 'accident') && u.from_lat != null && u.to_lat != null) {
        var coords = (u.route && u.route.length >= 2) ? u.route : [[u.from_lat, u.from_lng], [u.to_lat, u.to_lng]];
        var isRoad = u.route_kind === 'road';
        var ln = L.polyline(coords, { color: u.status === 'accident' ? '#d92c2c' : u.status === 'returning' ? '#4d6376' : '#0da35e', weight: 3, dashArray: isRoad ? null : '6 5', opacity: 0.75 }).addTo(tmap);
        mapMarkers.push(ln);
    }
    (S.all_units || []).forEach(function (x) {
        if (u && x.id === u.id) return;
        var xp = interpPos(x);
        if (xp) {
            /* 他隊のピンは正本 mobile.html の otherPinIcon と同じく、状態色ドット（OTHER_COLOR）で出す */
            var m = L.marker(xp, { icon: L.divIcon({ className: '', html: '<div class="pin-dot" style="background:' + otherColor(x.status) + '"></div>', iconSize: [18, 18], iconAnchor: [9, 9] }) }).addTo(tmap);
            m.bindTooltip(x.label + '（' + (x.station_name || '') + '）' + ' ／ ' + (STATE_LABEL[x.status] || x.status));
            mapMarkers.push(m);
        }
    });
    if (followMe && pos) tmap.setView(pos);
    setTimeout(function () { if (tmap) tmap.invalidateSize(); }, 60);
}
function renderUnits() {
    var list = S.all_units || S.station_units || [];
    $('units-summary').textContent = list.length + ' 名';
    $('units-list').innerHTML = list.length ? list.map(function (x) {
        var cls = x.status === 'enroute' ? 'go' : (x.status === 'onscene' || x.status === 'searching' || x.status === 'reported') ? 'on' : (x.status === 'returning' ? 'ret' : '');
        /* ドット色は正本 mobile.html と同じ固定色: 他隊は OTHER_COLOR、自隊は待機中=#8b9ca9／活動中=#2fe08a */
        var dot = (S.unit && x.id === S.unit.id) ? (x.status === 'standby' ? '#8b9ca9' : x.status === 'accident' ? '#d92c2c' : '#2fe08a') : otherColor(x.status);
        return '<div class="u-row"><span class="u-dot" style="background:' + dot + '"></span><span class="u-name">' + esc(x.label) + '</span>' +
            '<span class="u-st ' + cls + '">' + esc(STATE_LABEL[x.status] || x.status) + '</span>' +
            '<span class="u-dest">' + esc(x.station_name || '') + ' ／ ' + (x.kind === 'human' ? '応援隊員' : '常勤隊員') + '</span>' +
            (S.unit && x.id === S.unit.id ? '<span class="u-me">自分</span>' : '') + '</div>';
    }).join('') : '<p class="empty">勤務中の隊員はいません。</p>';
}

/* ================= 活動履歴 ================= */
function renderHistory() {
    var c = S.my_case;
    var rl = $('reports-list');
    if (c && c.report) {
        rl.innerHTML = '<div class="h-row"><span class="h-time mono">' + (c.report.at ? hmOf(c.report.at) : '') + '</span>' +
            '<span style="font-weight:700">' + esc(c.prop_name) + '</span>' +
            '<span class="h-tag ' + (c.report.result === '異常あり' ? 'tag-dispatch' : (c.report.result === '誤報' ? 'tag-call' : 'tag-report')) + '">' + esc(c.report.result || '') + '</span>' +
            '<span>' + esc(c.report.summary || '') + '</span></div>';
    } else { rl.innerHTML = '<p class="empty">まだ報告はありません。</p>'; }
    var h = $('hist');
    if (c && c.signals && c.signals.length) {
        h.innerHTML = c.signals.map(function (s) {
            return '<div class="h-row"><span class="h-time mono">' + clockOf(s.at) + '</span><span>' + esc(s.text) + '</span></div>';
        }).join('');
    } else { h.innerHTML = '<p class="empty">まだ記録はありません。</p>'; }
    var wh = $('work-history');
    if (wh) {
        if (histLoading) { wh.innerHTML = '<p class="empty">取得中です。</p>'; }
        else if (!histData) { wh.innerHTML = '<p class="empty">勤務記録は取得できませんでした。</p>'; }
        else {
            var by = histData.by_result || {}, keys = Object.keys(by);
            var html = '';
            if (histData.shift_started_at) html += '<div class="kv"><span class="k">勤務開始</span><span class="v">' + esc(dateOf(histData.shift_started_at) + ' ' + hmOf(histData.shift_started_at)) + '</span></div>';
            html += '<div class="kv"><span class="k">結果別件数</span><span class="v">' +
                (keys.length ? keys.map(function (k) { return esc(k) + ' ' + by[k] + '件'; }).join(' ／ ') : '―') + '</span></div>';
            var items = histData.items || [];
            html += items.length ? items.map(function (x) {
                var res = (x.report && x.report.result) || '―';
                return '<div class="h-row" style="display:flex;gap:8px;padding:5px 0;border-bottom:1px solid var(--line-soft);font-size:13px"><span class="h-time mono" style="color:var(--ink-faint);flex:none">' + hmOf(x.created_at) + '</span>' +
                    '<span style="font-weight:700">' + esc(x.prop_name) + '</span>' +
                    '<span>' + esc(x.type_label) + '</span>' +
                    '<span>結果：' + esc(res) + '</span>' +
                    '<span>異常有無：' + esc(x.record_result || '―') + '</span>' +
                    (x.closed_at ? '<span>完了 ' + hmOf(x.closed_at) + '</span>' : '') + '</div>';
            }).join('') : '<p class="empty">自分の対応案件はまだありません。</p>';
            wh.innerHTML = html;
        }
    }
}
