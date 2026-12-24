/* 商用のチラシ配布の画面（mode=flyer）。案件ごとに、区域の予定部数・配った部数・投函しない場所を地図で扱う */
(() => {
  'use strict';
  const $ = s => document.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const n = x => Number(x || 0).toLocaleString();
  let P, AREAS, S = { jobs: [], job: 0, areas: {}, log: [], nopost: [], today: '' }, D = {}, sel = '', adding = false, map, ready = false;
  const who = $('#who');
  try { who.value = localStorage.getItem('kp_name') || ''; } catch (e) { }
  who.onchange = () => { try { localStorage.setItem('kp_name', who.value.trim()); } catch (e) { } };
  const needWho = () => { if (!who.value.trim()) { toast('下の「記録する人」に名前を入れてください'); who.focus(); } return who.value.trim(); };
  let tt; function toast(t) {
    let el = $('.toast'); if (!el) { el = document.createElement('div'); el.className = 'toast'; el.setAttribute('role', 'status'); document.body.append(el); }
    el.textContent = t; el.hidden = false; clearTimeout(tt); tt = setTimeout(() => { el.hidden = true; }, 2600);
  }
  async function api(a, body) {
    const q = body ? '' : '&job=' + S.job;
    const r = await fetch('?api=' + a + q, body ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-KP': '1' }, body: JSON.stringify({ job: S.job, ...body }) } : {});
    const j = await r.json().catch(() => ({ error: '通信に失敗しました' }));
    if (r.status === 401 && j.login) { login(); throw new Error('login'); }
    if (!r.ok) { toast(j.error || '保存できませんでした'); throw new Error(j.error); }
    return j;
  }
  const job = () => S.jobs.find(j => +j.id === +S.job);
  const cls = d => { const a = S.areas[d]; if (!a) return 'x'; if (!a.qty) return 'todo'; return a.plan && a.qty < a.plan ? 'part' : 'done'; };
  const LABEL = { x: '予定なし', todo: 'まだ', part: '途中', done: '配った' };

  function geo() { AREAS.features.forEach(f => { f.properties.c = cls(f.properties.d); }); return AREAS; }
  function noGeo() { return { type: 'FeatureCollection', features: S.nopost.map(x => ({ type: 'Feature', properties: { id: x.id, label: x.label }, geometry: { type: 'Point', coordinates: [+x.lon, +x.lat] } })) }; }
  function initMap() {
    const b = P.meta.bounds;
    map = new maplibregl.Map({ container: 'map', style: 'https://tiles.openfreemap.org/styles/positron', bounds: [[b[0], b[1]], [b[2], b[3]]], fitBoundsOptions: { padding: 20 }, maxZoom: 18, attributionControl: { compact: true } });
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-left');
    map.on('load', () => {
      map.addSource('areas', { type: 'geojson', data: geo() }); map.addSource('no', { type: 'geojson', data: noGeo() });
      map.addLayer({ id: 'area', type: 'fill', source: 'areas', paint: { 'fill-color': ['match', ['get', 'c'], 'done', '#1d4ed8', 'part', '#60a5fa', 'todo', '#f59e0b', '#ffffff'], 'fill-opacity': ['match', ['get', 'c'], 'x', 0.02, 0.4] } });
      map.addLayer({ id: 'line', type: 'line', source: 'areas', paint: { 'line-color': '#475569', 'line-width': 0.7, 'line-opacity': 0.6 } });
      map.addLayer({ id: 'sel', type: 'line', source: 'areas', filter: ['==', ['get', 'd'], ''], paint: { 'line-color': '#14213d', 'line-width': 3 } });
      map.addLayer({ id: 'no', type: 'circle', source: 'no', paint: { 'circle-radius': 7, 'circle-color': '#c2410c', 'circle-stroke-color': '#fff', 'circle-stroke-width': 2 } });
      map.on('click', e => {
        if (adding) { adding = false; $('#addno').textContent = '投函しない場所を足す'; return noForm(e.lngLat); }
        const p = map.queryRenderedFeatures([[e.point.x - 8, e.point.y - 8], [e.point.x + 8, e.point.y + 8]], { layers: ['no'] })[0];
        if (p) return noShow(p.properties.id);
        const a = map.queryRenderedFeatures(e.point, { layers: ['area'] })[0]; if (a) area(a.properties.d);
      });
      ready = true; paint();
    });
  }
  function paint() {
    const as = Object.values(S.areas), sum = k => as.reduce((t, a) => t + a[k], 0), planned = as.filter(a => a.plan);
    $('#st-qty').textContent = `${n(sum('qty'))} / ${n(sum('plan'))}`; $('#st-area').textContent = `${planned.filter(a => a.qty).length} / ${planned.length}`; $('#st-back').textContent = n(sum('back'));
    $('#job').innerHTML = S.jobs.map(j => `<option value="${j.id}" ${+j.id === +S.job ? 'selected' : ''}>${esc(j.client)}・${esc(j.title)}</option>`).join('') || '<option>案件がありません</option>';
    const j = job(); $('#report').hidden = $('#csv').hidden = !j;
    if (j) { $('#report').href = `report.php?job=${j.id}&t=${j.token}`; $('#csv').href = `?api=csv&job=${j.id}`; }
    if (ready) { map.getSource('areas').setData(geo()); map.getSource('no').setData(noGeo()); map.setFilter('sel', ['==', ['get', 'd'], sel]); }
    $('#list').innerHTML = `<table><thead><tr><th>区域</th><th>状態</th><th>世帯数</th><th>予定</th><th>配った部数</th><th>持ち帰り</th><th>最後の日</th></tr></thead><tbody>${Object.entries(S.areas).map(([d, a]) => `<tr class="go" data-d="${esc(d)}"><td>${esc(D[d]?.station)}</td><td>${LABEL[cls(d)]}</td><td class="n">${n(D[d]?.households)}</td><td class="n">${n(a.plan)}</td><td class="n">${n(a.qty)}</td><td class="n">${n(a.back)}</td><td>${esc(a.last || '—')}</td></tr>`).join('')}</tbody></table>`;
    $('#log').innerHTML = `<table><thead><tr><th>配った日</th><th>区域</th><th>部数</th><th>持ち帰り</th><th>記録した人</th><th>メモ</th></tr></thead><tbody>${S.log.map(r => `<tr><td>${esc(r.day)}</td><td>${esc(D[r.d]?.station)}</td><td class="n">${n(r.qty)}</td><td class="n">${n(r.back)}</td><td>${esc(r.who)}</td><td>${esc(r.memo)}</td></tr>`).join('')}</tbody></table>`;
  }
  const panel = $('#panel');
  function home() {
    sel = ''; const j = job();
    panel.innerHTML = j ? `<h3>${esc(j.title)}</h3><p class="meta">${esc(j.client)}<br>${esc(j.from_day)} 〜 ${esc(j.to_day)}</p><p class="hint">地図の区域を押すと、予定の部数と配った記録を入れられます。赤い点は投函しない場所です。</p>` : '<h3>案件がありません</h3><p class="hint">「案件を足す」から、お客様とチラシの名前、配る期間を入れてください。</p>';
    paint();
  }
  function area(d) {
    const x = D[d]; if (!x) return; sel = d; paint();
    const a = S.areas[d] || { plan: 0, qty: 0, back: 0 }, logs = S.log.filter(r => r.d === d);
    panel.innerHTML = `<h3>${esc(x.station)}</h3><p class="meta">2020年の国勢調査：${n(x.households)}世帯・${n(x.pop)}人</p>
      <p>${LABEL[cls(d)]}・配った <b>${n(a.qty)}部</b>／予定 ${n(a.plan)}部</p>
      <label for="a-plan">この案件の予定の部数（0で外す）</label><div class="row"><input id="a-plan" type="number" min="0" max="100000" step="10" inputmode="numeric" value="${a.plan || ''}" placeholder="${x.households}"><div class="acts" style="margin:0"><button id="a-planb">予定にする</button></div></div>
      <div class="row"><div><label for="a-day">配った日</label><input id="a-day" type="date" value="${esc(S.today)}" max="${esc(S.today)}"></div><div><label for="a-qty">配った部数</label><input id="a-qty" type="number" min="0" inputmode="numeric"></div></div>
      <div class="row"><div><label for="a-back">持ち帰った部数</label><input id="a-back" type="number" min="0" inputmode="numeric"></div><div><label for="a-memo">メモ（社内用）</label><input id="a-memo" maxlength="200"></div></div>
      <div class="acts"><button class="ok" id="a-save">配った記録をつける</button></div>
      <ul class="hist">${logs.map(r => `<li><span>${esc(r.day)}　${n(r.qty)}部${r.memo ? '：' + esc(r.memo) : ''}</span><span class="hint">${esc(r.who)}<button class="x" data-del="${r.id}" aria-label="この記録を取り消す">×</button></span></li>`).join('') || '<li class="hint">まだ記録はありません</li>'}</ul>`;
    $('#a-planb').onclick = async () => { S = await api('plan', { d, plan: $('#a-plan').value || x.households }); toast('予定にしました'); area(d); };
    $('#a-save').onclick = async () => { const w = needWho(); if (!w) return; S = await api('dist', { d, who: w, day: $('#a-day').value, qty: $('#a-qty').value || 0, back: $('#a-back').value || 0, memo: $('#a-memo').value }); toast('記録しました'); area(d); };
    panel.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => { const w = needWho(); if (!w || !confirm('この記録を取り消しますか？')) return; S = await api('dist_del', { id: +b.dataset.del, who: w }); area(d); });
  }
  function noForm(ll) {
    panel.innerHTML = `<h3>投函しない場所</h3><p class="meta">すべての案件の地図に出ます。住んでいる人の名前は書かないでください。</p><label for="n-l">場所の名前</label><input id="n-l" maxlength="60" placeholder="例：○○マンション"><label for="n-r">理由</label><input id="n-r" maxlength="200" placeholder="例：管理組合のはり紙で投函お断り"><div class="acts"><button class="ok" id="n-save">足す</button></div>`;
    $('#n-save').onclick = async () => { const w = needWho(); if (!w) return; S = await api('nopost', { lat: ll.lat, lon: ll.lng, label: $('#n-l').value, reason: $('#n-r').value, who: w }); toast('足しました'); home(); };
  }
  function noShow(id) {
    const x = S.nopost.find(v => +v.id === +id); if (!x) return;
    panel.innerHTML = `<h3>${esc(x.label)}</h3><p class="note">投函しない場所：${esc(x.reason || '理由の記録なし')}</p><p class="hint">${esc(x.who)}・${esc(x.at.slice(0, 10))}</p><div class="acts"><button class="ng" id="n-off">外す</button></div>`;
    $('#n-off').onclick = async () => { const w = needWho(); if (!w || !confirm('投函しない場所から外しますか？')) return; S = await api('nopost_off', { id: x.id, who: w }); home(); };
  }
  $('#addno').onclick = () => { adding = !adding; $('#addno').textContent = adding ? '地図の場所を押してください' : '投函しない場所を足す'; };
  $('#legend').innerHTML = [['#f59e0b', '予定・まだ'], ['#60a5fa', '途中'], ['#1d4ed8', '配った']].map(c => `<div><i class="sq" style="background:${c[0]}66"></i>${c[1]}</div>`).join('') + '<div><i style="background:#c2410c;border-color:#fff"></i>投函しない場所</div>';
  $('#job').onchange = async e => { S.job = +e.target.value; S = await api('state'); home(); };
  $('#newjob').onclick = () => {
    show('map');
    panel.innerHTML = `<h3>案件を足す</h3><label for="j-c">お客様</label><input id="j-c" maxlength="60"><label for="j-t">チラシの名前</label><input id="j-t" maxlength="60"><div class="row"><div><label for="j-f">配り始める日</label><input id="j-f" type="date" value="${esc(S.today)}"></div><div><label for="j-e">配り終える日</label><input id="j-e" type="date"></div></div><div class="acts"><button class="ok" id="j-save">足す</button></div>`;
    $('#j-save').onclick = async () => { S = await api('job', { client: $('#j-c').value, title: $('#j-t').value, from_day: $('#j-f').value, to_day: $('#j-e').value }); home(); };
  };
  function show(m) { ['map', 'list', 'log'].forEach(k => $('#m-' + k).setAttribute('aria-selected', String(k === m))); $('.work').hidden = m !== 'map'; $('#list').hidden = m !== 'list'; $('#log').hidden = m !== 'log'; if (m === 'map' && ready) map.resize(); }
  ['map', 'list', 'log'].forEach(k => { $('#m-' + k).onclick = () => show(k); });
  $('#list').onclick = e => { const t = e.target.closest('[data-d]'); if (t) { show('map'); area(t.dataset.d); const x = D[t.dataset.d]; map.flyTo({ center: [x.lon, x.lat], zoom: 15 }); } };
  function login() {
    $('.app').innerHTML = '<form class="login" id="login"><h3>合言葉</h3><input id="pass" type="password" autocomplete="current-password" style="width:100%;padding:8px;border:1px solid #dde3ea;border-radius:8px"><p><button class="btn" type="submit">入る</button></p></form>';
    $('#login').onsubmit = async e => { e.preventDefault(); const r = await fetch('?api=login', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-KP': '1' }, body: JSON.stringify({ pass: $('#pass').value }) }); if (r.ok) location.reload(); else toast(r.status === 429 ? '間違いが続いたので、10分ほど待ってください' : '合言葉が違います'); };
  }
  async function boot() {
    if (window.KP?.login) return login();
    [P, AREAS, S] = await Promise.all([fetch('data/places.json').then(r => r.json()), fetch('data/areas.geojson').then(r => r.json()), api('state')]);
    P.districts.forEach(x => { D[x.d] = x; }); home(); initMap();
    setInterval(async () => { if (document.hidden) return; try { S = await api('state'); paint(); } catch (e) { } }, 30000);
  }
  boot().catch(e => { if (e.message !== 'login') toast('読み込めませんでした。再読み込みしてください'); });
})();
