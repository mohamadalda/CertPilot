/* global $, bootstrap, Chart */
(() => {
  'use strict';
  const csrf = document.querySelector('meta[name=csrf-token]')?.content;
  const role = document.body.dataset.role || '';
  const admin = role === 'admin', operate = admin || role === 'operator';
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  async function api(url, method = 'GET', body) {
    const opt = { method, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, credentials: 'same-origin' };
    if (body instanceof FormData) opt.body = body;
    else if (body) { opt.body = JSON.stringify(body); opt.headers['Content-Type'] = 'application/json'; }
    const r = await fetch(url, opt);
    const data = await r.json().catch(() => ({}));
    if (r.status === 401 || r.status === 419) { location.href = '/login'; throw new Error('Sesi berakhir'); }
    if (!r.ok) throw Object.assign(new Error(data.message || `Permintaan gagal (HTTP ${r.status})`), { errors: data.errors });
    return data;
  }
  function toast(msg, bad) {
    const el = document.createElement('div');
    el.className = `toast align-items-center text-bg-${bad ? 'danger' : 'dark'} border-0`;
    el.setAttribute('role', bad ? 'alert' : 'status');
    el.innerHTML = `<div class="d-flex"><div class="toast-body">${esc(msg)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Tutup"></button></div>`;
    document.getElementById('toasts').append(el);
    new bootstrap.Toast(el, { delay: bad ? 9000 : 4000 }).show();
  }
  function done(d) {
    if (d.message) sessionStorage.setItem('toast', d.message);
    if (d.redirect) return void (location.href = d.redirect);
    if (d.reload) return void location.reload();
    sessionStorage.removeItem('toast');
    if (d.message) toast(d.message);
    $('table[data-table]').each(function () { $(this).DataTable().ajax.reload(null, false); });
  }
  const kept = sessionStorage.getItem('toast');
  if (kept) { sessionStorage.removeItem('toast'); toast(kept); }

  const ICON = { ok: 'check-circle-fill', warn: 'exclamation-triangle-fill', bad: 'x-octagon-fill', run: 'arrow-repeat', off: 'dash-circle' };
  const st = (kind, text) => `<span class="st st-${kind}"><i class="bi bi-${ICON[kind]}" aria-hidden="true"></i>${esc(text)}</span>`;
  const KIND = { success: 'ok', failed: 'bad', rolled_back: 'warn', partial: 'warn', running: 'run', approved: 'run', pending: 'off', draft: 'off', cancelled: 'off' };
  const left = (d, days) => (d ? st(days < 0 ? 'bad' : days <= 14 ? 'bad' : days <= 30 ? 'warn' : 'ok', `${d} (${days < 0 ? 'kedaluwarsa' : days + ' hari'})`) : '-');
  const link = (href, text) => `<a href="${href}">${esc(text)}</a>`;
  const btn = (icon, label, attrs) => `<button type="button" class="btn btn-sm btn-outline-secondary" title="${label}" aria-label="${label}" ${attrs}><i class="bi bi-${icon}"></i></button>`;
  const crud = (base, extra = '') => (d) => `<div class="d-flex gap-1 justify-content-end">${extra && extra(d)}${btn('pencil', 'Ubah', `data-edit="/${base}/${d.id}"`)}${btn('trash', 'Hapus', `data-action="/${base}/${d.id}" data-method="DELETE" data-confirm="Hapus ${esc(d.name)}?"`)}</div>`;
  const c = (data, render) => ({ data: typeof data === 'string' ? data : null, orderable: !!data && data !== true, render: (v, t, row) => (render ? render(row) : esc(v)) });
  const act = (render) => ({ data: null, orderable: false, className: 'text-end', render: (v, t, row) => render(row) });

  const TABLES = {
    servers: [c('name', (d) => link(`/servers/${d.id}`, d.name)), c('host'), c('os', (d) => (d.os === 'linux' ? 'Linux' : 'Windows')), c(true, (d) => esc(d.groups.join(', ') || '-')),
      c(true, (d) => st(d.error ? 'bad' : d.ready ? 'ok' : 'warn', d.error ? 'Galat koneksi' : d.state)), c('detected', (d) => (d.detected ? `${d.services} service, ${esc(d.detected)}` : '-')),
      ...(admin ? [act(crud('servers'))] : [])],
    certificates: [c('name', (d) => link(`/certificates/${d.id}`, d.name)), c('common_name', (d) => esc(d.common_name) + (d.sans > 1 ? ` <span class="muted">+${d.sans - 1}</span>` : '')), c('issuer'), c('not_after', (d) => left(d.not_after, d.days)),
      act((d) => (operate ? btn('trash', 'Hapus', `data-action="/certificates/${d.id}" data-method="DELETE" data-confirm="Hapus sertifikat ${esc(d.name)}?"`) : ''))],
    deployments: [c('id', (d) => link(`/deployments/${d.id}`, `#${d.id}`)), c(true, (d) => esc(d.certificate)), c(true, (d) => esc(d.type)), c('status', (d) => st(KIND[d.status], d.label)), c('scheduled', (d) => esc(d.scheduled || '-')), c(true, (d) => d.servers), c('created', (d) => `${esc(d.created)}<div class="muted small">${esc(d.by)}</div>`)],
    endpoints: [c('domain'), c('host', (d) => esc(d.host) + (d.server ? `<div class="muted small">${esc(d.server)}</div>` : '')), c('common_name', (d) => esc(d.common_name || '-')), c('not_after', (d) => left(d.not_after, d.days)),
      c('status', (d) => (d.status === 'ok' ? st('ok', 'Aktif') : d.status === 'error' ? `${st('bad', 'Gagal')}<div class="muted small">${esc(d.error)}</div>` : st('off', 'Belum diperiksa'))), c('checked', (d) => esc(d.checked || '-')),
      act((d) => (operate ? `<div class="d-flex gap-1 justify-content-end">${btn('arrow-clockwise', 'Periksa sekarang', `data-action="/endpoints/${d.id}/check"`)}${btn('trash', 'Hapus', `data-action="/endpoints/${d.id}" data-method="DELETE" data-confirm="Hapus ${esc(d.domain)} dari pemantauan?"`)}</div>` : ''))],
    groups: [c('name'), c('description'), c('servers_count'), act(crud('groups'))],
    credentials: [c('name'), c('type', (d) => (d.type === 'key' ? 'SSH key' : 'Password')), c('username'), c('servers_count'), act(crud('credentials'))],
    users: [c('name'), c('email'), c('role'), c('active', (d) => (d.active ? st('ok', 'Aktif') : st('off', 'Nonaktif'))), c(true, (d) => (d.totp ? st('ok', 'Terdaftar') : st('warn', 'Belum'))),
      act(crud('users', (d) => btn('shield-x', 'Reset 2FA', `data-action="/users/${d.id}/reset-2fa" data-confirm="Reset 2FA ${esc(d.name)}?"`)))],
    templates: [c('name'), c('os', (d) => (d.os === 'linux' ? 'Linux' : 'Windows')), c('port'), c('source', (d) => (d.source === 'ai' ? 'Draf AI' : 'Admin')), c('status', (d) => (d.status === 'approved' ? st('ok', 'Disetujui') : st('warn', 'Draf'))),
      act(crud('templates', (d) => (d.status === 'draft' ? btn('check-lg', 'Setujui', `data-action="/templates/${d.id}/approve?hash=${esc(d.hash)}" data-confirm="${esc(`Setujui template ${d.name}?\n\nFile:\n${d.files}\n\nPerintah tes:\n${d.test_command}\n\nPerintah reload:\n${d.reload_command}\n\nKedua perintah dijalankan sebagai root/administrator di server.`)}"`) : '')))],
    audit: [c('at'), c('actor'), c('action', (d) => `<code>${esc(d.action)}</code>`), c('subject', (d) => `${esc(d.subject)}<div class="muted small">${esc(d.meta)}</div>`), c('ip')],
  };
  $('table[data-table]').each(function () {
    const key = this.dataset.table;
    $(this).DataTable({
      serverSide: true, processing: true, pageLength: 25, order: [], columns: TABLES[key],
      ajax: { url: `/${key}/data`, data: (d) => { const g = document.getElementById('filter-group'); if (g) d.group = g.value; } },
      language: { search: 'Cari', lengthMenu: '_MENU_ per halaman', info: '_START_ sampai _END_ dari _TOTAL_', infoEmpty: 'Tidak ada data', infoFiltered: '(dari _MAX_)', zeroRecords: this.dataset.empty || 'Tidak ada data', emptyTable: this.dataset.empty || 'Belum ada data', processing: 'Memuat' },
    });
  });
  document.getElementById('filter-group')?.addEventListener('change', () => $('table[data-table]').DataTable().ajax.reload());

  // ---- formulir AJAX
  async function busy(el, fn) {
    const html = el?.innerHTML;
    if (el) { el.disabled = true; el.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ' + (el.dataset.busy || ''); }
    try { return await fn(); } finally { if (el) { el.disabled = false; el.innerHTML = html; } }
  }
  function showErrors(form, e) {
    form.querySelectorAll('.is-invalid').forEach((x) => x.classList.remove('is-invalid'));
    const box = form.querySelector('.form-error');
    const msgs = e.errors ? Object.values(e.errors).flat() : [e.message];
    for (const k of Object.keys(e.errors || {})) form.querySelector(`[name="${k.split('.')[0]}"],[name="${k.split('.')[0]}[]"]`)?.classList.add('is-invalid');
    if (box) { box.innerHTML = msgs.map((m) => `<div>${esc(m)}</div>`).join(''); box.hidden = false; } else toast(msgs[0], true);
  }
  document.addEventListener('submit', async (ev) => {
    const f = ev.target;
    if (!f.matches('form[data-ajax]')) return;
    ev.preventDefault();
    const fd = new FormData(f);
    f.querySelectorAll('input[type=checkbox][data-bool]').forEach((x) => fd.set(x.name, x.checked ? '1' : '0'));
    if (f.dataset.id) fd.set('_method', 'PUT');
    try {
      const d = await busy(f.querySelector('[type=submit]'), () => api(f.dataset.ajax + (f.dataset.id ? '/' + f.dataset.id : ''), 'POST', fd));
      bootstrap.Modal.getInstance(f.closest('.modal'))?.hide();
      done(d);
    } catch (e) { showErrors(f, e); }
  });
  function toggles(f) {
    f.querySelectorAll('[data-when]').forEach((x) => {
      const [n, v] = x.dataset.when.split('=');
      x.hidden = f.elements[n]?.value !== v;
    });
  }
  document.addEventListener('change', (ev) => {
    const f = ev.target.form;
    if (!f) return;
    toggles(f);
    if (ev.target.name === 'os' && f.elements.port && !f.dataset.id && ['22', '5986', ''].includes(f.elements.port.value) && f.dataset.ajax === '/servers') f.elements.port.value = ev.target.value === 'windows' ? 5986 : 22;
  });
  document.querySelectorAll('form').forEach(toggles);
  function openForm(modal, data) {
    const f = modal.querySelector('form');
    f.reset(); delete f.dataset.id;
    f.querySelectorAll('.is-invalid').forEach((x) => x.classList.remove('is-invalid'));
    const box = f.querySelector('.form-error'); if (box) box.hidden = true;
    const t = modal.querySelector('.modal-title');
    t.dataset.add ??= t.textContent;
    t.textContent = data ? t.dataset.edit || 'Ubah' : t.dataset.add;
    if (data) {
      f.dataset.id = data.id;
      for (const [k, v] of Object.entries(data)) {
        const el = f.elements[k] || f.elements[k + '[]'];
        if (!el) continue;
        if (el.type === 'checkbox') el.checked = !!v;
        else if (el.multiple) [...el.options].forEach((o) => { o.selected = v.map(String).includes(o.value); });
        else el.value = v ?? '';
      }
    }
    toggles(f);
    bootstrap.Modal.getOrCreateInstance(modal).show();
  }
  document.addEventListener('click', async (ev) => {
    const b = ev.target.closest('[data-add],[data-edit],[data-action],[data-hostkey],[data-map]');
    if (!b) return;
    if (b.dataset.add !== undefined) return openForm(document.getElementById(b.dataset.add || 'modal-form'));
    try {
      if (b.dataset.edit && b.tagName === 'BUTTON') return openForm(document.getElementById('modal-form'), await busy(b, () => api(b.dataset.edit + '/edit')));
      if (b.dataset.action) {
        if (b.dataset.confirm && !confirm(b.dataset.confirm)) return;
        return done(await busy(b, () => api(b.dataset.action, b.dataset.method || 'POST')));
      }
      if (b.dataset.hostkey) {
        const k = await busy(b, () => api(b.dataset.hostkey + '/host-key', 'POST'));
        const msg = `${k.changed ? 'PERHATIAN: identitas server BERUBAH dari yang tersimpan.\n\n' : ''}Cocokkan sidik ini dengan yang terlihat langsung di server:\n\n${k.type}\n${k.fingerprint}\n\nApakah cocok?`;
        if (confirm(msg)) done(await api(b.dataset.hostkey + '/trust', 'POST', { fingerprint: k.fingerprint }));
        return;
      }
      if (b.dataset.map) {
        const d = await busy(b, () => api(b.dataset.map, 'POST'));
        document.getElementById('map-result').innerHTML = d.items.map((i) => `<p class="mb-1">Port ${esc(i.port)}: <b>${esc(i.adapter)}</b>. ${esc(i.reason)}</p>`).join('') || '<p>AI tidak menemukan pemetaan.</p>';
      }
    } catch (e) { toast(e.message, true); }
  });

  // ---- diagram batang dashboard
  document.querySelectorAll('canvas[data-chart]').forEach((cv) => {
    const d = JSON.parse(cv.dataset.chart);
    const max = Math.max(1, ...Object.values(d));
    new Chart(cv, {
      type: 'bar',
      data: { labels: Object.keys(d), datasets: [{ label: cv.dataset.label, data: Object.values(d), backgroundColor: '#2a78d6', maxBarThickness: 36, borderRadius: { topLeft: 4, topRight: 4 } }] },
      options: { maintainAspectRatio: false, animation: false, plugins: { legend: { display: false } }, interaction: { mode: 'index', intersect: false },
        scales: { x: { grid: { display: false }, border: { color: '#c2c2c2' } }, y: { beginAtZero: true, suggestedMax: max + 1, ticks: { precision: 0 }, grid: { color: '#e7e7e7' }, border: { display: false } } } },
    });
  });

  // ---- penyusunan deployment
  const wiz = document.getElementById('wizard');
  if (wiz) {
    const box = document.getElementById('candidates');
    const checked = () => [...wiz.querySelectorAll('input[name=server]:checked')].map((x) => +x.value);
    wiz.querySelectorAll('[data-group]').forEach((b) => b.addEventListener('click', () => {
      const ids = JSON.parse(b.dataset.group);
      wiz.querySelectorAll('input[name=server]').forEach((x) => { if (ids.includes(+x.value)) x.checked = true; });
    }));
    const siteRow = (s) => {
      const state = s.manual ? st('warn', s.reason) : s.same ? st('ok', 'Sudah memakai sertifikat ini') : s.match ? st('ok', 'Domain cocok') : st('off', 'Domain tidak cocok');
      const un = s.match && s.uncovered.length ? `<div>${st('warn', 'Tidak tercakup: ' + s.uncovered.join(', '))}</div>` : '';
      return `<tr><td><input class="form-check-input site" type="checkbox" value="${s.id}" aria-label="Pilih ${esc(s.service_key)} port ${esc(s.port)}" ${s.match && !s.manual && !s.same ? 'checked' : ''} ${s.manual ? 'disabled' : ''}></td>
        <td><b>${esc(s.service_key)}</b> port ${esc(s.port)}<div class="muted">${esc(s.domains.join(', ') || 'tanpa nama domain')}</div></td>
        <td>${s.files.map((f) => `<div><code>${esc(f.path)}</code> <span class="muted">${esc(f.role)}</span></div>`).join('')}</td>
        <td>${s.current ? `${esc(s.current.common_name)}<div class="muted">s.d. ${esc(s.current.not_after.slice(0, 10))}</div>` : '-'}</td><td>${state}${un}</td></tr>`;
    };
    document.getElementById('load').addEventListener('click', async (ev) => {
      if (!checked().length) return toast('Pilih minimal satu server', true);
      try {
        const d = await busy(ev.currentTarget, () => api('/deployments/candidates', 'POST', { certificate_id: +wiz.elements.certificate_id.value, servers: checked() }));
        box.innerHTML = d.servers.map((s) => `<section class="panel mb-3" data-server="${s.id}"><div class="d-flex justify-content-between align-items-center mb-2"><h2 class="m-0">${esc(s.name)}</h2>
          <label class="form-check m-0"><input class="form-check-input" type="radio" name="canary" value="${s.id}"> Server percobaan</label></div>
          ${s.blocker ? st('warn', s.blocker + '. Buka halaman server untuk menyelesaikannya') : s.sites.length ? `<p class="muted mb-2">Deteksi ${esc(s.detected)}</p><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th></th><th>Service</th><th>File yang diganti</th><th>Sertifikat aktif</th><th>Kecocokan</th></tr></thead><tbody>${s.sites.map(siteRow).join('')}</tbody></table></div>` : '<p class="mb-0 muted">Tidak ada service TLS yang terdeteksi.</p>'}</section>`).join('');
        const first = [...box.querySelectorAll('section')].find((x) => x.querySelector('.site:checked'));
        first?.querySelector('[name=canary]') && (first.querySelector('[name=canary]').checked = true);
        document.getElementById('finish').hidden = false;
      } catch (e) { toast(e.message, true); }
    });
    wiz.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const selection = {};
      box.querySelectorAll('section').forEach((x) => { const v = [...x.querySelectorAll('.site:checked')].map((i) => i.value); if (v.length) selection[x.dataset.server] = v; });
      const canary = box.querySelector('[name=canary]:checked')?.value;
      if (!Object.keys(selection).length) return toast('Pilih minimal satu service', true);
      if (!canary || !selection[canary]) return toast('Pilih server percobaan yang punya service terpilih', true);
      try { done(await busy(wiz.querySelector('[type=submit]'), () => api('/deployments', 'POST', { certificate_id: +wiz.elements.certificate_id.value, dry_run: wiz.elements.dry_run.checked, canary: +canary, selection }))); } catch (e) { toast(e.message, true); }
    });
  }

  // ---- log langsung deployment
  const live = document.getElementById('deployment');
  if (live) {
    let after = 0;
    const lvl = { high: ['bad', 'Tinggi'], medium: ['warn', 'Sedang'], low: ['off', 'Rendah'] };
    const ul = (a) => (a.length ? `<ul class="mb-2">${a.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : '');
    const start = live.dataset.status;
    const tick = async () => {
      let again = 2000;
      try {
        const d = await api(`/deployments/${live.dataset.id}/log?after=${after}`);
        document.getElementById('dep-status').innerHTML = st(KIND[d.status], d.label);
        for (const s of d.steps) {
          after = Math.max(after, s.id);
          const log = document.querySelector(`#target-${s.target} .log`);
          const row = document.createElement('div');
          row.className = s.status;
          row.innerHTML = `<time>${esc(s.at)}</time>${esc(s.step)} [${esc(s.status)}] ${esc(s.message)}`;
          log.hidden = false; log.append(row); log.scrollTop = log.scrollHeight;
        }
        for (const t of d.targets) {
          const el = document.getElementById('target-' + t.id);
          el.querySelector('.t-status').innerHTML = st(KIND[t.status], t.label + (t.reconcile ? ', status diperiksa ulang' : ''));
          const er = el.querySelector('.t-error'); er.hidden = !t.error; er.textContent = t.error || '';
          const dg = el.querySelector('.t-diag'); dg.hidden = !t.diagnostics; dg.querySelector('pre').textContent = t.diagnostics || '';
          const ai = el.querySelector('.t-ai');
          ai.hidden = !t.ai_status;
          if (t.ai) ai.innerHTML = `<h2>Analisis AI</h2><p>${esc(t.ai.cause)}</p>${ul(t.ai.evidence)}${t.ai.suggestions.length ? '<b>Saran</b>' + ul(t.ai.suggestions) : ''}<p class="mb-0">Langkah berikutnya: <b>${esc(t.ai.action_label)}</b></p>`;
          else ai.innerHTML = `<p class="muted mb-0">${t.ai_status === 'failed' ? 'Analisis AI tidak tersedia. Gunakan log di atas.' : 'AI sedang menganalisis log.'}</p>`;
          const bk = el.querySelector('.t-restore');
          if (bk && t.backup) { bk.hidden = false; bk.dataset.action = `/backups/${t.backup}/restore`; }
        }
        const ex = document.getElementById('ai-explain');
        if (ex && d.ai) ex.innerHTML = `<p>${esc(d.ai.summary)}</p>${ul(d.ai.steps)}${d.ai.risks.map((r) => `<div>${st(...[lvl[r.level][0], `${lvl[r.level][1]}: ${r.text}`])}</div>`).join('')}`;
        else if (ex && d.ai_status) ex.innerHTML = `<p class="muted mb-0">${d.ai_status === 'failed' ? 'Penjelasan AI tidak tersedia. Rencana tetap bisa disetujui.' : 'AI sedang menulis penjelasan. Anda tidak perlu menunggunya.'}</p>`;
        if (d.status !== start && ['draft', 'approved'].includes(start)) return location.reload();
        const busyNow = ['running', 'approved'].includes(d.status) || d.ai_status === 'pending' || d.targets.some((t) => t.reconcile || t.ai_status === 'pending');
        again = d.status === 'running' ? 1500 : busyNow ? 4000 : 0;
      } catch { again = 6000; }
      if (again) setTimeout(tick, again);
    };
    tick();
    document.getElementById('approve')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const f = ev.target;
      try { done(await busy(f.querySelector('[type=submit]'), () => api(`/deployments/${live.dataset.id}/approve`, 'POST', { plan_hash: live.dataset.hash, scheduled_at: f.elements.when.value === 'later' ? f.elements.scheduled_at.value : null }))); } catch (e) { toast(e.message, true); }
    });
  }
  document.getElementById('print')?.addEventListener('click', () => window.print());
})();
