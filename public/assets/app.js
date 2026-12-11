// Confirmation for destructive forms: <form data-confirm="Are you sure?">, or for one
// button of a form: <button type="submit" data-confirm-click="Are you sure?">
document.addEventListener('submit', (ev) => {
  const btn = ev.submitter;
  const msg = (btn && btn.dataset && btn.dataset.confirmClick) || (ev.target.dataset && ev.target.dataset.confirm);
  if (msg && !window.confirm(msg)) {
    ev.preventDefault();
  }
});

// Auto-refresh selector: <select data-autorefresh> with values in seconds (0 = off).
// The choice is remembered per browser. The deadline is measured on the clock (checked every
// second), not with one long timer: browsers slow down or freeze the timers of background tabs
// and of a sleeping computer, so a page coming back is reloaded at once if it is overdue. A page
// restored from the back/forward cache (old content) is reloaded too. The reload waits while the
// user is typing or an "All values"/edit panel is open, and says so ("paused").
document.addEventListener('DOMContentLoaded', () => {
  const sel = document.querySelector('select[data-autorefresh]');
  if (!sel) return;
  const key = 'bmon.autorefresh';
  let loadedAt = Date.now();
  const state = document.createElement('span');
  state.className = 'autorefresh-state';
  sel.insertAdjacentElement('afterend', state);
  const hhmmss = (t) => new Date(t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });

  const read = () => {
    let v = null;
    try { v = localStorage.getItem(key); } catch (e) { /* storage disabled */ }
    if (v === '1') v = '30';   // value saved by 0.3.0 (on/off checkbox)
    return [...sel.options].some((o) => o.value === v) ? v : '0';
  };
  const save = (v) => { try { localStorage.setItem(key, v); } catch (e) { /* storage disabled */ } };
  const seconds = () => parseInt(sel.value, 10) || 0;
  const blocker = () => {
    const el = document.activeElement;
    if (el && (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && !['checkbox', 'radio', 'button', 'submit'].includes(el.type)))) return 'typing';
    if (document.querySelector('main details[open], .content details[open]')) return 'panel open';
    return '';
  };
  const reload = () => {
    state.textContent = '· refreshing…';
    window.location.reload();
  };
  const tick = () => {
    const secs = seconds();
    if (secs <= 0) { state.textContent = ''; state.title = ''; return; }
    state.title = 'Page loaded at ' + hhmmss(loadedAt);
    if (document.hidden || Date.now() - loadedAt < secs * 1000) {
      state.textContent = '· ' + hhmmss(loadedAt);
      state.classList.remove('paused');
      return;
    }
    const why = blocker();
    if (why) {
      state.textContent = '· paused (' + why + ')';
      state.classList.add('paused');
      return;
    }
    reload();
  };

  sel.value = read();
  sel.addEventListener('change', () => { save(sel.value); sel.blur(); tick(); });
  document.addEventListener('visibilitychange', tick);
  window.addEventListener('focus', tick);
  // back/forward cache: the page shown is the old one, with its old time
  window.addEventListener('pageshow', (ev) => { if (ev.persisted && seconds() > 0) reload(); });
  setInterval(tick, 1000);
  tick();
});

// Reachability of Monit httpd on the host page: <dd data-monit-check="/status/ID/monit-check">
document.addEventListener('DOMContentLoaded', () => {
  const el = document.querySelector('[data-monit-check]');
  if (!el) return;
  const dot = el.querySelector('.dot');
  const label = el.querySelector('.monit-check-label');
  const show = (state, text, title) => {
    dot.className = 'dot ' + (state === 'ok' ? 'dot-ok' : state === 'fail' ? 'dot-fail' : 'dot-unknown');
    label.className = 'monit-check-label ' + (state === 'ok' || state === 'fail' ? state : 'muted');
    label.textContent = text;
    el.title = title || '';
  };
  fetch(el.dataset.monitCheck, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
    .then((r) => (r.ok ? r.json() : r.json().catch(() => ({})).then((j) => Promise.reject(new Error(j.error || ('HTTP ' + r.status))))))
    .then((d) => show(d.state, d.label + (d.target ? ' · ' + d.target.replace(/^https?:\/\//, '') : ''), d.detail))
    .catch((e) => show('unknown', 'Check failed', e.message));
});

// Dialogs: <a data-open-dialog="id"> opens <dialog id="id"> as a modal.
document.addEventListener('click', (ev) => {
  const opener = ev.target.closest('[data-open-dialog]');
  if (opener) {
    const dlg = document.getElementById(opener.dataset.openDialog);
    if (dlg && typeof dlg.showModal === 'function') {
      ev.preventDefault();
      if (!dlg.open) dlg.showModal();
    }
    return;
  }
  // Copy buttons: <button data-copy="element-id"> copies the value of a field;
  // <button class="copy-icon" data-copy-text="…"> copies that text (feedback: a check mark for 1.5 s)
  const copyText = ev.target.closest('[data-copy-text]');
  if (copyText) {
    const text = copyText.dataset.copyText;
    const done = () => {
      copyText.classList.add('copied');
      copyText.setAttribute('aria-label', 'Copied');
      setTimeout(() => { copyText.classList.remove('copied'); copyText.setAttribute('aria-label', copyText.title); }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, () => {});
    } else {
      const ta = document.createElement('textarea');
      ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      try { if (document.execCommand('copy')) done(); } catch (e) { /* nothing copied */ }
      ta.remove();
    }
    return;
  }
  const copy = ev.target.closest('[data-copy]');
  if (copy) {
    const field = document.getElementById(copy.dataset.copy);
    if (!field) return;
    const done = () => { const t = copy.textContent; copy.textContent = 'Copied'; setTimeout(() => { copy.textContent = t; }, 1500); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(field.value).then(done, () => { field.select(); });
    } else {
      field.select();
      try { document.execCommand('copy'); done(); } catch (e) { /* the text stays selected */ }
    }
  }
});

// Download link: create it with fetch and show it in the dialog, without reloading.
document.addEventListener('submit', (ev) => {
  const form = ev.target;
  if (!form.matches('[data-link-form]') || ev.defaultPrevented) return;
  ev.preventDefault();
  const dlg = form.closest('dialog');
  const button = form.querySelector('button');
  button.disabled = true;
  fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
    .then((r) => (r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status))))
    .then((d) => {
      const box = dlg.querySelector('[data-link-result]');
      box.replaceChildren();
      const wrap = document.createElement('div');
      wrap.className = 'new-link';
      const row = (labelText, note, id, value, multiline) => {
        const label = document.createElement('label');
        label.htmlFor = id;
        label.textContent = labelText + ' ';
        const small = document.createElement('span');
        small.className = 'muted small';
        small.textContent = note;
        label.appendChild(small);
        const line = document.createElement('div');
        line.className = 'copy-row' + (multiline ? ' copy-row-block' : '');
        const field = document.createElement(multiline ? 'textarea' : 'input');
        field.id = id;
        field.readOnly = true;
        field.spellcheck = false;
        if (multiline) { field.className = 'code'; field.rows = value.split('\n').length; } else { field.type = 'text'; }
        field.value = value;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn';
        btn.dataset.copy = id;
        btn.textContent = 'Copy';
        line.append(field, btn);
        wrap.append(label, line);
      };
      row('Download link', '(expires ' + d.expires + ')', 'dl-url', d.url, false);
      row('Download and install on the agent', '(as root)', 'dl-cmd', d.commands, true);
      box.appendChild(wrap);
      const status = dlg.querySelector('[data-link-status]');
      if (status) status.remove();
      button.textContent = 'Create a new link';
      wrap.querySelector('#dl-url').select();
    })
    .catch((e) => { window.alert('The link could not be created: ' + e.message); })
    .finally(() => { button.disabled = false; });
});

// Dropdown menus in the top bar: <div data-menu><button>…</button><div class="tab-menu-list">…</div></div>
// (hover and keyboard focus open them with CSS; click/tap toggles, Escape and outside clicks close)
document.addEventListener('click', (ev) => {
  const btn = ev.target.closest('[data-menu] > .tab-menu-btn');
  document.querySelectorAll('[data-menu].open').forEach((m) => {
    if (!btn || m !== btn.parentElement) {
      m.classList.remove('open');
      m.querySelector('.tab-menu-btn').setAttribute('aria-expanded', 'false');
    }
  });
  if (btn) {
    const open = btn.parentElement.classList.toggle('open');
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
});
document.addEventListener('keydown', (ev) => {
  if (ev.key !== 'Escape') return;
  document.querySelectorAll('[data-menu]').forEach((m) => {
    m.classList.remove('open');
    m.querySelector('.tab-menu-btn').setAttribute('aria-expanded', 'false');
    if (m.contains(document.activeElement)) document.activeElement.blur();
  });
});

// Agent page: boxes refreshed every 5 s while the page is visible (<div data-update-status="url">, an
// HTML fragment of the server): Auto-update status, Listening ports. The age label is the
// [data-update-age] of the same panel.
document.querySelectorAll('[data-update-status]').forEach((box) => {
  const panel = box.closest('.panel') || document;
  const age = panel.querySelector('[data-update-age]');
  let busy = false;
  const refresh = () => {
    if (busy || document.hidden) return;
    busy = true;
    fetch(box.dataset.updateStatus, { credentials: 'same-origin', headers: { Accept: 'text/html' }, cache: 'no-store', redirect: 'manual' })
      .then((r) => (r.ok ? r.text() : Promise.reject(new Error('HTTP ' + r.status))))
      .then((html) => {
        if (html.trim() !== box.innerHTML.trim()) {
          const pre = box.querySelector('pre');
          const scroll = pre ? pre.scrollTop : 0;
          box.innerHTML = html;
          box.dispatchEvent(new Event('bmon:refreshed'));
          const pre2 = box.querySelector('pre');
          if (pre2) pre2.scrollTop = scroll;
        }
        if (age) { age.textContent = '· refreshed every 5 s, last at ' + new Date().toLocaleTimeString(); age.classList.remove('text-fail'); }
      })
      .catch(() => { if (age) { age.textContent = '· could not refresh (retrying)'; age.classList.add('text-fail'); } })
      .finally(() => { busy = false; });
  };
  setInterval(refresh, 5000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
});

// Listening ports: the result is shown only on request (Show results / Hide results), grouped By port,
// By service or as All sockets. The state is an attribute of the box, so it survives the 5 s refresh
// of its content; the grouping is remembered in this browser when storage works. After "Scan
// listening ports" the page comes back with #ports-open and the result opens by itself.
document.querySelectorAll('.ports-box').forEach((box) => {
  const sync = () => {
    const t = box.querySelector('[data-ports-toggle]');
    if (t) t.setAttribute('aria-expanded', box.dataset.portsOpen === '1' ? 'true' : 'false');
    box.querySelectorAll('[data-ports-show]').forEach((b) => b.setAttribute('aria-pressed', b.dataset.portsShow === box.dataset.portsActive ? 'true' : 'false'));
  };
  try { const saved = localStorage.getItem('bmon.portsView'); if (['port', 'service', 'socket'].includes(saved)) box.dataset.portsActive = saved; } catch (e) { /* no storage */ }
  if (location.hash === '#ports-open') {
    box.dataset.portsOpen = '1';
    history.replaceState(null, '', location.pathname + location.search + '#ports');
    const panel = box.closest('.panel');
    if (panel) panel.scrollIntoView();
  }
  box.addEventListener('click', (ev) => {
    if (ev.target.closest('[data-ports-toggle]')) {
      box.dataset.portsOpen = box.dataset.portsOpen === '1' ? '0' : '1';
    } else {
      const b = ev.target.closest('[data-ports-show]');
      if (!b) return;
      box.dataset.portsActive = b.dataset.portsShow;
      try { localStorage.setItem('bmon.portsView', b.dataset.portsShow); } catch (e) { /* no storage */ }
    }
    sync();
  });
  box.addEventListener('bmon:refreshed', sync);
  sync();
});

// Bulk selection in a list: <form data-bulk> with [data-bulk-submit] buttons, each with a [data-bulk-count];
// checkboxes [data-bulk-item] (and a [data-bulk-all] that selects them all) belong to it via form="…".
// A button with data-bulk-only="offline" counts (and is enabled by) only the items with data-offline.
// data-confirm-template="… {n} …" asks for confirmation with the number selected.
document.querySelectorAll('form[data-bulk]').forEach((form) => {
  const items = () => Array.from(document.querySelectorAll('[data-bulk-item][form="' + form.id + '"]'));
  const all = document.querySelector('[data-bulk-all][form="' + form.id + '"]');
  const sync = () => {
    const list = items();
    const checked = list.filter((c) => c.checked);
    const n = checked.length;
    form.querySelectorAll('[data-bulk-submit]').forEach((b) => {
      const only = b.dataset.bulkOnly;
      const k = only ? checked.filter((c) => c.dataset[only] !== undefined).length : n;
      b.disabled = k === 0;
      const count = b.querySelector('[data-bulk-count]');
      if (count) count.textContent = '(' + k + ')';
    });
    if (form.dataset.confirmTemplate) form.dataset.confirm = form.dataset.confirmTemplate.replace('{n}', String(n));
    if (all) {
      all.disabled = list.length === 0;
      all.checked = list.length > 0 && n === list.length;
      all.indeterminate = n > 0 && n < list.length;
    }
  };
  document.addEventListener('change', (ev) => {
    if (ev.target === all) items().forEach((c) => { c.checked = all.checked; });
    if (ev.target === all || (ev.target.matches && ev.target.matches('[data-bulk-item]'))) sync();
  });
  sync();
});

// Search-and-add field: <form data-combo> with an input and a list of submit buttons (one per item,
// name="item_id"). Typing filters the list (every word must appear in data-text); arrows move the
// highlight, Enter or a click adds the highlighted item, Esc closes the list.
document.querySelectorAll('form[data-combo]').forEach((form) => {
  const input = form.querySelector('.combo-input');
  const list = form.querySelector('.combo-list');
  const opts = Array.from(form.querySelectorAll('.combo-opt'));
  const empty = form.querySelector('.combo-empty');
  let active = -1;
  const visible = () => opts.filter((o) => !o.parentElement.hidden);
  const highlight = (i) => {
    const vis = visible();
    opts.forEach((o) => o.classList.remove('active'));
    active = vis.length ? Math.max(0, Math.min(i, vis.length - 1)) : -1;
    if (active >= 0) {
      vis[active].classList.add('active');
      vis[active].scrollIntoView({ block: 'nearest' });
      input.setAttribute('aria-activedescendant', vis[active].id || '');
    }
  };
  const open = (yes) => { form.classList.toggle('open', yes); input.setAttribute('aria-expanded', yes ? 'true' : 'false'); };
  opts.forEach((o, i) => { o.id = o.id || 'combo-opt-' + i; });
  const filter = () => {
    const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
    opts.forEach((o) => { o.parentElement.hidden = !words.every((w) => o.dataset.text.includes(w)); });
    if (empty) empty.hidden = visible().length > 0;
    open(true);
    highlight(0);
  };
  input.addEventListener('input', filter);
  input.addEventListener('focus', filter);
  input.addEventListener('keydown', (ev) => {
    if (ev.key === 'ArrowDown') { ev.preventDefault(); open(true); highlight(active + 1); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); highlight(active - 1); }
    else if (ev.key === 'Escape') { if (input.value) { input.value = ''; filter(); } else open(false); }
    else if (ev.key === 'Enter') {
      ev.preventDefault();
      const o = visible()[active];
      if (o && form.classList.contains('open')) o.click();
    }
  });
  list.addEventListener('mousemove', (ev) => {
    const o = ev.target.closest('.combo-opt');
    if (o) highlight(visible().indexOf(o));
  });
  list.addEventListener('mousedown', (ev) => ev.preventDefault());   // keep the focus in the input
  document.addEventListener('click', (ev) => { if (!form.contains(ev.target)) open(false); });
});

// Advanced search flag (Agent list): shows the extra fields; when it is off they are disabled, so they
// are not sent and do not filter.
document.querySelectorAll('form[data-adv-search]').forEach((form) => {
  const flag = form.querySelector('[data-adv-toggle]');
  const box = form.querySelector('.adv-fields');
  if (!flag || !box) return;
  // empty fields stay out of the address
  form.addEventListener('submit', () => form.querySelectorAll('input[type=search]').forEach((i) => { if (i.value.trim() === '') i.disabled = true; }));
  flag.addEventListener('change', () => {
    box.hidden = !flag.checked;
    box.querySelectorAll('input').forEach((i) => { i.disabled = !flag.checked; });
    if (flag.checked) { const first = box.querySelector('input'); if (first) first.focus(); }
  });
});

// Phones: tables become a list of cards (see app.css, max-width 640px); each cell gets the text of
// its column header as data-label, shown before the value. Done again when a box is refreshed.
const labelTables = (root) => {
  root.querySelectorAll('table.table:not(.table-keep)').forEach((table) => {
    const heads = Array.from(table.querySelectorAll(':scope > thead > tr:last-child > th'))
      .map((th) => th.textContent.replace(/[▲▼↑↓]/g, '').replace(/\s+/g, ' ').trim());
    if (!heads.length) return;
    table.querySelectorAll(':scope > tbody > tr').forEach((tr) => {
      let col = 0;
      Array.from(tr.children).forEach((td) => {
        const span = parseInt(td.getAttribute('colspan') || '1', 10);
        if (!td.hasAttribute('data-label')) {
          const label = span > 1 ? '' : (heads[col] || '');
          td.setAttribute('data-label', label);
          if (label.length > 13) td.setAttribute('data-label-long', '');   // two lines on a phone
        }
        col += span;
      });
    });
  });
};
labelTables(document);
document.addEventListener('bmon:refreshed', (ev) => labelTables(ev.target), true);

// Line charts (dashboard, server load): crosshair and tooltip with the nearest point.
document.querySelectorAll('.chart[data-chart]').forEach((box) => {
  let pts;
  let g;
  try { pts = JSON.parse(box.dataset.chart); g = JSON.parse(box.dataset.geom); } catch (e) { return; }
  const svg = box.querySelector('svg');
  const tip = box.querySelector('.ch-tip');
  const cross = svg.querySelector('.ch-cross');
  const dot = svg.querySelector('.ch-dot');
  const unit = box.dataset.unit || '';
  const dec = parseInt(box.dataset.decimals || '1', 10);
  const valid = pts.filter((p) => p[1] !== null);
  if (!valid.length) return;
  const fmtTime = (t) => new Date(t * 1000).toLocaleString(undefined, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  const show = (clientX) => {
    const r = svg.getBoundingClientRect();
    const sx = (clientX - r.left) * (g.w / r.width);
    const t = g.from + (Math.min(Math.max(sx, g.l), g.r) - g.l) / (g.r - g.l) * (g.to - g.from);
    let best = valid[0];
    valid.forEach((p) => { if (Math.abs(p[0] - t) < Math.abs(best[0] - t)) best = p; });
    const x = g.l + (best[0] - g.from) / (g.to - g.from) * (g.r - g.l);
    const v = Math.min(Math.max(best[1], g.min), g.max);
    const y = g.b - (v - g.min) / (g.max - g.min) * (g.b - g.t);
    cross.setAttribute('x1', x); cross.setAttribute('x2', x); dot.setAttribute('cx', x); dot.setAttribute('cy', y);
    box.classList.add('hover');
    tip.hidden = false;
    tip.textContent = fmtTime(best[0]) + '  ·  ' + best[1].toFixed(dec) + unit;
    const px = x / g.w * r.width;
    tip.style.left = Math.min(Math.max(px - tip.offsetWidth / 2, 0), r.width - tip.offsetWidth) + 'px';
  };
  const hide = () => { box.classList.remove('hover'); tip.hidden = true; };
  svg.addEventListener('pointermove', (ev) => show(ev.clientX));
  svg.addEventListener('pointerdown', (ev) => show(ev.clientX));
  svg.addEventListener('pointerleave', hide);
});

// Editable rows (custom template fields): <tbody data-rows>, <template data-row-template>,
// [data-add-row] adds one, [data-remove-row] removes its row.
document.addEventListener('click', (ev) => {
  const add = ev.target.closest('[data-add-row]');
  if (add) {
    const form = add.closest('form');
    const tpl = form && form.querySelector('template[data-row-template]');
    const body = form && form.querySelector('[data-rows]');
    if (tpl && body) {
      body.appendChild(tpl.content.cloneNode(true));
      const first = body.lastElementChild && body.lastElementChild.querySelector('input');
      if (first) first.focus();
    }
    return;
  }
  const rm = ev.target.closest('[data-remove-row]');
  if (rm) rm.closest('tr').remove();
});

// Live filter: <input data-filter="#container">; hides the [data-filter-item] whose text
// (data-filter-text, else their content) does not contain every word typed, the
// [data-filter-group] left empty, and shows [data-filter-empty] when nothing matches.
document.querySelectorAll('input[data-filter]').forEach((input) => {
  const box = document.querySelector(input.dataset.filter);
  if (!box) return;
  const items = [...box.querySelectorAll('[data-filter-item]')];
  const text = (el) => (el.dataset.filterText || el.textContent).toLowerCase();
  const apply = () => {
    const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
    let shown = 0;
    items.forEach((el) => {
      const t = text(el);
      const ok = words.every((w) => t.includes(w));
      el.hidden = !ok;
      if (ok) shown++;
    });
    box.querySelectorAll('[data-filter-group]').forEach((g) => {
      g.hidden = !g.querySelector('[data-filter-item]:not([hidden])');
    });
    const empty = box.querySelector('[data-filter-empty]');
    if (empty) empty.hidden = shown > 0;
  };
  input.addEventListener('input', apply);
  input.addEventListener('keydown', (ev) => { if (ev.key === 'Escape') { input.value = ''; apply(); } });
});
