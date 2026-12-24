/* Kurage ポスティング記録 — 画面の動き。データは data/*.json、記録は ?api=... */
(() => {
  'use strict';
  const $ = s => document.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ST = { posted: '貼った', damaged: 'はがれ・破損', none: '未貼付' };
  let P = null, AREAS = null, S = { boards: {}, dist: {}, log: [], today: '' };
  let mode = 'board', sel = null, map = null, me = null, meMarker = null, ready = false;
  const D = {}, BY_D = {};

  /* ---------- 記録する人 ---------- */
  const who = $('#who');
  try { who.value = localStorage.getItem('kp_name') || ''; } catch (e) { /* 保存できない環境でも動く */ }
  who.addEventListener('change', () => { try { localStorage.setItem('kp_name', who.value.trim()); } catch (e) { } });
  const needWho = () => {
    if (who.value.trim()) return who.value.trim();
    toast('下の「記録する人」に名前を入れてください'); who.focus(); return '';
  };

  /* ---------- 通信 ---------- */
  async function api(a, body, q) {
    const url = '?api=' + a + (q ? '&' + new URLSearchParams(q) : '');
    const o = body ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-KP': '1' }, body: JSON.stringify(body) } : {};
    const r = await fetch(url, o);
    const j = await r.json().catch(() => ({ error: '通信に失敗しました' }));
    if (r.status === 401 && j.login) { showLogin(); throw new Error('login'); }
    if (!r.ok) { toast(j.error || '保存できませんでした'); throw new Error(j.error); }
    return j;
  }
  let tt = null;
  function toast(t) {
    let el = $('.toast'); if (!el) { el = document.createElement('div'); el.className = 'toast'; el.setAttribute('role', 'status'); document.body.append(el); }
    el.textContent = t; el.hidden = false; clearTimeout(tt); tt = setTimeout(() => { el.hidden = true; }, 2600);
  }

  /* ---------- 計算 ---------- */
  const km = (a, b) => {
    const R = 6371, r = Math.PI / 180, dLa = (b[1] - a[1]) * r, dLo = (b[0] - a[0]) * r;
    const x = Math.sin(dLa / 2) ** 2 + Math.cos(a[1] * r) * Math.cos(b[1] * r) * Math.sin(dLo / 2) ** 2;
    return 2 * R * Math.asin(Math.sqrt(x));
  };
  const fmtKm = k => k < 1 ? Math.round(k * 1000) + 'm' : k.toFixed(1) + 'km';
  const stn = x => x && x.station ? `（${esc(x.station)}）` : '';
  const st = id => (S.boards[id] || ['none'])[0];
  const todo = b => st(b.id) !== 'posted';
  function daysAgo(day) {
    if (!day || !S.today) return null;
    return Math.round((Date.parse(S.today) - Date.parse(day)) / 86400000);
  }
  function distClass(d) {
    const a = daysAgo(S.dist[d]?.last);
    if (a === null) return 'n';
    return a <= 7 ? 'w' : a <= 30 ? 'm' : 'o';
  }
  function boardClass(d) {
    const bs = BY_D[d] || []; const n = bs.filter(b => st(b.id) === 'posted').length;
    return !bs.length ? 'x' : n === bs.length ? 'done' : n ? 'part' : 'none';
  }

  /* ---------- 地図 ---------- */
  function boardsGeo() {
    return { type: 'FeatureCollection', features: P.boards.map(b => ({ type: 'Feature', properties: { id: b.id, s: st(b.id) }, geometry: { type: 'Point', coordinates: [b.lon, b.lat] } })) };
  }
  function areasGeo() {
    AREAS.features.forEach(f => { f.properties.dc = distClass(f.properties.d); f.properties.bc = boardClass(f.properties.d); });
    return AREAS;
  }
  function stationsGeo() {
    return { type: 'FeatureCollection', features: P.districts.filter(x => x.lon).map(x => ({ type: 'Feature', properties: { d: x.d }, geometry: { type: 'Point', coordinates: [x.lon, x.lat] } })) };
  }
  function cityBounds() {
    const bb = P.boards.reduce((a, b) => [Math.min(a[0], b.lon), Math.min(a[1], b.lat), Math.max(a[2], b.lon), Math.max(a[3], b.lat)], [999, 99, -999, -99]);
    return [[bb[0], bb[1]], [bb[2], bb[3]]];
  }
  function initMap() {
    map = new maplibregl.Map({ container: 'map', style: 'https://tiles.openfreemap.org/styles/positron', bounds: cityBounds(), fitBoundsOptions: { padding: 24 }, maxZoom: 18, attributionControl: { compact: true } });
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-left');
    map.on('load', () => {
      map.addSource('areas', { type: 'geojson', data: areasGeo() });
      map.addSource('boards', { type: 'geojson', data: boardsGeo() });
      map.addSource('stations', { type: 'geojson', data: stationsGeo() });
      map.addSource('route', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } });
      map.addLayer({ id: 'area-b', type: 'fill', source: 'areas', paint: { 'fill-color': ['match', ['get', 'bc'], 'done', '#047857', 'part', '#f59e0b', '#94a3b8'], 'fill-opacity': ['match', ['get', 'bc'], 'done', 0.22, 'part', 0.18, 0.06] } });
      map.addLayer({ id: 'area-d', type: 'fill', source: 'areas', layout: { visibility: 'none' }, paint: { 'fill-color': ['match', ['get', 'dc'], 'w', '#1d4ed8', 'm', '#60a5fa', 'o', '#cbd5e1', '#ffffff'], 'fill-opacity': ['match', ['get', 'dc'], 'w', 0.45, 'm', 0.3, 'o', 0.35, 0.02] } });
      map.addLayer({ id: 'area-line', type: 'line', source: 'areas', paint: { 'line-color': '#475569', 'line-width': 0.8, 'line-opacity': 0.6 } });
      map.addLayer({ id: 'area-sel', type: 'line', source: 'areas', filter: ['==', ['get', 'd'], ''], paint: { 'line-color': '#14213d', 'line-width': 3 } });
      map.addLayer({ id: 'route', type: 'line', source: 'route', paint: { 'line-color': '#1d4ed8', 'line-width': 3, 'line-dasharray': [2, 1.5] } });
      map.addLayer({ id: 'station-label', type: 'symbol', source: 'stations', layout: { 'text-field': ['get', 'd'], 'text-font': ['Noto Sans Bold'], 'text-size': 12, 'text-allow-overlap': false }, paint: { 'text-color': '#14213d', 'text-halo-color': '#fff', 'text-halo-width': 1.6 } });
      map.addLayer({ id: 'boards', type: 'circle', source: 'boards', paint: {
        'circle-radius': ['interpolate', ['linear'], ['zoom'], 10, 3, 13, 5.5, 16, 9],
        'circle-color': ['match', ['get', 's'], 'posted', '#047857', 'damaged', '#ea580c', '#ffffff'],
        'circle-stroke-color': ['match', ['get', 's'], 'posted', '#ffffff', '#14213d'], 'circle-stroke-width': 1.5 } });
      map.addLayer({ id: 'board-sel', type: 'circle', source: 'boards', filter: ['==', ['get', 'id'], ''], paint: { 'circle-radius': 14, 'circle-color': 'rgba(0,0,0,0)', 'circle-stroke-color': '#1d4ed8', 'circle-stroke-width': 3 } });
      map.addLayer({ id: 'board-label', type: 'symbol', source: 'boards', minzoom: 14.5, layout: { 'text-field': ['get', 'id'], 'text-font': ['Noto Sans Regular'], 'text-size': 11, 'text-offset': [0, 1.3], 'text-anchor': 'top' }, paint: { 'text-color': '#14213d', 'text-halo-color': '#fff', 'text-halo-width': 1.4 } });
      map.on('click', e => {
        const f = map.queryRenderedFeatures([[e.point.x - 8, e.point.y - 8], [e.point.x + 8, e.point.y + 8]], { layers: ['boards'] })[0];
        if (f) return selectBoard(f.properties.id);
        const a = map.queryRenderedFeatures(e.point, { layers: [mode === 'dist' ? 'area-d' : 'area-b'] })[0];
        if (a) return selectDistrict(a.properties.d);
      });
      map.on('mousemove', e => { map.getCanvas().style.cursor = map.queryRenderedFeatures(e.point, { layers: ['boards', 'area-b', 'area-d'] }).length ? 'pointer' : ''; });
      ready = true; paintMap(); setMode(mode);
    });
  }
  function paintMap() {
    if (!ready) return;
    map.getSource('boards').setData(boardsGeo());
    map.getSource('areas').setData(areasGeo());
    map.setFilter('board-sel', ['==', ['get', 'id'], sel && sel.t === 'b' ? sel.id : '']);
    const d = sel ? (sel.t === 'b' ? P.boards.find(b => b.id === sel.id)?.d : sel.t === 'd' ? sel.id : '') : '';
    map.setFilter('area-sel', ['==', ['get', 'd'], d || '']);
  }
  function setRoute(coords) { if (ready) map.getSource('route').setData({ type: 'FeatureCollection', features: coords && coords.length > 1 ? [{ type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: coords } }] : [] }); }

  /* ---------- 凡例・集計 ---------- */
  function legend() {
    $('#legend').innerHTML = mode === 'dist'
      ? '<div><i class="sq" style="background:rgba(29,78,216,.45)"></i>7日以内に配った</div><div><i class="sq" style="background:rgba(96,165,250,.3)"></i>30日以内</div><div><i class="sq" style="background:rgba(203,213,225,.6)"></i>それより前</div><div><i class="sq" style="background:#fff"></i>記録なし</div>'
      : '<div><i style="background:#fff"></i>未貼付</div><div><i style="background:#047857;border-color:#fff"></i>貼った</div><div><i style="background:#ea580c"></i>はがれ・破損</div>';
  }
  function stats() {
    const n = P.boards.length, p = P.boards.filter(b => st(b.id) === 'posted').length, dmg = P.boards.filter(b => st(b.id) === 'damaged').length;
    $('#st-posted').textContent = `${p} / ${n}（${Math.round(p / n * 100)}%）`;
    $('#st-damaged').textContent = dmg + 'か所';
    $('#st-dist').textContent = `${P.districts.filter(x => distClass(x.d) === 'w').length} / ${P.districts.length}`;
  }

  /* ---------- 右の欄 ---------- */
  const panel = $('#panel');
  function home() {
    sel = null; setRoute(null); paintMap();
    const worst = P.districts.map(x => ({ x, left: (BY_D[x.d] || []).filter(todo).length })).filter(o => o.left).sort((a, b) => b.left - a.left).slice(0, 6);
    const stale = P.districts.filter(x => ['n', 'o'].includes(distClass(x.d))).slice(0, 8);
    panel.innerHTML = mode === 'dist'
      ? `<h3>チラシ配布</h3><p class="meta">地図の区域を押すと、その投票区に配った日と部数を記録できます。</p>
         <p class="hint">30日以上配っていない・記録の無い投票区（${P.districts.filter(x => ['n', 'o'].includes(distClass(x.d))).length}区）</p>
         <ol class="rlist">${stale.map(x => `<li><button data-d="${x.d}">第${x.d}投票区${stn(x)}</button></li>`).join('')}</ol>`
      : `<h3>ポスター掲示場</h3><p class="meta">地図の点を押すと「貼った」を記録できます。区域を押すと、その投票区の掲示場の一覧と回る順が出ます。</p>
         <p class="hint">未貼付が多い投票区</p>
         <ol class="rlist">${worst.map(o => `<li><button data-d="${o.x.d}">第${o.x.d}投票区${stn(o.x)}残り${o.left}</button></li>`).join('') || '<li>すべて貼り終えました</li>'}</ol>`;
  }
  async function selectBoard(id, fly) {
    const b = P.boards.find(x => x.id === id); if (!b) return;
    sel = { t: 'b', id }; paintMap();
    if (fly) map.flyTo({ center: [b.lon, b.lat], zoom: Math.max(map.getZoom(), 15.5) });
    const s = S.boards[id] || ['none', '', '', ''], dd = D[b.d] || {};
    const dist = me ? `・今の場所から${fmtKm(km(me, [b.lon, b.lat]))}` : '';
    panel.innerHTML = `<h3>掲示場 ${esc(b.id)}</h3>
      <p class="meta">${esc(b.name)}<br>${esc(b.addr)}<br>第${esc(b.d)}投票区${stn(dd)}${dist}</p>
      <p><span class="badge ${s[0]}">${ST[s[0]]}</span> ${s[1] ? `<span class="hint">${esc(s[1])}・${esc(s[2].slice(5, 16).replace('-', '/'))}</span>` : ''}</p>
      ${s[3] ? `<p class="note">${esc(s[3])}</p>` : ''}${b.note ? `<p class="note">市の備考：${esc(b.note)}</p>` : ''}
      <label for="b-memo">メモ（任意）</label><input id="b-memo" maxlength="200" placeholder="例：右下が少しはがれ">
      <div class="acts"><button class="ok" data-s="posted">貼った</button><button class="ng" data-s="damaged">はがれ・破損</button><button data-s="none">未貼付に戻す</button></div>
      <p class="hint"><a href="https://www.google.com/maps/dir/?api=1&destination=${b.lat},${b.lon}" target="_blank" rel="noopener">ここまでの道順（Googleマップ）</a>・<button class="b" data-d="${esc(b.d)}">第${esc(b.d)}投票区を見る</button></p>
      <p class="hint">この掲示場の記録</p><ul class="hist" id="b-hist"><li>読み込み中…</li></ul>`;
    panel.querySelectorAll('.acts button').forEach(btn => btn.onclick = async () => {
      const w = needWho(); if (!w) return;
      S = await api('board', { id, status: btn.dataset.s, who: w, memo: $('#b-memo').value });
      toast(`掲示場 ${id} を「${ST[btn.dataset.s]}」にしました`); refreshAll(); selectBoard(id);
    });
    const j = await api('board_log', null, { id });
    const h = $('#b-hist'); if (h && sel?.id === id) h.innerHTML = j.log.map(r => `<li><span>${ST[r.status]}${r.memo ? '：' + esc(r.memo) : ''}</span><span class="hint">${esc(r.who)} ${esc(r.at.slice(5, 16))}</span></li>`).join('') || '<li class="hint">まだ記録はありません</li>';
  }
  async function selectDistrict(d, fly) {
    const x = D[d]; if (!x) return;
    sel = { t: 'd', id: d }; setRoute(null); paintMap();
    const bs = BY_D[d] || [];
    if (fly && bs.length) {
      const bb = bs.reduce((a, b) => [Math.min(a[0], b.lon), Math.min(a[1], b.lat), Math.max(a[2], b.lon), Math.max(a[3], b.lat)], [999, 99, -999, -99]);
      map.fitBounds([[bb[0], bb[1]], [bb[2], bb[3]]], { padding: 60, maxZoom: 16 });
    }
    const area = x.has_area ? '' : '<p class="note">この投票区は、市のデータに区域の形がありません（掲示場と投票所は載っています）。</p>';
    if (mode === 'dist') {
      const ds = S.dist[d], a = daysAgo(ds?.last);
      panel.innerHTML = `<h3>第${esc(d)}投票区</h3><p class="meta">${x.station ? '投票所：' + esc(x.station) : ''}</p>${area}
        <p>${ds ? `最後に配った日 <b>${esc(ds.last)}</b>（${a === 0 ? '今日' : a + '日前'}）・累計 <b>${ds.qty.toLocaleString()}部</b>（${ds.n}回）` : '<span class="hint">まだ配った記録はありません</span>'}</p>
        <div class="row"><div><label for="d-day">配った日</label><input id="d-day" type="date" value="${esc(S.today)}" max="${esc(S.today)}"></div>
        <div><label for="d-qty">部数</label><input id="d-qty" type="number" min="0" max="100000" step="10" inputmode="numeric" placeholder="300"></div></div>
        <label for="d-memo">メモ（任意）</label><input id="d-memo" maxlength="200" placeholder="例：団地の集合ポストは管理人の許可あり">
        <div class="acts"><button class="ok" id="d-save">配った記録をつける</button></div>
        <p class="hint">この投票区の記録</p><ul class="hist" id="d-hist"><li>読み込み中…</li></ul>`;
      $('#d-save').onclick = async () => {
        const w = needWho(); if (!w) return;
        S = await api('dist', { d, day: $('#d-day').value, qty: $('#d-qty').value || 0, who: w, memo: $('#d-memo').value });
        toast(`第${d}投票区に記録しました`); refreshAll(); selectDistrict(d);
      };
      const j = await api('dist_log', null, { d });
      const h = $('#d-hist'); if (!h || sel?.id !== d) return;
      h.innerHTML = j.log.map(r => `<li><span>${esc(r.day)}　${Number(r.qty).toLocaleString()}部${r.memo ? '：' + esc(r.memo) : ''}</span><span class="hint">${esc(r.who)}<button class="x" data-del="${r.id}" aria-label="この記録を消す">×</button></span></li>`).join('') || '<li class="hint">まだ記録はありません</li>';
      h.querySelectorAll('[data-del]').forEach(btn => btn.onclick = async () => {
        const w = needWho(); if (!w || !confirm('この配布の記録を消しますか？')) return;
        S = await api('dist_del', { id: Number(btn.dataset.del), who: w }); refreshAll(); selectDistrict(d);
      });
      return;
    }
    const done = bs.filter(b => st(b.id) === 'posted').length;
    panel.innerHTML = `<h3>第${esc(d)}投票区</h3><p class="meta">${x.station ? '投票所：' + esc(x.station) + '・' : ''}掲示場 ${bs.length}か所</p>${area}
      <p><span class="bar"><i style="width:${bs.length ? Math.round(done / bs.length * 100) : 0}%"></i></span>貼付済 <b>${done} / ${bs.length}</b></p>
      <div class="acts"><button class="ok" id="d-route" ${done === bs.length ? 'disabled' : ''}>未貼付を回る順を引く</button></div>
      <p class="hint" id="d-route-note"></p>
      <ol class="rlist" id="d-boards">${bs.map(b => `<li><button data-b="${esc(b.id)}">${esc(b.id)} ${esc(b.name)}</button> <span class="badge ${st(b.id)}">${ST[st(b.id)]}</span></li>`).join('')}</ol>`;
    $('#d-route').onclick = () => drawRoute(d);
  }
  /** 近い順につなぐだけの回る順（直線距離）。出発点は今の場所、無ければ投票所 */
  function drawRoute(d) {
    const x = D[d], left = (BY_D[d] || []).filter(todo);
    let cur = me || (x.lon ? [x.lon, x.lat] : [left[0].lon, left[0].lat]);
    const from = me ? '今の場所' : '投票所（' + x.station + '）';
    const order = [], pool = left.slice(), coords = [cur]; let total = 0;
    while (pool.length) {
      let bi = 0, bd = Infinity;
      pool.forEach((b, i) => { const k = km(cur, [b.lon, b.lat]); if (k < bd) { bd = k; bi = i; } });
      const b = pool.splice(bi, 1)[0]; order.push(b); total += bd; cur = [b.lon, b.lat]; coords.push(cur);
    }
    setRoute(coords);
    $('#d-route-note').textContent = `${from}から近い順に${order.length}か所・直線で約${fmtKm(total)}`;
    $('#d-boards').innerHTML = order.map(b => `<li><button data-b="${esc(b.id)}">${esc(b.id)} ${esc(b.name)}</button> <span class="badge ${st(b.id)}">${ST[st(b.id)]}</span></li>`).join('');
  }
  panel.addEventListener('click', e => {
    const t = e.target.closest('[data-b],[data-d]'); if (!t) return;
    if (t.dataset.b) selectBoard(t.dataset.b, true); else selectDistrict(t.dataset.d, true);
  });

  /* ---------- 近くの未貼付 ---------- */
  $('#near').onclick = () => {
    const show = (pos, real) => {
      me = pos;
      if (real) { if (!meMarker) meMarker = new maplibregl.Marker({ color: '#1d4ed8' }); meMarker.setLngLat(pos).addTo(map); }
      const near = P.boards.filter(todo).map(b => ({ b, k: km(pos, [b.lon, b.lat]) })).sort((a, b) => a.k - b.k).slice(0, 5);
      if (mode !== 'board') setMode('board');
      sel = null; setRoute(null); paintMap();
      panel.innerHTML = `<h3>近くの未貼付</h3><p class="meta">${real ? '今の場所' : '位置が取れなかったので、地図の中心'}から近い順（直線距離）</p>
        <ol class="rlist">${near.map(o => `<li><button data-b="${esc(o.b.id)}">${esc(o.b.id)} ${esc(o.b.name)}</button>　${fmtKm(o.k)}</li>`).join('') || '<li>未貼付の掲示場はありません</li>'}</ol>`;
      if (near[0]) map.fitBounds(near.reduce((bb, o) => bb.extend([o.b.lon, o.b.lat]), new maplibregl.LngLatBounds(pos, pos)), { padding: 60, maxZoom: 16 });
    };
    const c = map.getCenter();
    if (!navigator.geolocation) return show([c.lng, c.lat], false);
    navigator.geolocation.getCurrentPosition(p => show([p.coords.longitude, p.coords.latitude], true), () => show([c.lng, c.lat], false), { enableHighAccuracy: true, timeout: 8000 });
  };

  /* ---------- 一覧・最近の記録 ---------- */
  function renderList() {
    $('#list').innerHTML = `<table><thead><tr><th>投票区</th><th>投票所</th><th>ポスター（貼付済／掲示場）</th><th>はがれ</th><th>最後に配った日</th><th>配った部数</th></tr></thead><tbody>${P.districts.map(x => {
      const bs = BY_D[x.d] || [], p = bs.filter(b => st(b.id) === 'posted').length, g = bs.filter(b => st(b.id) === 'damaged').length, ds = S.dist[x.d];
      return `<tr class="go" data-d="${x.d}"><td>第${x.d}</td><td>${esc(x.station)}</td><td><span class="bar"><i style="width:${bs.length ? Math.round(p / bs.length * 100) : 0}%"></i></span>${p} / ${bs.length}</td><td class="n">${g || ''}</td><td>${ds ? esc(ds.last) : '—'}</td><td class="n">${ds ? ds.qty.toLocaleString() : ''}</td></tr>`;
    }).join('')}</tbody></table>`;
  }
  $('#list').addEventListener('click', e => { const tr = e.target.closest('tr[data-d]'); if (tr) { setMode('board'); selectDistrict(tr.dataset.d, true); } });
  function renderLog() {
    $('#log').innerHTML = `<table><thead><tr><th>日時</th><th>記録</th><th>人</th><th>メモ</th></tr></thead><tbody>${S.log.map(r => `<tr><td>${esc(r.at.slice(5, 16))}</td><td>${r.k === 'b' ? `掲示場 ${esc(r.ref)}：${ST[r.status] || esc(r.status)}` : `第${esc(r.ref)}投票区にチラシ ${Number(r.status).toLocaleString()}部`}</td><td>${esc(r.who)}</td><td>${esc(r.memo)}</td></tr>`).join('')}</tbody></table>`;
  }

  /* ---------- 切り替え ---------- */
  const tabs = { board: '#m-board', dist: '#m-dist', list: '#m-list', log: '#m-log' };
  function setMode(m) {
    mode = m;
    Object.entries(tabs).forEach(([k, s]) => $(s).setAttribute('aria-selected', String(k === m)));
    const onMap = m === 'board' || m === 'dist';
    $('.work').hidden = !onMap; $('#list').hidden = m !== 'list'; $('#log').hidden = m !== 'log';
    if (m === 'list') renderList();
    if (m === 'log') renderLog();
    if (onMap && ready) {
      map.setLayoutProperty('area-b', 'visibility', m === 'board' ? 'visible' : 'none');
      map.setLayoutProperty('area-d', 'visibility', m === 'dist' ? 'visible' : 'none');
      map.setLayoutProperty('boards', 'visibility', m === 'board' ? 'visible' : 'none');
      map.setLayoutProperty('board-label', 'visibility', m === 'board' ? 'visible' : 'none');
      map.resize();
      if (m === 'dist' && sel?.t !== 'd') { sel = null; map.fitBounds(cityBounds(), { padding: 24 }); }
      $('#near').hidden = m !== 'board';
      legend();
      if (sel?.t === 'd') selectDistrict(sel.id); else if (sel?.t === 'b' && m === 'board') selectBoard(sel.id); else home();
    }
  }
  Object.entries(tabs).forEach(([k, s]) => { $(s).onclick = () => setMode(k); });

  function refreshAll() { stats(); paintMap(); if (mode === 'list') renderList(); if (mode === 'log') renderLog(); }

  /* ---------- 合言葉 ---------- */
  function showLogin() {
    $('.app').innerHTML = `<form class="login" id="login"><h3>合言葉</h3><p class="hint">チームの合言葉を入れてください。</p><input id="pass" type="password" autocomplete="current-password" style="width:100%;padding:8px;border:1px solid #dde3ea;border-radius:8px"><p><button class="btn" type="submit">入る</button></p></form>`;
    $('#login').onsubmit = async e => {
      e.preventDefault();
      const r = await fetch('?api=login', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-KP': '1' }, body: JSON.stringify({ pass: $('#pass').value }) });
      if (r.ok) location.reload(); else toast(r.status === 429 ? '間違いが続いたので、10分ほど待ってください' : '合言葉が違います');
    };
  }

  /* ---------- 起動 ---------- */
  async function boot() {
    if (window.KP?.login) return showLogin();
    const [p, a, s] = await Promise.all([fetch('data/places.json').then(r => r.json()), fetch('data/areas.geojson').then(r => r.json()), api('state')]);
    P = p; AREAS = a; S = s;
    P.districts.forEach(x => { D[x.d] = x; BY_D[x.d] = []; });
    P.boards.forEach(b => (BY_D[b.d] = BY_D[b.d] || []).push(b));
    stats(); legend(); home(); initMap();
    // 手分けしている仲間の記録を取り込む
    setInterval(async () => { if (document.hidden) return; try { S = await api('state'); refreshAll(); } catch (e) { } }, 30000);
  }
  boot().catch(e => { if (e.message !== 'login') toast('読み込めませんでした。再読み込みしてください'); });
})();
