/* Site-owned live agent chat widget (customers / guests). Near-live delivery by polling,
   automatic reconnection, pending-message queue that survives network loss. No third-party service. */
(function () {
    'use strict';
    var root = document.getElementById('chat-root');
    if (!root) { return; }
    var api = root.getAttribute('data-chat-api');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var KEY = 'dowe-chat';
    var state = { token: null, since: 0, timer: null, failures: 0, open: false, status: 'waiting', seen: {} };
    try { var saved = JSON.parse(sessionStorage.getItem(KEY) || 'null'); if (saved && saved.token) { state.token = saved.token; } } catch (e) { /* none */ }

    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function call(action, method, body, query) {
        var url = api + '?scope=chat&action=' + action + (query || '');
        var opt = { method: method, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' } };
        if (state.token) { opt.headers['X-Chat-Token'] = state.token; }
        if (body) { opt.body = JSON.stringify(body); }
        return fetch(url, opt).then(function (r) { return r.json().then(function (j) { j._http = r.status; return j; }); });
    }

    root.innerHTML = '<button type="button" class="chat-launcher" aria-expanded="false" aria-controls="chat-panel"><span aria-hidden="true">💬</span> Live chat</button>' +
        '<section id="chat-panel" class="chat-panel" role="dialog" aria-label="Live chat" hidden>' +
        '<div class="chat-head"><div><strong>Live chat</strong><div class="small muted" data-cstatus aria-live="polite">Checking availability…</div></div><button type="button" class="icon-btn" data-cclose aria-label="Minimize chat">–</button></div>' +
        '<div class="chat-body" data-cbody aria-live="polite"></div><div class="typing" data-ctyping aria-live="polite"></div><div class="chat-form" data-cform></div></section>';
    var launcher = root.querySelector('.chat-launcher'), panel = root.querySelector('#chat-panel');
    var body = root.querySelector('[data-cbody]'), form = root.querySelector('[data-cform]'), statusEl = root.querySelector('[data-cstatus]'), typingEl = root.querySelector('[data-ctyping]');

    function addMsg(m) {
        if (state.seen[m.id]) { return; }
        state.seen[m.id] = 1;
        var d = document.createElement('div');
        d.className = 'msg ' + (m.sender === 'customer' ? 'me' : (m.sender === 'system' ? 'system' : ''));
        d.innerHTML = esc(m.body) + (m.sender === 'system' ? '' : '<time>' + esc(m.at) + '</time>');
        body.appendChild(d); body.scrollTop = body.scrollHeight;
    }
    function queue() { try { return JSON.parse(localStorage.getItem(KEY + '-q') || '[]'); } catch (e) { return []; } }
    function saveQueue(q) { try { localStorage.setItem(KEY + '-q', JSON.stringify(q)); } catch (e) { /* ignore */ } }
    function flushQueue() {
        if (!state.token) { return; }
        var q = queue();
        if (!q.length) { return; }
        var item = q[0];
        call('send', 'POST', { body: item.body, client_id: item.id }).then(function (j) {
            if (j.ok) { q.shift(); saveQueue(q); var el = body.querySelector('[data-pending="' + item.id + '"]'); if (el) { el.classList.remove('pending', 'failed'); el.removeAttribute('data-pending'); } flushQueue(); }
        }).catch(function () { var el = body.querySelector('[data-pending="' + item.id + '"]'); if (el) { el.classList.add('failed'); } });
    }
    function send(text) {
        var id = 'c' + Date.now() + Math.floor(Math.random() * 1000);
        var q = queue(); q.push({ id: id, body: text }); saveQueue(q);
        var d = document.createElement('div'); d.className = 'msg me pending'; d.setAttribute('data-pending', id); d.textContent = text; body.appendChild(d); body.scrollTop = body.scrollHeight;
        flushQueue();
    }
    function poll() {
        if (!state.token) { return; }
        call('poll', 'GET', null, '&since=' + state.since).then(function (j) {
            if (!j.ok) { if (j._http === 404 || j._http === 403) { reset(); } throw new Error('poll'); }
            state.failures = 0; statusEl.textContent = j.status === 'closed' ? 'Chat ended' : (j.agent ? 'Chatting with ' + j.agent : (j.status === 'offline_message' ? 'Message received - we will reply by email or phone' : 'Waiting for an agent…'));
            j.messages.forEach(function (m) { state.since = Math.max(state.since, m.id); addMsg(m); });
            typingEl.textContent = j.typing ? (j.agent || 'Agent') + ' is typing…' : '';
            if (j.status === 'closed') { stopPoll(); form.innerHTML = '<p class="muted small">This conversation has ended.</p><button type="button" class="btn btn-sm btn-outline" data-cnew>Start a new chat</button>'; }
            flushQueue();
        }).catch(function () {
            state.failures++; statusEl.textContent = 'Reconnecting…';
        }).then(function () { if (state.token && state.open) { state.timer = setTimeout(poll, Math.min(3000 * Math.pow(1.6, state.failures), 20000)); } });
    }
    function stopPoll() { clearTimeout(state.timer); state.timer = null; }
    function reset() { stopPoll(); state.token = null; state.since = 0; state.seen = {}; try { sessionStorage.removeItem(KEY); } catch (e) { /* ignore */ } body.innerHTML = ''; showStart(); }

    function showChatForm() {
        form.innerHTML = '<form data-csend class="inline-form"><div class="field" style="flex:1"><label class="sr-only" for="cmsg">Message</label><input id="cmsg" type="text" maxlength="1000" autocomplete="off" required placeholder="Type your message…"></div><button class="btn btn-primary btn-sm" type="submit">Send</button></form>' +
            '<p class="small muted">Never share passwords, payment card numbers or recovery codes in chat. <button type="button" class="link-btn" data-cend>End chat</button></p>';
        var inp = form.querySelector('#cmsg'), last = 0;
        inp.addEventListener('input', function () { var n = Date.now(); if (n - last > 2500) { last = n; call('typing', 'POST', {}); } });
    }
    function showStart() {
        statusEl.textContent = 'Checking availability…';
        call('status', 'GET').then(function (j) {
            var deps = (j.departments || []).map(function (d) { return '<option value="' + esc(d.value) + '">' + esc(d.label) + '</option>'; }).join('');
            statusEl.textContent = j.available ? '● An agent is available. ' + (j.text || '') : '○ No agent is online right now. Leave a message and we will reply.';
            form.innerHTML = '<form data-cstart><div class="field"><label for="cn">Your name *</label><input id="cn" name="name" required maxlength="120" autocomplete="name"></div>' +
                '<div class="field"><label for="ce">Email *</label><input id="ce" type="email" name="email" required autocomplete="email"></div>' +
                '<div class="field"><label for="cd">Topic</label><select id="cd" name="department">' + deps + '</select></div>' +
                '<div class="field"><label for="cm">How can we help? *</label><textarea id="cm" name="message" rows="2" required maxlength="1000"></textarea></div>' +
                '<label class="check"><input type="checkbox" name="consent" required> <span class="small">I consent to this conversation being stored so the business can assist me. I will not share passwords or payment card numbers.</span></label>' +
                (j.ai_available ? '<label class="check"><input type="checkbox" name="ai_consent"> <span class="small">Allow the local AI assistant to read and reply to my chat if staff are offline (not for emergency support).</span></label>' : '') +
                '<button class="btn btn-primary btn-sm" type="submit">' + (j.available ? 'Start chat' : 'Send message') + '</button><p class="small muted" data-cerr role="alert"></p></form>' +
                (j.alt ? '<p class="small muted">' + j.alt + '</p>' : '');
        }).catch(function () { statusEl.textContent = 'Chat is temporarily unavailable.'; form.innerHTML = '<p class="small">Please use the contact page or call us.</p>'; });
    }
    function begin() {
        if (state.token) { showChatForm(); statusEl.textContent = 'Reconnecting…'; state.since = 0; state.seen = {}; body.innerHTML = ''; poll(); } else { showStart(); }
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (e.target.hasAttribute('data-csend')) {
            var i = form.querySelector('#cmsg'); var t = i.value.trim(); if (t) { send(t); i.value = ''; } return;
        }
        if (e.target.hasAttribute('data-cstart')) {
            var f = e.target, fd = {}; ['name', 'email', 'department', 'message'].forEach(function (k) { fd[k] = f.elements[k].value; }); fd.consent = f.elements.consent.checked; fd.ai_consent = !!(f.elements.ai_consent && f.elements.ai_consent.checked);
            var submit = f.querySelector('button[type="submit"]'); submit.disabled = true;
            call('start', 'POST', fd).then(function (j) {
                if (!j.ok) { submit.disabled = false; f.querySelector('[data-cerr]').textContent = j.error || 'Could not start chat.'; return; }
                state.token = j.token; try { sessionStorage.setItem(KEY, JSON.stringify({ token: j.token })); } catch (x) { /* ignore */ }
                body.innerHTML = ''; state.since = 0; state.seen = {}; showChatForm(); poll();
            }).catch(function () { submit.disabled = false; f.querySelector('[data-cerr]').textContent = 'Network problem - please try again.'; });
        }
    });
    form.addEventListener('click', function (e) {
        if (e.target.closest('[data-cnew]')) { reset(); }
        if (e.target.closest('[data-cend]')) { call('close', 'POST', {}).then(function () { poll(); }); }
    });
    function toggle(open) {
        state.open = open; panel.hidden = !open; launcher.setAttribute('aria-expanded', open ? 'true' : 'false'); launcher.hidden = open;
        if (open) { begin(); var f = panel.querySelector('input,textarea'); if (f) { f.focus(); } } else { stopPoll(); launcher.focus(); }
    }
    launcher.addEventListener('click', function () { toggle(true); });
    root.querySelector('[data-cclose]').addEventListener('click', function () { toggle(false); });
    panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') { toggle(false); } });
    window.addEventListener('online', function () { state.failures = 0; flushQueue(); if (state.open && !state.timer) { poll(); } });
})();
