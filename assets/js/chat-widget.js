/*
|--------------------------------------------------------------------------
| SMART PARISH - SHARED FLOATING CHAT WIDGET
|--------------------------------------------------------------------------
|
| Used by:
| - Admin / Super Admin
| - Parishioner
|
| Features:
| - Floating chat
| - Conversation list
| - Live polling
| - Unread badge
| - Sending messages
| - Emoji reactions
| - Reaction picker
| - Parish Assistant (parishioner only)
| - Quick Assistant questions
| - Automatic AI replies
| - Human handoff
|
|--------------------------------------------------------------------------
*/

(function () {
    'use strict';


    /*
    |--------------------------------------------------------------------------
    | FIND WIDGET ROOT
    |--------------------------------------------------------------------------
    |
    | New parishioner widget:
    |     #chatWidget
    |
    | Older/shared admin widget:
    |     #cw
    |
    */

    var root =
        document.getElementById('chatWidget') ||
        document.getElementById('cw');

    if (!root) {
        return;
    }


    /*
    |--------------------------------------------------------------------------
    | CONFIG
    |--------------------------------------------------------------------------
    */

    var API =
        root.dataset.api ||
        'chat_api.php';

    var BOT_API =
        root.dataset.botApi ||
        '';

    var IS_PARISHIONER =
        BOT_API !== '';

    var POLL_MS = 3000;

    var SUB =
        root.dataset.sub ||
        (
            IS_PARISHIONER
                ? 'Parish Office'
                : 'Admin ↔ Parishioner'
        );

    var EMPTY =
        root.dataset.empty ||
        (
            IS_PARISHIONER
                ? 'Your conversations will appear here.'
                : 'They appear when messaging is opened from an appointment.'
        );


    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    function $(id) {
        return document.getElementById(id);
    }


    function firstElement(ids) {

        for (
            var i = 0;
            i < ids.length;
            i++
        ) {

            var element =
                $(ids[i]);

            if (element) {
                return element;
            }
        }

        return null;
    }


    function esc(value) {

        return String(
            value === null ||
            value === undefined
                ? ''
                : value
        )
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }


    function integer(value) {

        return (
            parseInt(
                value,
                10
            ) || 0
        );
    }


    /*
    |--------------------------------------------------------------------------
    | ELEMENTS
    |--------------------------------------------------------------------------
    |
    | Supports both the newer parishioner IDs and
    | the older Admin widget IDs.
    |
    */

    var toggle =
        firstElement([
            'cwFab',
            'cwToggle'
        ]);

    var panel =
        root.id === 'chatWidget'
            ? root
            : firstElement([
                'cwPanel'
            ]);

    var badge =
        $('cwBadge');

    var list =
        $('cwList');

    var chat =
        firstElement([
            'cwThread',
            'cwChat'
        ]);

    var body =
        $('cwBody');

    var form =
        $('cwForm');

    var back =
        $('cwBack');

    var closeBtn =
        $('cwClose');

    var full =
        firstElement([
            'cwFull'
        ]);

    var openPage =
        firstElement([
            'cwOpenPage'
        ]);

    var title =
        firstElement([
            'cwThreadTitle',
            'cwTitle'
        ]);

    var headerTitle =
        firstElement([
            'cwTitle'
        ]);

    var sub =
        $('cwSub');

    var threadRef =
        $('cwThreadRef');

    var convInput =
        firstElement([
            'cwConversationId',
            'cwConvId'
        ]);

    var errBox =
        $('cwError');

    var emptyBox =
        $('cwEmpty');

    var sideBadge =
        $('sidebarMsgBadge');

    var assistant =
        $('cwAssistant');

    var assistantToggle =
        $('cwAssistantToggle');

    var assistantOptions =
        $('cwAssistantOptions');

    var assistantStatus =
        $('cwAssistantStatus');

    var humanButton =
        $('cwHumanButton');


    /*
    |--------------------------------------------------------------------------
    | REQUIRED ELEMENT CHECK
    |--------------------------------------------------------------------------
    */

    if (
        !toggle ||
        !panel ||
        !list ||
        !chat ||
        !body ||
        !form
    ) {
        console.warn(
            'Smart Parish chat widget: required elements are missing.'
        );

        return;
    }


    var box =
        form.querySelector(
            'textarea'
        );

    var sendBtn =
        firstElement([
            'cwSend'
        ]) ||
        form.querySelector(
            '.cw-send'
        );

    if (
        !box ||
        !sendBtn
    ) {
        return;
    }


    /*
     * Parishioner floating chat: one compact office-hours reminder.
     * Do not disable messages outside office hours.
     */
    if (IS_PARISHIONER) {
        var officeNotice = document.createElement('div');
        officeNotice.className = 'cw-office-notice';
        officeNotice.setAttribute('role', 'note');
        officeNotice.innerHTML =
            '<strong>Parish Office Hours: 8:00 AM–5:00 PM</strong>' +
            '<span>You may send messages anytime. Parish staff respond during office hours.</span>';
        list.parentNode.insertBefore(officeNotice, list);

        var officeStyle = document.createElement('style');
        officeStyle.textContent =
            '#chatWidget .cw-office-notice,#cw .cw-office-notice{' +
            'box-sizing:border-box;padding:10px 14px;margin:8px 10px;' +
            'border:1px solid #e7cf82;border-radius:12px;background:#fff9ed;' +
            'color:#5a4030;font-size:12px;line-height:1.45;flex-shrink:0}' +
            '.cw-office-notice strong{display:block;color:#3b2a1f;margin-bottom:3px}' +
            '.cw-office-notice span{display:block}' +
            '#chatWidget .cw-office-notice[hidden],#cw .cw-office-notice[hidden]{display:none!important}' +
            '#chatWidget #cwEmpty[hidden],#cw #cwEmpty[hidden]{display:none!important}' +
            '#chatWidget #cwList .cw-empty,#cw #cwList .cw-empty{' +
            'text-align:center;padding:24px 14px;line-height:1.7}';
        document.head.appendChild(officeStyle);
    }

    /*
    |--------------------------------------------------------------------------
    | REACTIONS
    |--------------------------------------------------------------------------
    */

    var REACTIONS = {
        like: '👍',
        love: '❤️',
        happy: '😊',
        wow: '😮',
        sad: '😢',
        pray: '🙏'
    };


    var LABELS = {
        like: 'Like',
        love: 'Love',
        happy: 'Happy',
        wow: 'Wow',
        sad: 'Sad',
        pray: 'Pray'
    };


    /*
    |--------------------------------------------------------------------------
    | REACTION ICON
    |--------------------------------------------------------------------------
    */

    var SMILE =
        '<svg ' +
        'viewBox="0 0 24 24" ' +
        'width="15" ' +
        'height="15" ' +
        'fill="none" ' +
        'stroke="currentColor" ' +
        'stroke-width="1.8" ' +
        'stroke-linecap="round" ' +
        'stroke-linejoin="round" ' +
        'aria-hidden="true">' +

            '<circle cx="12" cy="12" r="9"></circle>' +

            '<path ' +
                'd="M8.5 14.2c.9 1.2 2.1 1.8 3.5 1.8s2.6-.6 3.5-1.8">' +
            '</path>' +

            '<path d="M9 9.5h.01M15 9.5h.01"></path>' +

        '</svg>';


    /*
    |--------------------------------------------------------------------------
    | STATE
    |--------------------------------------------------------------------------
    */

    var state = {
        open: false,
        conv: 0,
        name: '',
        ref: ''
    };

    var cursor = 0;

    var expired = false;

    var busy = false;

    var botBusy = false;

    var humanMode = false;

    var tick = 0;

    var listSig = '';

    var pickerFor = 0;

    var pickerBtn = null;


    /*
    |--------------------------------------------------------------------------
    | STORAGE KEY
    |--------------------------------------------------------------------------
    |
    | Separate parishioner/admin widget states.
    |
    */

    var STORAGE_KEY =
        IS_PARISHIONER
            ? 'cw_state_parishioner'
            : 'cw_state_admin';


    /*
    |--------------------------------------------------------------------------
    | RESTORE STATE
    |--------------------------------------------------------------------------
    */

    try {

        var saved =
            JSON.parse(
                sessionStorage.getItem(
                    STORAGE_KEY
                ) || '{}'
            );

        state.open =
            !!saved.open;

        state.conv =
            integer(
                saved.conv
            );

        state.name =
            saved.name || '';

        state.ref =
            saved.ref || '';

    } catch (error) {

        // Ignore invalid storage.
    }


    /*
    |--------------------------------------------------------------------------
    | SAVE STATE
    |--------------------------------------------------------------------------
    */

    function save() {

        try {

            sessionStorage.setItem(
                STORAGE_KEY,
                JSON.stringify(
                    state
                )
            );

        } catch (error) {

            // Ignore storage errors.
        }
    }


    /*
    |--------------------------------------------------------------------------
    | HTTP ERROR
    |--------------------------------------------------------------------------
    */

    function httpError(
        status,
        detail
    ) {

        var error =
            new Error(
                detail ||
                (
                    'HTTP ' +
                    status
                )
            );

        error.status =
            status;

        error.detail =
            detail || '';

        return error;
    }


    /*
    |--------------------------------------------------------------------------
    | PARSE JSON
    |--------------------------------------------------------------------------
    */

    async function parseJson(
        response
    ) {

        try {

            return await response.json();

        } catch (error) {

            throw httpError(
                response.status || 500,
                'Invalid server response.'
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | GET
    |--------------------------------------------------------------------------
    */

    async function get(
        params
    ) {

        var response =
            await fetch(
                API +
                '?' +
                new URLSearchParams(
                    params
                ).toString(),
                {
                    credentials:
                        'same-origin',

                    headers: {
                        'Accept':
                            'application/json'
                    }
                }
            );

        var data =
            await parseJson(
                response
            );

        if (!response.ok) {

            throw httpError(
                response.status,
                data.error ||
                data.message ||
                data.detail ||
                ''
            );
        }

        return data;
    }


    /*
    |--------------------------------------------------------------------------
    | CSRF
    |--------------------------------------------------------------------------
    */

    function csrfFormData() {

        var data =
            new FormData();

        var csrf =
            form.querySelector(
                'input[name="_csrf"], ' +
                'input[name="csrf_token"], ' +
                'input[name="csrf"]'
            );

        if (
            csrf &&
            csrf.name
        ) {

            data.append(
                csrf.name,
                csrf.value
            );
        }

        return data;
    }


    /*
    |--------------------------------------------------------------------------
    | UNREAD BADGE
    |--------------------------------------------------------------------------
    */

    function setBadge(
        number
    ) {

        number =
            integer(number);

        var text =
            number > 99
                ? '99+'
                : String(number);

        if (badge) {

            badge.textContent =
                text;

            badge.hidden =
                number <= 0;
        }

        if (sideBadge) {

            sideBadge.textContent =
                text;

            sideBadge.hidden =
                number <= 0;
        }
    }


    /*
    |--------------------------------------------------------------------------
    | GET UNREAD VALUE
    |--------------------------------------------------------------------------
    */

    function unreadFrom(
        data
    ) {

        if (!data) {
            return 0;
        }

        if (
            data.total_unread !==
            undefined
        ) {

            return integer(
                data.total_unread
            );
        }

        if (
            data.unread_total !==
            undefined
        ) {

            return integer(
                data.unread_total
            );
        }

        if (
            data.unread !==
            undefined
        ) {

            return integer(
                data.unread
            );
        }

        return 0;
    }


    /*
    |--------------------------------------------------------------------------
    | ERROR
    |--------------------------------------------------------------------------
    */

    function showError(
        message
    ) {

        if (!errBox) {
            return;
        }

        errBox.textContent =
            message || '';

        errBox.hidden =
            !message;
    }


    /*
    |--------------------------------------------------------------------------
    | CLEAR BODY
    |--------------------------------------------------------------------------
    */

    function clearBody() {

        body.innerHTML = '';

        cursor = 0;

        closePicker();
    }


    /*
    |--------------------------------------------------------------------------
    | SCROLL
    |--------------------------------------------------------------------------
    */

    function scrollBottom() {

        body.scrollTop =
            body.scrollHeight;
    }


    function nearBottom() {

        return (
            body.scrollHeight -
            body.scrollTop -
            body.clientHeight
        ) < 100;
    }


    /*
    |--------------------------------------------------------------------------
    | AUTO RESIZE TEXTAREA
    |--------------------------------------------------------------------------
    */

    function resizeBox() {

        box.style.height =
            'auto';

        box.style.height =
            Math.min(
                box.scrollHeight,
                110
            ) + 'px';
    }


    box.addEventListener(
        'input',
        resizeBox
    );


    /*
    |--------------------------------------------------------------------------
    | SESSION EXPIRED
    |--------------------------------------------------------------------------
    */

    function expire() {

        if (expired) {
            return;
        }

        expired = true;

        showError(
            'Your session has expired. Please sign in again.'
        );

        if (!state.conv) {

            listSig = '';

            list.innerHTML =
                '<div class="cw-empty">' +

                    '<strong>Session expired.</strong>' +

                    '<br>' +

                    'Please sign in again.' +

                '</div>';
        }
    }


    /*
    |--------------------------------------------------------------------------
    | ERROR HANDLER
    |--------------------------------------------------------------------------
    */

    function handleError(
        error
    ) {

        if (!error) {
            return;
        }

        if (
            error.status === 401 ||
            error.status === 419
        ) {

            expire();

            return;
        }

        if (
            error.status === 404 &&
            state.conv
        ) {

            resetToList();

            return;
        }

        if (state.conv) {

            showError(
                error.detail ||
                'Could not load this conversation. Retrying...'
            );

        } else {

            list.innerHTML =
                '<div class="cw-empty">' +

                    '<strong>Could not load messages.</strong>' +

                    '<br>' +

                    'Please try again.' +

                '</div>';

            listSig = '';
        }
    }


    /*
    |--------------------------------------------------------------------------
    | PANEL VISIBILITY
    |--------------------------------------------------------------------------
    */

    function setPanelVisible(
        visible
    ) {

        if (visible) {

            panel.hidden =
                false;

            panel.setAttribute(
                'aria-hidden',
                'false'
            );

            toggle.setAttribute(
                'aria-expanded',
                'true'
            );

        } else {

            panel.hidden =
                true;

            panel.setAttribute(
                'aria-hidden',
                'true'
            );

            toggle.setAttribute(
                'aria-expanded',
                'false'
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | SHOW CORRECT VIEW
    |--------------------------------------------------------------------------
    */

    function showView() {

        if (state.conv) {

            if (typeof officeNotice !== 'undefined') officeNotice.hidden = true;
            list.hidden =
                true;

            chat.hidden =
                false;

            if (emptyBox) {
                emptyBox.hidden =
                    true;
            }

            if (back) {
                back.hidden =
                    false;
            }

            if (title) {

                title.textContent =
                    state.name ||
                    'Parish Office';
            }

            if (
                threadRef
            ) {

                threadRef.textContent =
                    state.ref || '';
            }

            if (
                sub &&
                root.id !== 'chatWidget'
            ) {

                sub.textContent =
                    state.ref ||
                    SUB;
            }

            if (full) {

                full.href =
                    'messages.php?conversation=' +
                    state.conv;
            }

            if (openPage) {

                openPage.href =
                    'messages.php?conversation=' +
                    state.conv;
            }

            if (convInput) {

                convInput.value =
                    state.conv;
            }

        } else {

            if (typeof officeNotice !== 'undefined') officeNotice.hidden = false;
            list.hidden =
                false;

            chat.hidden =
                true;

            if (back) {
                back.hidden =
                    true;
            }

            if (headerTitle) {

                headerTitle.textContent =
                    'Messages';
            }

            if (sub) {

                sub.textContent =
                    SUB;
            }

            if (full) {

                full.href =
                    'messages.php';
            }

            if (openPage) {

                openPage.href =
                    'messages.php';
            }

            if (convInput) {

                convInput.value =
                    '';
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | RESET TO LIST
    |--------------------------------------------------------------------------
    */

    function resetToList() {

        state.conv = 0;

        state.name = '';

        state.ref = '';

        humanMode =
            false;

        clearBody();

        showError('');

        save();

        showView();

        refreshList()
            .catch(
                handleError
            );
    }


    /*
    |--------------------------------------------------------------------------
    | CONVERSATION TIMESTAMP
    |--------------------------------------------------------------------------
    */

    function conversationTimestamp(
        item
    ) {

        if (
            item.sort_ts !== undefined &&
            item.sort_ts !== null &&
            item.sort_ts !== ''
        ) {

            var numeric =
                Number(
                    item.sort_ts
                );

            if (!isNaN(numeric)) {
                return numeric;
            }
        }

        var possible = [
            item.last_message_at,
            item.updated_at,
            item.time
        ];

        for (
            var i = 0;
            i < possible.length;
            i++
        ) {

            if (!possible[i]) {
                continue;
            }

            var parsed =
                Date.parse(
                    possible[i]
                );

            if (!isNaN(parsed)) {
                return parsed;
            }
        }

        return (
            Number(item.id) ||
            0
        );
    }


    /*
    |--------------------------------------------------------------------------
    | NORMALIZE CONVERSATION
    |--------------------------------------------------------------------------
    */

    function normalizeConversation(
        item
    ) {

        item =
            item || {};

        return {
            id:
                integer(
                    item.id
                ),

            name:
                item.name ||
                item.subject ||
                item.parishioner_name ||
                'Parish Office',

            ref:
                item.ref ||
                item.reference ||
                item.reference_no ||
                '',

            service:
                item.service ||
                item.service_type ||
                '',

            preview:
                item.preview ||
                item.last_message ||
                'No messages yet.',

            unread:
                integer(
                    item.unread !== undefined
                        ? item.unread
                        : item.unread_count
                ),

            sort_ts:
                item.sort_ts,

            last_message_at:
                item.last_message_at,

            updated_at:
                item.updated_at,

            time:
                item.time
        };
    }


    /*
    |--------------------------------------------------------------------------
    | RENDER CONVERSATION LIST
    |--------------------------------------------------------------------------
    */

    function renderList(
        items
    ) {

        items =
            Array.isArray(items)
                ? items.map(
                    normalizeConversation
                )
                : [];

        items.sort(
            function (
                a,
                b
            ) {

                return (
                    conversationTimestamp(b) -
                    conversationTimestamp(a)
                );
            }
        );

        var signature =
            JSON.stringify(
                items
            );

        if (
            signature === listSig
        ) {
            return;
        }

        listSig =
            signature;

        if (!items.length) {

            list.innerHTML =
                '<div class="cw-empty">' +

                    '<strong>No conversations yet.</strong>' +

                    '<br>' +

                    esc(EMPTY) +

                '</div>';

            // The HTML already contains a second empty-state panel and
            // another New message button. Keep only the list's empty state.
            if (emptyBox) {
                emptyBox.hidden = true;
            }

            return;
        }

        if (emptyBox) {
            emptyBox.hidden =
                true;
        }

        var previousScroll =
            list.scrollTop;

        list.innerHTML =
            items.map(
                function (
                    conversation
                ) {

                    var unread = '';

                    if (
                        conversation.unread > 0
                    ) {

                        unread =
                            '<span class="cw-unread">' +
                                esc(
                                    conversation.unread > 99
                                        ? '99+'
                                        : conversation.unread
                                ) +
                            '</span>';
                    }

                    var reference = '';

                    if (
                        conversation.ref
                    ) {

                        reference =
                            '<span class="cw-item-ref">' +

                                esc(
                                    conversation.ref
                                ) +

                                (
                                    conversation.service
                                        ? ' · ' +
                                          esc(
                                              conversation.service
                                          )
                                        : ''
                                ) +

                            '</span>';
                    }

                    return (

                        '<button ' +

                            'type="button" ' +

                            'class="cw-item" ' +

                            'data-id="' +
                                esc(
                                    conversation.id
                                ) +
                            '" ' +

                            'data-name="' +
                                esc(
                                    conversation.name
                                ) +
                            '" ' +

                            'data-ref="' +
                                esc(
                                    conversation.ref
                                ) +
                            '">' +


                            '<span class="cw-item-name">' +

                                '<span>' +
                                    esc(
                                        conversation.name
                                    ) +
                                '</span>' +

                                unread +

                            '</span>' +


                            reference +


                            '<span class="cw-item-preview">' +

                                esc(
                                    conversation.preview
                                ) +

                            '</span>' +


                        '</button>'
                    );
                }
            )
            .join('');

        list.scrollTop =
            previousScroll;
    }


    /*
    |--------------------------------------------------------------------------
    | NORMALIZE MESSAGE
    |--------------------------------------------------------------------------
    */

    function normalizeMessage(
        message
    ) {

        message =
            message || {};

        return {
            id:
                integer(
                    message.id
                ),

            mine:
                !!message.mine,

            bot:
                !!message.bot,

            sender:
                message.sender ||
                message.sender_name ||
                (
                    message.bot
                        ? 'Parish Assistant'
                        : 'Parish Office'
                ),

            text:
                message.text !== undefined
                    ? message.text
                    : (
                        message.message !== undefined
                            ? message.message
                            : ''
                    ),

            time:
                message.time ||
                message.created_at ||
                '',

            reactions:
                Array.isArray(
                    message.reactions
                )
                    ? message.reactions
                    : []
        };
    }


    /*
    |--------------------------------------------------------------------------
    | APPEND MESSAGE
    |--------------------------------------------------------------------------
    */

    function appendMessage(
        rawMessage
    ) {

        var message =
            normalizeMessage(
                rawMessage
            );

        if (!message.id) {
            return;
        }

        var existing =
            body.querySelector(
                '.cw-row[data-id="' +
                message.id +
                '"]'
            );

        if (existing) {

            if (
                message.reactions.length
            ) {

                renderReactionArray(
                    message.id,
                    message.reactions
                );
            }

            return;
        }

        var empty =
            body.querySelector(
                '.cw-empty'
            );

        if (empty) {
            empty.remove();
        }

        var row =
            document.createElement(
                'div'
            );

        row.className =
            'cw-row ' +
            (
                message.mine
                    ? 'mine'
                    : 'theirs'
            ) +
            (
                message.bot
                    ? ' bot'
                    : ''
            );

        row.dataset.id =
            message.id;

        var senderLabel =
            message.mine
                ? 'You'
                : (
                    message.bot
                        ? 'Parish Assistant'
                        : message.sender
                );

        var botLabel =
            message.bot
                ? (
                    '<div class="cw-bot-label">' +
                        '<span>✨</span>' +
                        '<span>Parish Assistant</span>' +
                    '</div>'
                )
                : '';

        row.innerHTML =

            '<div class="cw-bubble">' +

                botLabel +

                '<div class="cw-text">' +

                    esc(
                        message.text
                    )
                    .replace(
                        /\n/g,
                        '<br>'
                    ) +

                '</div>' +

                '<span class="cw-meta">' +

                    '<span class="cw-meta-text">' +

                        esc(
                            senderLabel
                        ) +

                        (
                            message.time
                                ? ' · ' +
                                  esc(
                                      message.time
                                  )
                                : ''
                        ) +

                    '</span>' +

                    '<button ' +
                        'type="button" ' +
                        'class="cw-react-btn" ' +
                        'aria-label="React to this message" ' +
                        'title="React">' +

                        SMILE +

                    '</button>' +

                '</span>' +

                '<div class="cw-reactions"></div>' +

            '</div>';

        body.appendChild(
            row
        );

        if (
            message.reactions.length
        ) {

            renderReactionArray(
                message.id,
                message.reactions
            );
        }

        cursor =
            Math.max(
                cursor,
                message.id
            );
    }


    /*
    |--------------------------------------------------------------------------
    | NORMALIZE REACTION
    |--------------------------------------------------------------------------
    */

    function normalizeReaction(
        reaction
    ) {

        reaction =
            reaction || {};

        var key =
            reaction.key ||
            reaction.reaction ||
            '';

        var emoji =
            reaction.emoji ||
            REACTIONS[key] ||
            '';

        return {
            key:
                key,

            emoji:
                emoji,

            count:
                integer(
                    reaction.count
                ) || 1,

            mine:
                !!reaction.mine,

            names:
                Array.isArray(
                    reaction.names
                )
                    ? reaction.names
                    : []
        };
    }


    /*
    |--------------------------------------------------------------------------
    | RENDER REACTION ARRAY
    |--------------------------------------------------------------------------
    */

    function renderReactionArray(
        messageId,
        items
    ) {

        var row =
            body.querySelector(
                '.cw-row[data-id="' +
                messageId +
                '"]'
            );

        if (!row) {
            return;
        }

        var holder =
            row.querySelector(
                '.cw-reactions'
            );

        if (!holder) {
            return;
        }

        items =
            Array.isArray(items)
                ? items.map(
                    normalizeReaction
                )
                : [];

        items =
            items.filter(
                function (
                    reaction
                ) {

                    return (
                        reaction.key &&
                        reaction.emoji &&
                        reaction.count > 0
                    );
                }
            );

        var signature =
            JSON.stringify(
                items
            );

        if (
            holder.dataset.sig ===
            signature
        ) {
            return;
        }

        holder.dataset.sig =
            signature;

        holder.innerHTML =
            items.map(
                function (
                    reaction
                ) {

                    var label =
                        LABELS[
                            reaction.key
                        ] ||
                        reaction.key;

                    var tooltip =
                        label;

                    if (
                        reaction.names.length
                    ) {

                        tooltip +=
                            ': ' +
                            reaction.names.join(
                                ', '
                            );
                    }

                    return (

                        '<button ' +

                            'type="button" ' +

                            'class="cw-chip' +
                                (
                                    reaction.mine
                                        ? ' mine'
                                        : ''
                                ) +
                            '" ' +

                            'data-key="' +
                                esc(
                                    reaction.key
                                ) +
                            '" ' +

                            'title="' +
                                esc(
                                    tooltip
                                ) +
                            '">' +

                            '<span>' +
                                esc(
                                    reaction.emoji
                                ) +
                            '</span>' +

                            '<b>' +
                                esc(
                                    reaction.count
                                ) +
                            '</b>' +

                        '</button>'
                    );
                }
            )
            .join('');

        holder.classList.toggle(
            'has',
            items.length > 0
        );
    }


    /*
    |--------------------------------------------------------------------------
    | RENDER REACTION MAP
    |--------------------------------------------------------------------------
    */

    function renderReactions(
        map
    ) {

        if (!map) {
            return;
        }

        /*
         * Some API responses return:
         *
         * reactions: [
         *     {reaction:"like", ...}
         * ]
         *
         * when reacting to one message.
         */

        if (
            Array.isArray(map)
        ) {

            if (pickerFor) {

                renderReactionArray(
                    pickerFor,
                    map
                );
            }

            return;
        }

        Object.keys(
            map
        ).forEach(
            function (
                messageId
            ) {

                renderReactionArray(
                    messageId,
                    map[messageId]
                );
            }
        );
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE REACTION PICKER
    |--------------------------------------------------------------------------
    |
    | Use existing #cwPicker when provided by PHP.
    | Otherwise create one for compatibility with Admin.
    |
    */

    var picker =
        $('cwPicker');

    if (!picker) {

        picker =
            document.createElement(
                'div'
            );

        picker.id =
            'cwPicker';

        picker.className =
            'cw-picker';

        picker.hidden =
            true;

        picker.innerHTML =
            Object.keys(
                REACTIONS
            )
            .map(
                function (
                    key
                ) {

                    return (

                        '<button ' +
                            'type="button" ' +
                            'data-reaction="' +
                                key +
                            '" ' +
                            'title="' +
                                LABELS[key] +
                            '" ' +
                            'aria-label="' +
                                LABELS[key] +
                            '">' +

                            REACTIONS[key] +

                        '</button>'
                    );
                }
            )
            .join('');

        document.body.appendChild(
            picker
        );
    }


    /*
    |--------------------------------------------------------------------------
    | CLOSE PICKER
    |--------------------------------------------------------------------------
    */

    function closePicker() {

        if (!picker) {
            return;
        }

        picker.hidden =
            true;

        if (pickerBtn) {

            pickerBtn.classList.remove(
                'open'
            );
        }

        pickerBtn = null;

        pickerFor = 0;
    }


    /*
    |--------------------------------------------------------------------------
    | OPEN PICKER
    |--------------------------------------------------------------------------
    */

    function openPicker(
        button
    ) {

        if (
            !picker.hidden &&
            pickerBtn === button
        ) {

            closePicker();

            return;
        }

        closePicker();

        var row =
            button.closest(
                '.cw-row'
            );

        if (!row) {
            return;
        }

        pickerFor =
            integer(
                row.dataset.id
            );

        if (!pickerFor) {
            return;
        }

        pickerBtn =
            button;

        button.classList.add(
            'open'
        );

        var mine =
            row.querySelector(
                '.cw-chip.mine'
            );

        var myKey =
            mine
                ? mine.dataset.key
                : '';

        Array.prototype.forEach.call(
            picker.querySelectorAll(
                'button'
            ),
            function (
                reactionButton
            ) {

                var key =
                    reactionButton.dataset.reaction ||
                    reactionButton.dataset.key ||
                    '';

                reactionButton.classList.toggle(
                    'active',
                    key === myKey
                );
            }
        );

        picker.hidden =
            false;

        var rect =
            button.getBoundingClientRect();

        var pickerWidth =
            picker.offsetWidth ||
            250;

        var pickerHeight =
            picker.offsetHeight ||
            46;

        var top =
            rect.top -
            pickerHeight -
            8;

        if (top < 8) {

            top =
                rect.bottom +
                8;
        }

        var left =
            rect.left +
            (
                rect.width / 2
            ) -
            (
                pickerWidth / 2
            );

        left =
            Math.max(
                8,
                Math.min(
                    left,
                    window.innerWidth -
                    pickerWidth -
                    8
                )
            );

        picker.style.top =
            top + 'px';

        picker.style.left =
            left + 'px';
    }


    /*
    |--------------------------------------------------------------------------
    | SEND REACTION
    |--------------------------------------------------------------------------
    */

    async function react(
        messageId,
        key
    ) {

        if (
            !messageId ||
            !REACTIONS[key]
        ) {
            return;
        }

        try {

            var data =
                csrfFormData();

            data.set(
                'action',
                'react'
            );

            data.set(
                'message_id',
                messageId
            );

            data.set(
                'reaction',
                key
            );

            var response =
                await fetch(
                    API,
                    {
                        method:
                            'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'Accept':
                                'application/json'
                        },

                        body:
                            data
                    }
                );

            var result =
                await parseJson(
                    response
                );

            if (!response.ok) {

                throw httpError(
                    response.status,
                    result.error ||
                    result.message ||
                    'Unable to save the reaction.'
                );
            }

            if (!result.ok) {

                throw new Error(
                    result.error ||
                    result.message ||
                    'Unable to save the reaction.'
                );
            }

            showError('');

            /*
             * New parishioner API:
             * reactions = array
             */

            if (
                Array.isArray(
                    result.reactions
                )
            ) {

                renderReactionArray(
                    messageId,
                    result.reactions
                );

            /*
             * Older Admin API:
             * reactions = map
             */

            } else {

                renderReactions(
                    result.reactions ||
                    {}
                );
            }

            closePicker();

        } catch (error) {

            if (
                error &&
                (
                    error.status === 401 ||
                    error.status === 419
                )
            ) {

                expire();

                return;
            }

            showError(
                error.detail ||
                error.message ||
                'Unable to save the reaction.'
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | BODY CLICK
    |--------------------------------------------------------------------------
    */

    body.addEventListener(
        'click',
        function (
            event
        ) {

            var reactionButton =
                event.target.closest(
                    '.cw-react-btn'
                );

            if (reactionButton) {

                event.preventDefault();

                event.stopPropagation();

                openPicker(
                    reactionButton
                );

                return;
            }

            var chip =
                event.target.closest(
                    '.cw-chip'
                );

            if (chip) {

                var row =
                    chip.closest(
                        '.cw-row'
                    );

                if (row) {

                    react(
                        integer(
                            row.dataset.id
                        ),
                        chip.dataset.key
                    );
                }
            }
        }
    );


    /*
    |--------------------------------------------------------------------------
    | PICK REACTION
    |--------------------------------------------------------------------------
    */

    picker.addEventListener(
        'click',
        function (
            event
        ) {

            var button =
                event.target.closest(
                    'button'
                );

            if (!button) {
                return;
            }

            var key =
                button.dataset.reaction ||
                button.dataset.key ||
                '';

            var messageId =
                pickerFor;

            closePicker();

            if (
                messageId &&
                key
            ) {

                react(
                    messageId,
                    key
                );
            }
        }
    );


    /*
    |--------------------------------------------------------------------------
    | CLOSE PICKER OUTSIDE
    |--------------------------------------------------------------------------
    */

    document.addEventListener(
        'click',
        function (
            event
        ) {

            if (
                !picker.hidden &&
                !picker.contains(
                    event.target
                ) &&
                !event.target.closest(
                    '.cw-react-btn'
                )
            ) {

                closePicker();
            }
        }
    );


    document.addEventListener(
        'keydown',
        function (
            event
        ) {

            if (
                event.key === 'Escape'
            ) {

                closePicker();
            }
        }
    );


    body.addEventListener(
        'scroll',
        closePicker
    );


    window.addEventListener(
        'resize',
        closePicker
    );


    /*
    |--------------------------------------------------------------------------
    | REFRESH CONVERSATION LIST
    |--------------------------------------------------------------------------
    */

    async function refreshList() {

        var data =
            await get({
                action: 'list'
            });

        setBadge(
            unreadFrom(
                data
            )
        );

        if (state.conv) {
            return;
        }

        renderList(
            data.conversations ||
            data.items ||
            []
        );
    }


    /*
    |--------------------------------------------------------------------------
    | LOAD MESSAGES
    |--------------------------------------------------------------------------
    */

    async function loadMessages(
        forceAll
    ) {

        var requested =
            state.conv;

        if (!requested) {
            return;
        }

        var after =
            forceAll
                ? 0
                : cursor;

        var data =
            await get({
                action:
                    'messages',

                conversation:
                    requested,

                after:
                    after
            });

        if (
            state.conv !==
            requested
        ) {
            return;
        }

        if (
            data.conversation
        ) {

            state.name =
                data.conversation.name ||
                data.conversation.subject ||
                state.name;

            state.ref =
                data.conversation.ref ||
                data.conversation.reference ||
                data.conversation.reference_no ||
                state.ref;

            if (title) {

                title.textContent =
                    state.name ||
                    'Parish Office';
            }

            if (threadRef) {

                threadRef.textContent =
                    state.ref || '';
            }

            if (
                sub &&
                root.id !== 'chatWidget'
            ) {

                sub.textContent =
                    state.ref ||
                    SUB;
            }
        }

        if (
            data.human_active
        ) {

            humanMode =
                true;
        }

        var stick =
            after === 0 ||
            nearBottom();

        var messages =
            Array.isArray(
                data.messages
            )
                ? data.messages
                : [];

        messages.forEach(
            function (
                message
            ) {

                appendMessage(
                    message
                );

                cursor =
                    Math.max(
                        cursor,
                        integer(
                            message.id
                        )
                    );
            }
        );

        if (
            after === 0 &&
            !body.children.length
        ) {

            body.innerHTML =
                '<div class="cw-empty">' +

                    'No messages yet.' +

                    '<br>' +

                    'Send a message to start the conversation.' +

                '</div>';
        }

        renderReactions(
            data.reactions ||
            {}
        );

        /*
         * Some APIs return reactions
         * inside each message instead.
         */

        messages.forEach(
            function (
                message
            ) {

                if (
                    Array.isArray(
                        message.reactions
                    )
                ) {

                    renderReactionArray(
                        message.id,
                        message.reactions
                    );
                }
            }
        );

        if (stick) {
            scrollBottom();
        }

        setBadge(
            unreadFrom(
                data
            )
        );

        save();
    }


    /*
    |--------------------------------------------------------------------------
    | OPEN CONVERSATION
    |--------------------------------------------------------------------------
    */

    function openConversation(
        id,
        name,
        ref
    ) {

        state.conv =
            integer(id);

        state.name =
            name || '';

        state.ref =
            ref || '';

        humanMode =
            false;

        clearBody();

        showError('');

        save();

        showView();

        loadMessages(
            true
        )
        .catch(
            handleError
        );
    }


    /*
    |--------------------------------------------------------------------------
    | OPEN PANEL
    |--------------------------------------------------------------------------
    */

    function openPanel() {

        state.open =
            true;

        setPanelVisible(
            true
        );

        save();

        showView();

        if (state.conv) {

            clearBody();

            loadMessages(
                true
            )
            .catch(
                handleError
            );

        } else {

            refreshList()
                .catch(
                    handleError
                );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | CLOSE PANEL
    |--------------------------------------------------------------------------
    */

    function closePanel() {

        state.open =
            false;

        setPanelVisible(
            false
        );

        closePicker();

        save();
    }


    /*
    |--------------------------------------------------------------------------
    | TOGGLE PANEL
    |--------------------------------------------------------------------------
    */

    toggle.addEventListener(
        'click',
        function () {

            if (state.open) {

                closePanel();

            } else {

                openPanel();
            }
        }
    );


    /*
    |--------------------------------------------------------------------------
    | CLOSE BUTTON
    |--------------------------------------------------------------------------
    */

    if (closeBtn) {

        closeBtn.addEventListener(
            'click',
            closePanel
        );
    }


    /*
    |--------------------------------------------------------------------------
    | BACK
    |--------------------------------------------------------------------------
    */

    if (back) {

        back.addEventListener(
            'click',
            resetToList
        );
    }


    /*
    |--------------------------------------------------------------------------
    | CLICK CONVERSATION
    |--------------------------------------------------------------------------
    */

    list.addEventListener(
        'click',
        function (
            event
        ) {

            var item =
                event.target.closest(
                    '.cw-item'
                );

            if (!item) {
                return;
            }

            openConversation(
                integer(
                    item.dataset.id
                ),
                item.dataset.name,
                item.dataset.ref
            );
        }
    );


    /*
    |--------------------------------------------------------------------------
    | PARISH ASSISTANT
    |--------------------------------------------------------------------------
    */

    function setAssistantBusy(
        active,
        text
    ) {

        botBusy =
            !!active;

        if (
            assistantStatus
        ) {

            assistantStatus.textContent =
                text ||
                'Parish Assistant is thinking...';

            assistantStatus.hidden =
                !active;
        }

        if (
            assistantOptions
        ) {

            Array.prototype.forEach.call(
                assistantOptions.querySelectorAll(
                    'button'
                ),
                function (
                    button
                ) {

                    button.disabled =
                        !!active;
                }
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | BOT REQUEST
    |--------------------------------------------------------------------------
    */

    async function callAssistant(
        action,
        extra
    ) {

        if (
            !IS_PARISHIONER ||
            !BOT_API ||
            !state.conv
        ) {
            return null;
        }

        var data =
            csrfFormData();

        data.set(
            'action',
            action
        );

        data.set(
            'conversation_id',
            state.conv
        );

        Object.keys(
            extra || {}
        ).forEach(
            function (
                key
            ) {

                data.set(
                    key,
                    extra[key]
                );
            }
        );

        var response =
            await fetch(
                BOT_API,
                {
                    method:
                        'POST',

                    credentials:
                        'same-origin',

                    headers: {
                        'Accept':
                            'application/json'
                    },

                    body:
                        data
                }
            );

        var result =
            await parseJson(
                response
            );

        if (!response.ok) {

            throw httpError(
                response.status,
                result.error ||
                result.message ||
                'The Parish Assistant is unavailable.'
            );
        }

        if (!result.ok) {

            throw new Error(
                result.error ||
                result.message ||
                'The Parish Assistant is unavailable.'
            );
        }

        if (
            result.human_active
        ) {

            humanMode =
                true;
        }

        var returned = [];

        if (
            Array.isArray(
                result.messages
            )
        ) {

            returned =
                result.messages;

        } else if (
            result.message
        ) {

            returned = [
                result.message
            ];
        }

        returned.forEach(
            function (
                message
            ) {

                if (message) {

                    appendMessage(
                        message
                    );
                }
            }
        );

        if (
            returned.length
        ) {

            scrollBottom();
        }

        return result;
    }


    /*
    |--------------------------------------------------------------------------
    | ASSISTANT TOGGLE
    |--------------------------------------------------------------------------
    */

    if (
        IS_PARISHIONER &&
        assistantToggle &&
        assistantOptions
    ) {

        assistantToggle.addEventListener(
            'click',
            function () {

                assistantOptions.hidden =
                    !assistantOptions.hidden;

                assistantToggle.textContent =
                    assistantOptions.hidden
                        ? 'Ask Assistant'
                        : 'Hide Options';
            }
        );
    }


    /*
    |--------------------------------------------------------------------------
    | QUICK ASSISTANT QUESTIONS
    |--------------------------------------------------------------------------
    */

    if (
        IS_PARISHIONER &&
        assistantOptions
    ) {

        assistantOptions.addEventListener(
            'click',
            async function (
                event
            ) {

                var button =
                    event.target.closest(
                        '[data-bot-question]'
                    );

                if (
                    !button ||
                    botBusy ||
                    !state.conv
                ) {
                    return;
                }

                var question =
                    (
                        button.dataset.botQuestion ||
                        ''
                    ).trim();

                if (!question) {
                    return;
                }

                showError('');

                setAssistantBusy(
                    true,
                    'Parish Assistant is thinking...'
                );

                try {

                    await callAssistant(
                        'ask_text',
                        {
                            message:
                                question
                        }
                    );

                } catch (error) {

                    console.error(
                        'Parish Assistant error:',
                        error
                    );

                    showError(
                        error.detail ||
                        error.message ||
                        'The Parish Assistant could not answer right now.'
                    );

                } finally {

                    setAssistantBusy(
                        false
                    );
                }
            }
        );
    }


    /*
    |--------------------------------------------------------------------------
    | HUMAN HANDOFF
    |--------------------------------------------------------------------------
    */

    if (
        IS_PARISHIONER &&
        humanButton
    ) {

        humanButton.addEventListener(
            'click',
            async function () {

                if (
                    botBusy ||
                    !state.conv
                ) {
                    return;
                }

                showError('');

                setAssistantBusy(
                    true,
                    'Connecting you with the Parish Office...'
                );

                try {

                    await callAssistant(
                        'human',
                        {}
                    );

                    humanMode =
                        true;

                    if (
                        assistantOptions
                    ) {

                        assistantOptions.hidden =
                            true;
                    }

                    if (
                        assistantToggle
                    ) {

                        assistantToggle.textContent =
                            'Parish Office';
                    }

                } catch (error) {

                    console.error(
                        'Parish Office handoff error:',
                        error
                    );

                    showError(
                        error.detail ||
                        error.message ||
                        'Unable to contact the Parish Office right now.'
                    );

                } finally {

                    setAssistantBusy(
                        false
                    );
                }
            }
        );
    }


    /*
    |--------------------------------------------------------------------------
    | SEND MESSAGE
    |--------------------------------------------------------------------------
    */

    form.addEventListener(
        'submit',
        async function (
            event
        ) {

            event.preventDefault();

            if (
                !state.conv ||
                box.value.trim() === '' ||
                sendBtn.disabled
            ) {
                return;
            }

            var sentTo =
                state.conv;

            var text =
                box.value.trim();

            sendBtn.disabled =
                true;

            var oldSendText =
                sendBtn.textContent;

            sendBtn.textContent =
                'Sending...';

            showError('');

            try {

                var data =
                    new FormData(
                        form
                    );

                data.set(
                    'action',
                    'send'
                );

                data.set(
                    'conversation_id',
                    sentTo
                );

                data.set(
                    'message',
                    text
                );

                data.set(
                    'ui',
                    'widget'
                );

                var response =
                    await fetch(
                        API,
                        {
                            method:
                                'POST',

                            credentials:
                                'same-origin',

                            headers: {
                                'Accept':
                                    'application/json'
                            },

                            body:
                                data
                        }
                    );

                var result =
                    await parseJson(
                        response
                    );

                if (!response.ok) {

                    throw httpError(
                        response.status,
                        result.error ||
                        result.message ||
                        'Unable to send the message.'
                    );
                }

                if (!result.ok) {

                    throw new Error(
                        result.error ||
                        result.message ||
                        'Unable to send the message.'
                    );
                }

                box.value = '';

                resizeBox();

                if (
                    state.conv ===
                    sentTo
                ) {

                    if (
                        result.message
                    ) {

                        appendMessage(
                            result.message
                        );
                    }

                    if (
                        Array.isArray(
                            result.messages
                        )
                    ) {

                        result.messages.forEach(
                            function (
                                message
                            ) {

                                appendMessage(
                                    message
                                );
                            }
                        );
                    }

                    scrollBottom();
                }


                /*
                |--------------------------------------------------------------------------
                | PARISHIONER AUTO ASSISTANT
                |--------------------------------------------------------------------------
                |
                | IMPORTANT:
                |
                | chat_api.php has already saved the parishioner's message.
                | We only tell chat_bot.php to respond to the latest message.
                |
                */

                if (
                    IS_PARISHIONER &&
                    !humanMode &&
                    state.conv === sentTo
                ) {

                    setAssistantBusy(
                        true,
                        'Parish Assistant is thinking...'
                    );

                    try {

                        var botResult =
                            await callAssistant(
                                'auto',
                                {}
                            );

                        if (
                            botResult &&
                            botResult.human_active
                        ) {

                            humanMode =
                                true;
                        }

                    } catch (botError) {

                        /*
                         * Do NOT tell the user that their
                         * message failed. Their message was
                         * already successfully saved.
                         */

                        console.error(
                            'Automatic Parish Assistant error:',
                            botError
                        );

                    } finally {

                        setAssistantBusy(
                            false
                        );
                    }
                }

            } catch (error) {

                if (
                    error &&
                    (
                        error.status === 401 ||
                        error.status === 419
                    )
                ) {

                    expire();

                } else {

                    showError(
                        error.detail ||
                        error.message ||
                        'Unable to send the message. Please try again.'
                    );
                }

            } finally {

                sendBtn.disabled =
                    false;

                sendBtn.textContent =
                    oldSendText ||
                    'Send';

                box.focus();
            }
        }
    );


    /*
    |--------------------------------------------------------------------------
    | ENTER = SEND
    |--------------------------------------------------------------------------
    |
    | Shift + Enter = new line
    |
    */

    box.addEventListener(
        'keydown',
        function (
            event
        ) {

            if (
                event.key === 'Enter' &&
                !event.shiftKey &&
                !event.isComposing
            ) {

                event.preventDefault();

                if (
                    box.value.trim() !== ''
                ) {

                    if (
                        typeof form.requestSubmit ===
                        'function'
                    ) {

                        form.requestSubmit();

                    } else {

                        sendBtn.click();
                    }
                }
            }
        }
    );


    /*
    |--------------------------------------------------------------------------
    | LIVE POLLING
    |--------------------------------------------------------------------------
    */

    async function pollOnce() {

        if (
            busy ||
            expired ||
            document.hidden
        ) {
            return;
        }

        busy =
            true;

        try {

            if (
                state.open &&
                state.conv
            ) {

                await loadMessages(
                    false
                );

            } else if (
                state.open
            ) {

                await refreshList();

            } else if (
                tick % 3 === 0
            ) {

                await refreshList();
            }

        } catch (error) {

            handleError(
                error
            );

        } finally {

            busy =
                false;
        }
    }


    /*
    |--------------------------------------------------------------------------
    | POLLING TIMER
    |--------------------------------------------------------------------------
    */

    window.setInterval(
        function () {

            tick++;

            pollOnce();

        },
        POLL_MS
    );


    /*
    |--------------------------------------------------------------------------
    | TAB ACTIVE
    |--------------------------------------------------------------------------
    */

    document.addEventListener(
        'visibilitychange',
        function () {

            if (
                !document.hidden
            ) {

                pollOnce();
            }
        }
    );


    /*
    |--------------------------------------------------------------------------
    | INITIALIZE
    |--------------------------------------------------------------------------
    */

    showView();

    if (state.open) {

        openPanel();

    } else {

        setPanelVisible(
            false
        );

        refreshList()
            .catch(
                handleError
            );
    }

})();