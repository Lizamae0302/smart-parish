//live-updates.js
/* Read-only, authenticated JSON polling. Refreshes visible sections without a page reload. */
(() => {
  'use strict';
  const role = document.body.dataset.liveRole;
  const page = document.body.dataset.livePage;
  if (!role || !page) return;
  const endpoint = '../config/live_state.php?role=' + encodeURIComponent(role);
  const selectors = {
    dashboard: ['.grid.stats', '.dashboard-panels', '.grid.two', '.card.table-wrap'],
    appointments: ['[data-live-scope]'],
    notifications: ['.notifications-panel']
  };
  let version = null, busy = false;
  const refresh = async () => {
    const response = await fetch(location.href, {credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'}});
    if (!response.ok || !response.headers.get('content-type')?.includes('text/html')) return;
    const html = new DOMParser().parseFromString(await response.text(), 'text/html');
    for (const selector of (selectors[page] || [])) {
      const current = document.querySelector(selector);
      const next = html.querySelector(selector);
      if (!current || !next) continue;
      // Preserve active search/filter controls and do not interrupt active forms.
      if (page === 'appointments') {
        const values = [...current.querySelectorAll('[data-live-search],[data-live-filter]')].map(el => [el.dataset.liveSearch !== undefined ? 'search' : el.dataset.liveFilter,el.value]);
        const oldList = current.querySelector('[data-live-list]');
        const newList = next.querySelector('[data-live-list]');
        if (oldList && newList) oldList.innerHTML = newList.innerHTML;
        const serviceSelect = current.querySelector('[data-live-filter="service"]');
        const newSelect = next.querySelector('[data-live-filter="service"]');
        if (serviceSelect && newSelect) serviceSelect.innerHTML = newSelect.innerHTML;
        for (const [key,value] of values) {
          const input = key === 'search' ? current.querySelector('[data-live-search]') : current.querySelector('[data-live-filter="'+key+'"]');
          if (input) input.value = value;
        }
        document.dispatchEvent(new CustomEvent('parish:live-list-updated'));
      } else {
        current.replaceWith(next);
      }
    }
  };
  const poll = async () => {
    if (busy || document.hidden || document.querySelector('dialog[open],.reject-modal.is-open')) return;
    busy = true;
    try {
      const res = await fetch(endpoint,{credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json'}});
      if (!res.ok) return;
      const data = await res.json();
      if (!data.version) return;
      if (version !== null && data.version !== version) await refresh();
      version = data.version;
    } catch (_) { /* Network outages should not disrupt normal page navigation. */ }
    finally { busy = false; }
  };
  poll();
  setInterval(poll, 7000);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden) poll();});
})();
