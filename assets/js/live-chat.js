/*
 * live-chat.js
 * Polls the server for new chat messages and updates the page.
 *
 * Requires a config object defined BEFORE this script loads:
 *
 *   window.LIVE_CHAT = {
 *       conversationId: 12,          // 0 if none selected
 *       pollUrl: 'chat_poll.php',
 *       intervalMs: 3000,            // optional
 *       listLinkBase: 'messages.php?conversation='
 *   };
 */
(function () {
    'use strict';

    var cfg = window.LIVE_CHAT || {};

    var SELECTED_ID = parseInt(cfg.conversationId, 10) || 0;
    var POLL_URL    = cfg.pollUrl || 'chat_poll.php';
    var POLL_MS     = cfg.intervalMs || 3000;
    var LINK_BASE   = cfg.listLinkBase || 'messages.php?conversation=';
    var TIMEOUT_MS  = 8000;

    var chatBody = document.getElementById('chatBody');
    var listEl   = document.getElementById('conversationList');

    /* ---------- HELPERS ---------- */

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = (s === null || s === undefined) ? '' : s;
        return d.innerHTML;
    }

    function lastMessageId() {
        var rows = document.querySelectorAll('.message-row[data-id]');
        var max = 0;

        rows.forEach(function (r) {
            var id = parseInt(r.dataset.id, 10) || 0;
            if (id > max) max = id;
        });

        return max;
    }

    function scrollBottom() {
        if (chatBody) chatBody.scrollTop = chatBody.scrollHeight;
    }

    /* ---------- RENDER ---------- */

    function appendMessage(m) {
        if (!chatBody) return;

        // Avoid duplicates
        if (chatBody.querySelector('.message-row[data-id="' + m.id + '"]')) return;

        var empty = chatBody.querySelector('.empty-chat');
        if (empty) empty.remove();

        var row = document.createElement('div');
        row.className = 'message-row ' + (m.mine ? 'mine' : 'theirs');
        row.dataset.id = m.id;

        row.innerHTML =
            '<div class="message-bubble">' +
                '<div class="message-text">' +
                    esc(m.text).replace(/\n/g, '<br>') +
                '</div>' +
                '<span class="message-meta">' +
                    (m.mine ? 'You' : esc(m.sender)) +
                    ' · ' + esc(m.time) +
                '</span>' +
            '</div>';

        chatBody.appendChild(row);
    }

    function renderList(items) {
        if (!listEl || !items.length) return;

        var prevScroll = listEl.scrollTop;

        listEl.innerHTML = items.map(function (c) {
            var active = c.id === SELECTED_ID ? ' active' : '';

            var unread = c.unread > 0
                ? '<span class="unread-count">' + c.unread + '</span>'
                : '';

            var ref = c.ref
                ? '<span class="conversation-reference">' + esc(c.ref) +
                  (c.service ? ' · ' + esc(c.service) : '') +
                  '</span>'
                : '';

            return '<a class="conversation-item' + active +
                   '" href="' + LINK_BASE + c.id + '">' +
                       '<span class="conversation-name">' +
                           '<span>' + esc(c.name) + '</span>' + unread +
                       '</span>' +
                       ref +
                       '<span class="conversation-preview">' + esc(c.preview) + '</span>' +
                   '</a>';
        }).join('');

        listEl.scrollTop = prevScroll;
    }

    function renderTotal(n) {
        var badge = document.getElementById('totalUnread');
        var num   = document.getElementById('totalUnreadNum');

        if (!badge) return;

        badge.style.display = n > 0 ? '' : 'none';
        if (num) num.textContent = n;
    }

    /* ---------- POLLING ---------- */

    var polling   = false;
    var failCount = 0;

    async function poll() {
        if (polling || document.hidden) return;

        polling = true;

        // Abort a hung request so the poller can never get stuck
        var controller = new AbortController();
        var timer = setTimeout(function () { controller.abort(); }, TIMEOUT_MS);

        try {
            var url = POLL_URL +
                '?conversation=' + SELECTED_ID +
                '&after=' + lastMessageId() +
                '&_=' + Date.now();             // defeat caching

            var res = await fetch(url, {
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
                headers: { 'Accept': 'application/json' }
            });

            // Session expired / redirected to login
            if (res.status === 401 || res.status === 403 || res.redirected) {
                window.location.reload();
                return;
            }

            if (!res.ok) throw new Error('HTTP ' + res.status);

            var data = await res.json();
            failCount = 0;

            // No chat open yet, but the first conversation just appeared
            if (!SELECTED_ID && data.conversations && data.conversations.length) {
                window.location.reload();
                return;
            }

            if (data.messages && data.messages.length && chatBody) {
                var nearBottom =
                    chatBody.scrollHeight -
                    chatBody.scrollTop -
                    chatBody.clientHeight < 120;

                data.messages.forEach(appendMessage);

                if (nearBottom) scrollBottom();
            }

            renderList(data.conversations || []);
            renderTotal(data.total_unread || 0);

        } catch (e) {
            failCount++;
            console.warn('Live chat poll failed (' + failCount + '):', e);

            // HTML instead of JSON usually means the session expired
            if (failCount >= 3 && e instanceof SyntaxError) {
                window.location.reload();
            }
        } finally {
            clearTimeout(timer);
            polling = false;
        }
    }

    scrollBottom();

    setInterval(poll, POLL_MS);

    // Catch up immediately when the tab/phone wakes or the network returns
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) poll();
    });
    window.addEventListener('focus', poll);
    window.addEventListener('online', poll);
})();