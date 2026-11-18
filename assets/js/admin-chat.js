/*
|--------------------------------------------------------------------------
| Admin chat
|--------------------------------------------------------------------------
| - Polls quietly in the background and only touches what changed
|   (no page reload, no flicker, scroll position kept)
| - Sends messages with fetch (no page reload)
| - Switches conversations in place
| - Emoji reactions
|--------------------------------------------------------------------------
*/
(function () {
    'use strict';

    const cfg       = window.ADMIN_CHAT || {};
    const REACTIONS = cfg.reactions || {};
    const LABELS    = cfg.reactionLabels || {};
    const ICON_SMILE = (cfg.icons && cfg.icons.smile) || '☺';

    const $  = (sel, root) => (root || document).querySelector(sel);
    const $$ = (sel, root) => Array.from((root || document).querySelectorAll(sel));

    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[c]));

    const panel  = $('.chat-panel');
    const listEl = $('#conversationList');

    if (!panel || !listEl) return;

    const state = {
        conversationId: cfg.conversationId || 0,
        items: cfg.conversations || [],
        listSig: '',
        filter: '',
        busy: false,
        timer: null,
        pickerFor: null,
        pickerBtn: null
    };


    /* ------------------------------------------------------------------
       Small helpers
    ------------------------------------------------------------------ */

    const body = () => $('#chatBody');

    function nearBottom() {
        const b = body();
        return !b || b.scrollHeight - b.scrollTop - b.clientHeight < 90;
    }

    function scrollBottom(smooth) {
        const b = body();
        if (b) b.scrollTo({ top: b.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
    }

    function lastId() {
        let max = 0;
        $$('#chatBody .message-row').forEach((r) => { max = Math.max(max, +r.dataset.id || 0); });
        return max;
    }

    function toast(text) {
        const old = $('.chat-toast');
        if (old) old.remove();
        const t = document.createElement('div');
        t.className = 'chat-toast';
        t.setAttribute('role', 'status');
        t.textContent = text;
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 3800);
    }

    function addCsrf(fd) {
        const input = $$('form input[type="hidden"]').find((i) =>
            i.name && !['action', 'conversation_id', 'parishioner_id'].includes(i.name));
        if (input) fd.append(input.name, input.value);
    }

    async function api(fd) {
        const res = await fetch(cfg.api, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });

        let data;
        try { data = await res.json(); }
        catch (e) { throw new Error('Your session may have expired. Please refresh the page.'); }

        if (!res.ok || !data.ok) throw new Error(data.error || 'Something went wrong.');
        return data;
    }

    function autosize(ta) {
        ta.style.height = 'auto';
        ta.style.height = Math.min(ta.scrollHeight, 125) + 'px';
    }


    /* ------------------------------------------------------------------
       Messages
    ------------------------------------------------------------------ */

    function rowHTML(m) {
        return `
<div class="message-row ${m.mine ? 'mine' : 'theirs'} is-new" data-id="${m.id}" data-day="${esc(m.day)}">
  <div class="message-stack">
    <div class="message-line">
      <div class="message-bubble">
        <div class="message-text">${esc(m.text).replace(/\n/g, '<br>')}</div>
        <span class="message-meta">${m.mine ? 'You' : esc(m.sender)} · ${esc(m.time)}</span>
      </div>
      <button class="react-btn" type="button" aria-label="React to this message" title="React">${ICON_SMILE}</button>
    </div>
    <div class="message-reactions"></div>
  </div>
</div>`;
    }

    function appendMessages(list) {
        const b = body();
        if (!b || !list || !list.length) return;

        const stick = nearBottom();
        const empty = $('.empty-chat', b);
        if (empty) empty.remove();

        let added = 0;
        let ownMessage = false;

        list.forEach((m) => {
            if ($(`.message-row[data-id="${m.id}"]`, b)) return;

            const rows = $$('.message-row', b);
            const last = rows[rows.length - 1];

            if (!last || last.dataset.day !== m.day) {
                b.insertAdjacentHTML('beforeend',
                    `<div class="day-sep"><span>${esc(m.dayLabel)}</span></div>`);
            }

            b.insertAdjacentHTML('beforeend', rowHTML(m));
            added++;
            if (m.mine) ownMessage = true;
        });

        if (!added) return;

        if (stick || ownMessage) scrollBottom(true);
        else showJump();
    }


    /* ------------------------------------------------------------------
       Reactions
    ------------------------------------------------------------------ */

    function renderReactions(map) {
        map = map || {};

        $$('#chatBody .message-row').forEach((row) => {
            const box = $('.message-reactions', row);
            if (!box) return;

            const list = map[row.dataset.id] || [];
            const sig  = JSON.stringify(list);

            if (box.dataset.sig === sig) return;   // unchanged -> do not touch the DOM
            box.dataset.sig = sig;

            box.innerHTML = list.map((r) => `
<button type="button" class="reaction-chip${r.mine ? ' mine' : ''}" data-key="${esc(r.key)}"
        title="${esc((LABELS[r.key] || r.key) + ': ' + r.names.join(', '))}">
  <span class="re-emoji">${REACTIONS[r.key] || ''}</span>
  <span class="re-count">${r.count}</span>
</button>`).join('');

            box.classList.toggle('has', list.length > 0);
        });
    }

    async function react(messageId, key) {
        try {
            const fd = new FormData();
            fd.append('action', 'react');
            fd.append('message_id', messageId);
            fd.append('reaction', key);
            addCsrf(fd);

            const r = await api(fd);
            renderReactions(r.reactions);
        } catch (err) {
            toast(err.message);
        }
    }

    /* picker (one shared popover) */

    const picker = document.createElement('div');
    picker.className = 'reaction-picker';
    picker.hidden = true;
    picker.setAttribute('role', 'menu');
    picker.innerHTML = Object.keys(REACTIONS).map((k) => `
<button type="button" role="menuitem" data-key="${esc(k)}"
        title="${esc(LABELS[k] || k)}" aria-label="${esc(LABELS[k] || k)}">
  <span>${REACTIONS[k]}</span>
</button>`).join('');
    document.body.appendChild(picker);

    function closePicker() {
        picker.hidden = true;
        if (state.pickerBtn) state.pickerBtn.classList.remove('open');
        state.pickerFor = null;
        state.pickerBtn = null;
    }

    function togglePicker(btn) {
        if (!picker.hidden && state.pickerBtn === btn) { closePicker(); return; }
        closePicker();

        const row = btn.closest('.message-row');
        if (!row) return;

        state.pickerFor = row.dataset.id;
        state.pickerBtn = btn;
        btn.classList.add('open');

        const mine  = $('.reaction-chip.mine', row);
        const myKey = mine ? mine.dataset.key : null;
        $$('button', picker).forEach((b) => b.classList.toggle('active', b.dataset.key === myKey));

        picker.hidden = false;

        const r  = btn.getBoundingClientRect();
        const pw = picker.offsetWidth;
        const ph = picker.offsetHeight;

        let top  = r.top - ph - 8;
        if (top < 8) top = r.bottom + 8;

        let left = row.classList.contains('mine') ? r.right - pw : r.left;
        left = Math.max(8, Math.min(left, window.innerWidth - pw - 8));

        picker.style.top  = top + 'px';
        picker.style.left = left + 'px';
    }


    /* ------------------------------------------------------------------
       Conversation list (rebuilt only when something actually changed)
    ------------------------------------------------------------------ */

    function visibleItems() {
        const q = state.filter.trim().toLowerCase();
        if (!q) return state.items;
        return state.items.filter((it) =>
            (it.name + ' ' + (it.reference || '') + ' ' + (it.service || '')).toLowerCase().includes(q));
    }

    function itemHTML(it) {
        const active = it.id === state.conversationId;
        const unread = active ? 0 : it.unread;

        const ref = it.reference
            ? `<span class="conversation-reference">${esc(it.reference)}${it.service ? ' · ' + esc(it.service) : ''}</span>`
            : '';

        return `
<a class="conversation-item${active ? ' active' : ''}${unread > 0 ? ' has-unread' : ''}"
   href="${cfg.base}${it.id}" data-id="${it.id}">
  <span class="avatar av-${it.id % 5}">${esc(it.initials)}</span>
  <span class="conversation-main">
    <span class="conversation-top">
      <span class="conversation-name">${esc(it.name)}</span>
      <span class="conversation-time">${esc(it.time)}</span>
    </span>
    ${ref}
    <span class="conversation-bottom">
      <span class="conversation-preview">${esc(it.preview)}</span>
      ${unread > 0 ? `<span class="unread-count">${unread}</span>` : ''}
    </span>
  </span>
</a>`;
    }

    function sigOf() {
        return JSON.stringify([state.items, state.conversationId, state.filter]);
    }

    function renderList() {
        const sig = sigOf();
        if (sig === state.listSig) return;
        state.listSig = sig;

        const top   = listEl.scrollTop;
        const items = visibleItems();

        if (!state.items.length) {
            listEl.innerHTML = `
<div class="no-conversations">
  <strong>No conversations yet.</strong><br><br>
  Use “New message” below, or open messaging from an appointment.
</div>`;
        } else if (!items.length) {
            listEl.innerHTML = '<div class="no-conversations">No matching conversations.</div>';
        } else {
            listEl.innerHTML = items.map(itemHTML).join('');
        }

        listEl.scrollTop = top;
    }

    function renderUnread(n) {
        n = +n || 0;
        const badge = $('#totalUnread');
        const num   = $('#totalUnreadNum');
        if (badge) badge.style.display = n > 0 ? '' : 'none';
        if (num) num.textContent = n;
        document.title = (n > 0 ? '(' + n + ') ' : '') + 'Messages';
    }


    /* ------------------------------------------------------------------
       "New messages" jump button
    ------------------------------------------------------------------ */

    function showJump() { const j = $('#jumpLatest'); if (j) j.hidden = false; }
    function hideJump() { const j = $('#jumpLatest'); if (j) j.hidden = true; }


    /* ------------------------------------------------------------------
       Polling
    ------------------------------------------------------------------ */

    async function poll() {
        if (state.busy) return;
        state.busy = true;

        try {
            const url = `${cfg.api}?action=poll&conversation=${state.conversationId}&after=${lastId()}`;

            const res = await fetch(url, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            const data = await res.json();

            // The admin switched conversation while this request was in flight.
            if (!data.ok || data.conversationId !== state.conversationId) return;

            if (data.conversations) {
                state.items = data.conversations;
                renderList();
            }

            renderUnread(data.totalUnread);

            if (data.messages && data.messages.length) appendMessages(data.messages);
            if (data.reactions) renderReactions(data.reactions);

        } catch (e) {
            /* offline or session expired: stay silent, try again next tick */
        } finally {
            state.busy = false;
        }
    }

    function schedule() {
        clearTimeout(state.timer);
        state.timer = setTimeout(async () => {
            if (!document.hidden) await poll();
            schedule();
        }, cfg.interval || 4000);
    }


    /* ------------------------------------------------------------------
       Switch conversation without reloading the page
    ------------------------------------------------------------------ */

    async function openConversation(id, push) {
        const url = cfg.base + id;
        panel.classList.add('is-loading');

        try {
            const res = await fetch(url, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'fetch' }
            });
            if (!res.ok) throw new Error('load failed');

            const doc   = new DOMParser().parseFromString(await res.text(), 'text/html');
            const fresh = $('.chat-panel', doc);
            if (!fresh) throw new Error('bad response');

            closePicker();
            panel.innerHTML = fresh.innerHTML;
            state.conversationId = id;

            // The server just marked it as read.
            state.items = state.items.map((it) => it.id === id ? Object.assign({}, it, { unread: 0 }) : it);

            if (push) history.pushState({ id: id }, '', url);

            renderList();
            initPanel();

            if (window.innerWidth <= 720) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });

        } catch (e) {
            window.location.href = url;   // safe fallback: normal page load
        } finally {
            panel.classList.remove('is-loading');
        }
    }

    function initPanel() {
        const b = body();

        if (b) {
            try { renderReactions(JSON.parse(b.dataset.reactions || '{}')); } catch (e) { /* ignore */ }
            scrollBottom(false);
        }

        hideJump();
        $$('.chat-form textarea', panel).forEach(autosize);
    }


    /* ------------------------------------------------------------------
       Events (all delegated, so they survive panel swaps)
    ------------------------------------------------------------------ */

    document.addEventListener('click', (e) => {
        const t = e.target;

        const reactBtn = t.closest('.react-btn');
        if (reactBtn) { togglePicker(reactBtn); return; }

        const pick = t.closest('.reaction-picker button');
        if (pick) {
            const id = state.pickerFor;
            closePicker();
            if (id) react(id, pick.dataset.key);
            return;
        }

        const chip = t.closest('.reaction-chip');
        if (chip) {
            const row = chip.closest('.message-row');
            if (row) react(row.dataset.id, chip.dataset.key);
            return;
        }

        if (t.closest('#jumpLatest')) { scrollBottom(true); hideJump(); return; }

        const item = t.closest('.conversation-item');
        if (item && listEl.contains(item)) {
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            e.preventDefault();

            const id = +item.dataset.id;
            if (id && id !== state.conversationId) openConversation(id, true);
            return;
        }

        if (!picker.hidden && !picker.contains(t)) closePicker();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closePicker();

        const ta = e.target;
        if (ta && ta.matches && ta.matches('.chat-form textarea')
            && e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
            e.preventDefault();
            if (ta.value.trim() !== '') ta.form.requestSubmit();
        }
    });

    document.addEventListener('input', (e) => {
        const t = e.target;

        if (t.matches && t.matches('.chat-form textarea')) autosize(t);

        if (t.id === 'conversationSearch') {
            state.filter = t.value;
            renderList();
        }
    });

    document.addEventListener('submit', async (e) => {
        const form = e.target;
        if (!form.matches || !form.matches('.chat-form')) return;

        e.preventDefault();

        const ta  = $('textarea', form);
        const btn = $('button[type="submit"]', form);
        const text = ta.value.trim();
        if (!text || form.dataset.sending) return;

        form.dataset.sending = '1';
        btn.disabled = true;

        try {
            const fd = new FormData(form);
            fd.set('message', text);

            const r = await api(fd);

            ta.value = '';
            autosize(ta);
            appendMessages([r.message]);
            poll();                       // refresh the list preview right away

        } catch (err) {
            toast(err.message);
        } finally {
            delete form.dataset.sending;
            btn.disabled = false;
            ta.focus();
        }
    });

    // Close the picker if the chat scrolls; show/hide the jump button.
    document.addEventListener('scroll', (e) => {
        if (e.target && e.target.id === 'chatBody') {
            closePicker();
            if (nearBottom()) hideJump();
        }
    }, true);

    window.addEventListener('resize', closePicker);

    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });

    window.addEventListener('popstate', () => {
        const m = location.search.match(/conversation=(\d+)/);
        if (m) openConversation(+m[1], false);
        else window.location.reload();
    });


    /* ------------------------------------------------------------------
       Go
    ------------------------------------------------------------------ */

    state.listSig = sigOf();   // list was already rendered by PHP
    initPanel();
    poll();
    schedule();

})();
