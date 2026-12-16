(function () {
  'use strict';
  var cfg = window.ovaAiFinder || {};
  var $ = function (s) { return document.querySelector(s); };
  var form = $('#ovsb-form'), input = $('#ovsb-query'), submit = $('#ovsb-submit');
  var results = $('#ovsb-results'), grid = $('#ovsb-grid'), status = $('#ovsb-status');
  var understoodEl = $('#ovsb-understood'), sentinel = $('#ovsb-sentinel'), toast = $('#ovsb-toast');
  if (!form) return;
  var state = { query: '', filter: 'all', session: '', loading: false, hasMore: false, page: 0, token: 0 };
  var submitLabel = submit.querySelector('span');
  var idleLabel = submitLabel.textContent;

  var esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  };
  // Only allow http(s) links coming from the API.
  var safeUrl = function (u) { return /^https?:\/\//i.test(u || '') ? u : ''; };

  function skeletons(n) {
    var card = '<div class="ovsb-card ovsb-skel ovsb-skel-card"><div class="ovsb-shot"></div><div class="ovsb-body"><div class="line" style="width:70%"></div><div class="line" style="width:100%;height:34px"></div></div></div>';
    return new Array(n + 1).join(card);
  }

  function cardHTML(t) {
    var premium = t.type === 'premium';
    var demo = safeUrl(t.demo_url), product = safeUrl(t.product_url);
    var eye = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    return '<article class="ovsb-card ' + (premium ? 'is-premium' : '') + '">' +
      '<div class="ovsb-shot">' +
        (t.image ? '<img src="' + esc(safeUrl(t.image)) + '" alt="' + esc(t.name) + ' preview" loading="lazy">' : '') +
        '<span class="ovsb-badge ' + esc(t.type) + '">' + (premium ? 'Premium' : 'Free') + '</span>' +
        (t.match ? '<span class="ovsb-match">' + t.match + '% match</span>' : '') +
      '</div>' +
      '<div class="ovsb-body">' +
        '<div class="ovsb-name"><span>' + esc(t.name) + '</span>' + (premium && t.price ? '<span class="ovsb-price">' + esc(t.price) + '</span>' : '') + '</div>' +
        '<div class="ovsb-actions">' +
          (demo ? '<a href="' + esc(demo) + '" target="_blank" rel="noopener noreferrer">' + eye + 'Preview</a>' : '<span></span>') +
          (!premium && t.wporg_slug
            ? (t.active
                ? '<button type="button" class="ovsb-import is-done" disabled>Active</button>'
                : '<button type="button" class="ovsb-import ovsb-activate" data-slug="' + esc(t.wporg_slug) + '" data-name="' + esc(t.name) + '" data-installed="' + (t.installed ? '1' : '') + '">Import</button>')
            : (product ? '<a class="ovsb-import" href="' + esc(product) + '" target="_blank" rel="noopener noreferrer">' + 'Import' + '</a>' : '')) +
        '</div>' +
      '</div></article>';
  }

  function renderUnderstood(u) {
    var tags = (u.collections || []).concat(u.collections && u.collections.length ? [] : (u.keywords || []).slice(0, 4));
    understoodEl.innerHTML = tags.length
      ? '<b>We looked for:</b> ' + tags.map(function (t) { return '<span class="ovsb-tag">' + esc(t) + '</span>'; }).join('')
      : '';
  }

  function post(page) {
    var body = new URLSearchParams({
      action: 'ova_ai_finder_search', nonce: cfg.nonce, query: state.query,
      filter: state.filter, page: page, session: state.session
    });
    return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
  }

  function load(reset) {
    if (!reset && (state.loading || !state.hasMore)) return;
    var token = ++state.token;
    state.loading = true;
    if (reset) { grid.innerHTML = skeletons(8); state.page = 0; state.session = ''; state.hasMore = false; }
    else grid.insertAdjacentHTML('beforeend', skeletons(4));
    status.innerHTML = '';

    post(state.page + 1).then(function (res) {
      if (token !== state.token) return;
      grid.querySelectorAll('.ovsb-skel-card').forEach(function (n) { n.remove(); });
      if (!res.success) throw new Error((res.data && res.data.message) || 'error');
      var d = res.data;
      state.session = d.session; state.page++; state.hasMore = d.has_more;
      if (reset) renderUnderstood(d.understood);
      grid.insertAdjacentHTML('beforeend', d.themes.map(cardHTML).join(''));
      if (reset && !d.themes.length) {
        status.innerHTML = '<div class="ovsb-empty"><h3>No themes found</h3>Try describing your website in different words, e.g. "fitness", "restaurant" or "law firm".</div>';
      } else if (!state.hasMore && d.themes.length) {
        status.innerHTML = '<div class="ovsb-end">That\'s every match. <a href="#" id="ovsb-again">Try a new description</a></div>';
      }
    }).catch(function (e) {
      if (token !== state.token) return;
      grid.querySelectorAll('.ovsb-skel-card').forEach(function (n) { n.remove(); });
      status.innerHTML = '<div class="ovsb-empty"><h3>Something went wrong</h3>' + esc(e.message && e.message !== 'error' ? e.message : 'Please check your connection and try again.') + '</div>';
    }).then(function () {
      if (token !== state.token) return;
      state.loading = false;
      submit.disabled = false; submitLabel.textContent = idleLabel;
      requestAnimationFrame(function () {
        if (state.hasMore && sentinel.getBoundingClientRect().top < window.innerHeight + 600) load(false);
      });
    });
  }

  function search(q) {
    q = q.trim();
    if (q.length < 3) { input.focus(); showToast('Tell us a little about your website first.'); return; }
    state.query = q;
    results.hidden = false;
    submit.disabled = true; submitLabel.textContent = 'Finding themes…';
    load(true);
    results.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  form.addEventListener('submit', function (e) { e.preventDefault(); search(input.value); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); search(input.value); } });
  $('#ovsb-chips').addEventListener('click', function (e) {
    var c = e.target.closest('.ovsb-chip');
    if (c) { input.value = c.textContent; search(c.textContent); }
  });
  $('#ovsb-tabs').addEventListener('click', function (e) {
    var b = e.target.closest('button');
    if (!b || b.classList.contains('active')) return;
    document.querySelectorAll('#ovsb-tabs button').forEach(function (x) { x.classList.toggle('active', x === b); x.setAttribute('aria-selected', x === b); });
    state.filter = b.dataset.filter;
    load(true);
  });
  status.addEventListener('click', function (e) {
    if (e.target.id === 'ovsb-again') { e.preventDefault(); window.scrollTo({ top: 0, behavior: 'smooth' }); input.focus(); input.select(); }
  });
  new IntersectionObserver(function (en) { if (en[0].isIntersecting && !results.hidden) load(false); }, { rootMargin: '600px' }).observe(sentinel);

  // Free theme: install from wordpress.org if needed, then activate.
  grid.addEventListener('click', function (e) {
    var btn = e.target.closest('button.ovsb-activate');
    if (!btn || btn.disabled) return;
    var name = btn.dataset.name;
    if (!window.confirm('Import "' + name + '"? It will be installed and activated, replacing your current theme on the live site.')) return;
    btn.disabled = true;
    btn.innerHTML = '<span class="ovsb-spin"></span>' + (btn.dataset.installed ? 'Activating…' : 'Installing…');
    var body = new URLSearchParams({ action: 'ova_ai_finder_activate', nonce: cfg.nonce, slug: btn.dataset.slug });
    fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res.success) throw new Error(typeof (res.data && res.data.message) === 'string' ? res.data.message : 'Import failed.');
        btn.classList.add('is-done');
        btn.innerHTML = 'Imported';
        showToast(res.data.name + ' is imported and active. Opening the theme page…');
        // Go to the theme's own detail page.
        if (res.data.redirect_url) setTimeout(function () { window.location.assign(res.data.redirect_url); }, 1200);
        // Only one theme can be active: reset the others' state.
        grid.querySelectorAll('button.ovsb-import.is-done').forEach(function (b) {
          if (b !== btn) { b.classList.remove('is-done'); b.classList.add('ovsb-activate'); b.disabled = false; b.textContent = 'Import'; b.dataset.installed = '1'; }
        });
      })
      .catch(function (err) {
        btn.disabled = false; btn.textContent = 'Retry import';
        showToast(err.message || 'Import failed. Please try again.');
      });
  });

  var toastTimer;
  function showToast(msg, links) {
    toast.textContent = msg;
    (links || []).forEach(function (l) {
      toast.appendChild(document.createTextNode(' · '));
      var a = document.createElement('a'); a.href = l.url; a.textContent = l.text; toast.appendChild(a);
    });
    toast.classList.add('show');
    clearTimeout(toastTimer); toastTimer = setTimeout(function () { toast.classList.remove('show'); }, links ? 9000 : 4000);
  }
})();
