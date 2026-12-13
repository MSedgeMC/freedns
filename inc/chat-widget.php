<?php
declare(strict_types=1);

/**
 * freedns.my - floating support chat.
 *
 * A small launcher in the corner of every public/console page. The real conversation machinery is
 * the existing inc/chat.php; this only draws the panel and talks to chat-widget.php.
 */

function chat_widget_html(): string
{
    if (!function_exists('chat_enabled') || !chat_enabled()) {
        return '';
    }
    $zh = function_exists('is_zh') && is_zh();
    $user = current_user();
    $signedIn = $user !== null;
    $i18n = $zh ? [
        'title' => '在线咨询',
        'online' => '在线',
        'subtitle' => '通常几分钟内回复',
        'welcomeTitle' => '你好，需要帮忙吗？',
        'welcomeBody' => '有任何域名、解析或账号问题，可以直接在这里留言。我们收到后会尽快回复。',
        'name' => '你的称呼',
        'email' => '你的邮箱',
        'topic' => '域名或订单 ID（可选）',
        'message' => '请描述你的问题',
        'start' => '开始聊天',
        'send' => '发送',
        'sending' => '发送中…',
        'loading' => '正在连接…',
        'noMessages' => '还没有消息，直接提问即可。',
        'empty' => '请先填写问题。',
        'emailError' => '请填写有效的邮箱地址。',
        'nameError' => '请填写你的称呼。',
        'tooFast' => '发送太快了，请稍等几秒再试。',
        'tooLong' => '内容太长了，请精简后再发送。',
        'csrf' => '页面已过期，请刷新后再试。',
        'network' => '网络连接失败，请稍后重试。',
        'disabled' => '在线咨询暂时未开放。',
        'error' => '发送失败，请稍后重试。',
        'support' => 'FreeDns 客服',
        'you' => '你',
        'started' => '对话已开始，我们会尽快回复。',
        'archived' => '这是一个已归档的会话，发送消息会重新打开。',
        'privacy' => '留言会通知客服；也可以直接发送邮件。',
    ] : [
        'title' => 'Live support',
        'online' => 'Online',
        'subtitle' => 'Usually replies in a few minutes',
        'welcomeTitle' => 'Hi, how can we help?',
        'welcomeBody' => 'Ask us anything about domains, DNS or your account. Leave a message here and we will reply as soon as possible.',
        'name' => 'Your name',
        'email' => 'Your e-mail',
        'topic' => 'Domain or order ID (optional)',
        'message' => 'Describe your question',
        'start' => 'Start chat',
        'send' => 'Send',
        'sending' => 'Sending…',
        'loading' => 'Connecting…',
        'noMessages' => 'No messages yet; just ask below.',
        'empty' => 'Please enter a message first.',
        'emailError' => 'Please enter a valid e-mail address.',
        'nameError' => 'Please enter your name.',
        'tooFast' => 'You are sending too fast; please wait a few seconds.',
        'tooLong' => 'That message is too long; please shorten it.',
        'csrf' => 'This page expired; refresh and try again.',
        'network' => 'Network error; please try again.',
        'disabled' => 'Live support is currently unavailable.',
        'error' => 'Could not send the message; please try again.',
        'support' => 'FreeDns support',
        'you' => 'You',
        'started' => 'Conversation started. We will reply soon.',
        'archived' => 'This conversation was archived; sending a message reopens it.',
        'privacy' => 'Your message notifies our support team; e-mail works too.',
    ];
    $i18nJson = json_encode($i18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $endpoint = rtrim((string)app_base_url(), '/') . '/chat-widget.php';
    $csrf = function_exists('csrf_token') ? (string)csrf_token() : '';
    $body = <<<'HTML'
<style>
#fd-chat-widget,#fd-chat-widget *{box-sizing:border-box}
#fd-chat-widget{position:fixed;right:22px;bottom:22px;z-index:1000;font-family:var(--font-body,Inter,system-ui,-apple-system,"Segoe UI",sans-serif);font-size:13px;line-height:1.5;text-align:left}
#fd-chat-widget .fd-chat-bubble{width:58px;height:58px;padding:0;border:0;border-radius:50%;display:grid;place-items:center;cursor:pointer;color:#fff;background:linear-gradient(145deg,#0f5a9e 0%,#0b2b5b 100%);box-shadow:0 10px 28px rgba(11,43,91,.28);position:relative;transition:transform .18s ease,box-shadow .18s ease}
#fd-chat-widget .fd-chat-bubble:hover{transform:translateY(-2px);box-shadow:0 14px 34px rgba(11,43,91,.36)}
#fd-chat-widget .fd-chat-bubble svg{width:27px;height:27px;display:block}
#fd-chat-widget .fd-chat-badge{position:absolute;top:-4px;right:-4px;min-width:19px;height:19px;padding:0 5px;border-radius:10px;background:#ef4444;color:#fff;font-size:10px;font-weight:700;line-height:19px;text-align:center;border:2px solid #fff}
#fd-chat-widget.is-open .fd-chat-bubble{display:none}
#fd-chat-widget .fd-chat-panel{position:absolute;right:0;bottom:72px;width:374px;max-width:calc(100vw - 24px);height:auto;max-height:min(620px,calc(100dvh - 90px));display:flex;flex-direction:column;overflow:hidden;background:#fff;border:1px solid #dfe8f2;border-radius:18px;box-shadow:0 24px 70px rgba(15,35,60,.22),0 2px 8px rgba(15,35,60,.06);color:#182a3c}
#fd-chat-widget .fd-chat-panel[hidden]{display:none}
#fd-chat-widget.is-open .fd-chat-panel{bottom:0}
#fd-chat-widget .fd-chat-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 16px;background:#fff;border-bottom:1px solid #e8eff7}
#fd-chat-widget .fd-chat-head-main{display:flex;align-items:center;gap:11px;min-width:0}
#fd-chat-widget .fd-chat-avatar{width:36px;height:36px;border-radius:11px;background:linear-gradient(145deg,#0f5a9e,#0b2b5b);color:#fff;display:grid;place-items:center;flex:none}
#fd-chat-widget .fd-chat-avatar svg{width:20px;height:20px;display:block}
#fd-chat-widget .fd-chat-title{display:flex;align-items:center;gap:7px;color:#15273b;font-weight:700;font-size:14px;line-height:1.3}
#fd-chat-widget .fd-chat-online{display:inline-flex;align-items:center;gap:5px;padding:2px 7px;border:1px solid #b7efd7;border-radius:99px;background:#ecfdf5;color:#0d9366;font-size:10px;font-weight:700;line-height:1.4}
#fd-chat-widget .fd-chat-online i{width:5px;height:5px;border-radius:50%;background:#10b981;box-shadow:0 0 0 2px rgba(16,185,129,.12)}
#fd-chat-widget .fd-chat-sub{margin-top:2px;color:#8a9bad;font-size:10.5px;line-height:1.4}
#fd-chat-widget .fd-chat-close{width:30px;height:30px;padding:0;border:0;border-radius:50%;background:#f2f6fa;color:#587089;display:grid;place-items:center;cursor:pointer;font-size:20px;font-weight:400;line-height:1;flex:none;transition:background .15s ease,color .15s ease}
#fd-chat-widget .fd-chat-close:hover{background:#e7eef7;color:#15273b}
#fd-chat-widget .fd-chat-scroll{flex:1 1 auto;min-height:120px;max-height:min(430px,calc(100dvh - 260px));overflow-y:auto;overscroll-behavior:contain;scrollbar-width:thin;padding:16px;background:#f7f9fc}
#fd-chat-widget .fd-chat-scroll::-webkit-scrollbar{width:6px}
#fd-chat-widget .fd-chat-scroll::-webkit-scrollbar-thumb{background:#d4dfeb;border-radius:99px}
#fd-chat-widget .fd-chat-welcome{display:flex;gap:10px;align-items:flex-start;margin-bottom:15px}
#fd-chat-widget .fd-chat-bot{width:30px;height:30px;border-radius:9px;background:#e8f2fd;color:#1767b0;display:grid;place-items:center;flex:none}
#fd-chat-widget .fd-chat-bot svg{width:17px;height:17px;display:block}
#fd-chat-widget .fd-chat-welcome-card{flex:1;min-width:0;background:#fff;border:1px solid #e6edf6;border-radius:12px;padding:11px 13px;color:#46596e;line-height:1.55}
#fd-chat-widget .fd-chat-welcome-card strong{display:block;margin-bottom:3px;color:#15273b;font-size:12.5px}
#fd-chat-widget .fd-chat-welcome-card p{margin:0;font-size:12px}
#fd-chat-widget .fd-chat-messages{display:flex;flex-direction:column;gap:10px}
#fd-chat-widget .fd-chat-msg{display:flex;flex-direction:column;align-items:flex-start;max-width:88%}
#fd-chat-widget .fd-chat-msg.mine{align-self:flex-end;align-items:flex-end}
#fd-chat-widget .fd-chat-msg-name{margin-bottom:3px;color:#8a9bad;font-size:10px;line-height:1.3}
#fd-chat-widget .fd-chat-msg-body{white-space:pre-wrap;overflow-wrap:anywhere;padding:9px 12px;border:1px solid #e3ebf5;border-radius:12px;border-top-left-radius:4px;background:#fff;color:#2b4056;font-size:12.5px;line-height:1.55}
#fd-chat-widget .fd-chat-msg.mine .fd-chat-msg-body{background:#1767b0;border-color:#1767b0;color:#fff;border-top-left-radius:12px;border-top-right-radius:4px}
#fd-chat-widget .fd-chat-msg-time{margin-top:3px;color:#a0adbd;font-size:9.5px;line-height:1.3}
#fd-chat-widget .fd-chat-empty{text-align:center;color:#8a9bad;padding:24px 8px;font-size:12px}
#fd-chat-widget .fd-chat-form{padding:11px 13px 13px;border-top:1px solid #e8eff7;background:#fff}
#fd-chat-widget .fd-chat-row{display:block}
#fd-chat-widget .fd-chat-field{display:flex;flex-direction:column;gap:4px;margin-bottom:9px}
#fd-chat-widget .fd-chat-field label{display:block;margin:0;color:#65788f;font-size:10.5px;font-weight:600;line-height:1.4}
#fd-chat-widget .fd-chat-field input,#fd-chat-widget .fd-chat-field textarea{display:block;width:100%;min-width:0;height:auto;margin:0;border:1px solid #d8e3ef;border-radius:9px;background:#fbfdff;padding:8px 10px;font-family:inherit;font-size:12px;line-height:1.45;color:#1a2a3a;outline:none;box-shadow:none}
#fd-chat-widget .fd-chat-field textarea{resize:vertical;min-height:64px;max-height:140px}
#fd-chat-widget .fd-chat-field input:focus,#fd-chat-widget .fd-chat-field textarea:focus{border-color:#3b8fd8;box-shadow:0 0 0 3px rgba(59,143,216,.12)}
#fd-chat-widget .fd-chat-send-row{display:flex;align-items:flex-end;gap:8px}
#fd-chat-widget .fd-chat-send-row textarea{flex:1;width:auto;min-width:0;min-height:42px;max-height:96px;resize:vertical;border:1px solid #d8e3ef;border-radius:10px;background:#fbfdff;padding:10px 11px;font-family:inherit;font-size:12px;line-height:1.45;color:#1a2a3a;outline:none;box-shadow:none}
#fd-chat-widget .fd-chat-send-row textarea:focus{border-color:#3b8fd8;box-shadow:0 0 0 3px rgba(59,143,216,.12)}
#fd-chat-widget .fd-chat-submit{display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:10px;background:#0f5a9e;color:#fff;font-family:inherit;font-size:12px;font-weight:700;line-height:1;padding:10px 16px;min-height:42px;cursor:pointer;white-space:nowrap;box-shadow:none}
#fd-chat-widget .fd-chat-submit:hover{background:#0b4a85}
#fd-chat-widget .fd-chat-submit[disabled]{opacity:.55;cursor:wait}
#fd-chat-widget .fd-chat-error{display:none;margin:0 0 7px;padding:7px 9px;border-radius:7px;background:#fff1f1;color:#b42318;font-size:11.5px;line-height:1.4}
#fd-chat-widget .fd-chat-error.show{display:block}
#fd-chat-widget .fd-chat-note{margin:7px 0 0;color:#9aa8b8;font-size:9.5px;line-height:1.4}
@media (max-width:620px){
 #fd-chat-widget{right:14px;bottom:14px}
 #fd-chat-widget.is-open .fd-chat-panel{bottom:14px}
 #fd-chat-widget .fd-chat-bubble{width:52px;height:52px}
 #fd-chat-widget .fd-chat-bubble svg{width:24px;height:24px}
 #fd-chat-widget .fd-chat-panel{position:fixed;right:12px;left:12px;bottom:14px;width:auto;height:auto;max-height:calc(100dvh - 26px);max-width:none;border-radius:16px}
 #fd-chat-widget .fd-chat-scroll{max-height:calc(100dvh - 260px)}
}
</style>
<div class="fd-chat-widget" id="fd-chat-widget" data-endpoint="__ENDPOINT__">
  <button type="button" class="fd-chat-bubble" id="fd-chat-bubble" aria-label="__TITLE__">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.3 9 9 0 0 1-3.1-.6L4 21l1.3-3.7A8.2 8.2 0 0 1 3.5 11.5 8.4 8.4 0 0 1 12 3.2a8.4 8.4 0 0 1 9 8.3z"/><path d="M8.5 11.5h.01M12 11.5h.01M15.5 11.5h.01"/></svg>
    <span class="fd-chat-badge" id="fd-chat-badge" hidden></span>
  </button>
  <section class="fd-chat-panel" id="fd-chat-panel" hidden aria-label="__TITLE__">
    <div class="fd-chat-head">
      <div class="fd-chat-head-main">
        <span class="fd-chat-avatar"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v8.5a2 2 0 0 1-2 2H8z"/><path d="M8 9h8M8 13h5"/></svg></span>
        <div><div class="fd-chat-title">__TITLE__ <span class="fd-chat-online"><i></i>__ONLINE__</span></div><div class="fd-chat-sub">__SUBTITLE__</div></div>
      </div>
      <button type="button" class="fd-chat-close" id="fd-chat-close" aria-label="__CLOSE__">&times;</button>
    </div>
    <div class="fd-chat-scroll" id="fd-chat-scroll">
      <div class="fd-chat-start" id="fd-chat-start">
        <div class="fd-chat-welcome">
          <span class="fd-chat-bot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="7" width="16" height="12" rx="3"/><path d="M12 3v4M8 12h.01M16 12h.01M9 16h6"/></svg></span>
          <div class="fd-chat-welcome-card"><strong>__WELCOME_TITLE__</strong><p>__WELCOME_BODY__</p></div>
        </div>
        <form id="fd-chat-start-form">
          <div class="fd-chat-row fd-chat-guest-only">
            <div class="fd-chat-field"><label for="fd-chat-name">__NAME__</label><input id="fd-chat-name" name="name" maxlength="190" autocomplete="name"></div>
            <div class="fd-chat-field"><label for="fd-chat-email">__EMAIL__</label><input id="fd-chat-email" name="email" type="email" maxlength="190" autocomplete="email"></div>
          </div>
          <div class="fd-chat-field"><label for="fd-chat-topic">__TOPIC__</label><input id="fd-chat-topic" name="topic" maxlength="120"></div>
          <div class="fd-chat-field"><label for="fd-chat-message">__MESSAGE__</label><textarea id="fd-chat-message" name="message" rows="3" maxlength="2000"></textarea></div>
          <div class="fd-chat-error" id="fd-chat-start-error"></div>
          <button type="submit" class="fd-chat-submit" id="fd-chat-start-submit">__START__</button>
          <p class="fd-chat-note">__PRIVACY__</p>
        </form>
      </div>
      <div class="fd-chat-conversation" id="fd-chat-conversation" hidden>
        <div class="fd-chat-messages" id="fd-chat-messages"></div>
        <div class="fd-chat-empty" id="fd-chat-empty" hidden>__NO_MESSAGES__</div>
      </div>
    </div>
    <div class="fd-chat-form" id="fd-chat-send-wrap" hidden>
      <div class="fd-chat-error" id="fd-chat-send-error"></div>
      <form id="fd-chat-send-form">
        <div class="fd-chat-send-row"><textarea id="fd-chat-send-message" maxlength="2000" placeholder="__MESSAGE_PLACEHOLDER__"></textarea><button type="submit" class="fd-chat-submit" id="fd-chat-send-submit">__SEND__</button></div>
      </form>
    </div>
  </section>
</div>
<script>
(function () {
  var root = document.getElementById('fd-chat-widget');
  if (!root || window.FD_CHAT_WIDGET_READY) { return; }
  window.FD_CHAT_WIDGET_READY = true;
  var I = window.FD_CHAT_I18N || {};
  var endpoint = root.getAttribute('data-endpoint');
  var csrf = __CSRF_JSON__;
  var signedIn = __SIGNED_IN__;
  var panel = document.getElementById('fd-chat-panel');
  var bubble = document.getElementById('fd-chat-bubble');
  var badge = document.getElementById('fd-chat-badge');
  var close = document.getElementById('fd-chat-close');
  var start = document.getElementById('fd-chat-start');
  var conversation = document.getElementById('fd-chat-conversation');
  var messages = document.getElementById('fd-chat-messages');
  var empty = document.getElementById('fd-chat-empty');
  var scroll = document.getElementById('fd-chat-scroll');
  var sendWrap = document.getElementById('fd-chat-send-wrap');
  var startForm = document.getElementById('fd-chat-start-form');
  var sendForm = document.getElementById('fd-chat-send-form');
  var startError = document.getElementById('fd-chat-start-error');
  var sendError = document.getElementById('fd-chat-send-error');
  var thread = null;
  var pollTimer = null;
  var loading = false;

  function showError(el, text) {
    if (!text) { el.classList.remove('show'); el.textContent = ''; return; }
    el.textContent = text; el.classList.add('show');
  }
  function setBusy(button, busy) {
    if (!button) { return; }
    button.disabled = !!busy;
    button.textContent = busy ? I.sending : (button.id === 'fd-chat-start-submit' ? I.start : I.send);
  }
  function errorText(code) {
    if (!code) { return I.error; }
    if (code === 'email') { return I.emailError; }
    if (code === 'name') { return I.nameError; }
    if (code === 'empty') { return I.empty; }
    if (code === 'too_long') { return I.tooLong; }
    if (code === 'csrf') { return I.csrf; }
    if (code === 'disabled') { return I.disabled; }
    if (code === 'chat.too_fast' || code === 'too_fast') { return I.tooFast; }
    if (code === 'network') { return I.network; }
    return code.length > 0 && code.length < 180 ? code : I.error;
  }
  function api(action, data) {
    var url = endpoint + (endpoint.indexOf('?') >= 0 ? '&' : '?') + 'action=' + encodeURIComponent(action);
    var req;
    if (data) {
      var body = new URLSearchParams();
      Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
      body.append('csrf', csrf);
      req = fetch(url, {method: 'POST', body: body, credentials: 'same-origin', headers: {'Accept': 'application/json'}});
    } else {
      req = fetch(url, {credentials: 'same-origin', headers: {'Accept': 'application/json'}});
    }
    return req.then(function (r) { return r.json(); }).then(function (json) {
      if (json && json.csrf) { csrf = json.csrf; }
      return json;
    });
  }
  function updateBadge(n) {
    if (!n || n < 1) { badge.hidden = true; badge.textContent = ''; return; }
    badge.hidden = false; badge.textContent = n > 99 ? '99+' : String(n);
  }
  function timeText(raw) {
    if (!raw) { return ''; }
    return raw.length >= 16 ? raw.slice(11, 16) : raw;
  }
  function renderMessages(list) {
    messages.innerHTML = '';
    var count = 0;
    (list || []).forEach(function (m) {
      var item = document.createElement('div');
      item.className = 'fd-chat-msg' + (m.mine ? ' mine' : '');
      var nm = document.createElement('span'); nm.className = 'fd-chat-msg-name';
      nm.textContent = m.staff ? I.support : (m.mine ? I.you : (m.name || I.support));
      var b = document.createElement('div'); b.className = 'fd-chat-msg-body'; b.textContent = m.body || '';
      var tm = document.createElement('span'); tm.className = 'fd-chat-msg-time'; tm.textContent = timeText(m.created);
      item.appendChild(nm); item.appendChild(b); item.appendChild(tm); messages.appendChild(item); count++;
    });
    empty.hidden = count > 0;
    scroll.scrollTop = scroll.scrollHeight;
  }
  function showThread(payload) {
    thread = payload.thread;
    start.hidden = true; conversation.hidden = false; sendWrap.hidden = false;
    renderMessages(payload.messages || []);
    updateBadge(payload.unread || 0);
    startPoll();
  }
  function showStart() {
    thread = null;
    start.hidden = false; conversation.hidden = true; sendWrap.hidden = true;
    var guest = document.querySelectorAll('.fd-chat-guest-only');
    for (var i = 0; i < guest.length; i++) { guest[i].style.display = signedIn ? 'none' : ''; }
  }
  function startPoll() {
    if (pollTimer) { return; }
    pollTimer = setInterval(function () {
      if (!thread || panel.hidden) { return; }
      api('poll').then(function (res) {
        if (res && res.ok && res.thread) { renderMessages(res.messages || []); updateBadge(res.unread || 0); }
      }).catch(function () {});
    }, 8000);
  }
  function stopPoll() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }
  function openPanel() {
    panel.hidden = false;
    root.classList.add('is-open');
    showError(startError, ''); showError(sendError, '');
    if (!loading && !thread) {
      loading = true;
      api('state').then(function (res) {
        loading = false;
        if (!res || !res.ok) { showError(startError, errorText(res && res.error)); return; }
        if (res.thread) { showThread(res); api('poll').then(function (p) { if (p && p.ok) showThread(p); }).catch(function () {}); }
        else { showStart(); }
      }).catch(function () { loading = false; showError(startError, I.network); });
    } else if (thread) {
      api('poll').then(function (res) { if (res && res.ok) showThread(res); }).catch(function () {});
    }
    startPoll();
    setTimeout(function () { var f = start.hidden ? document.getElementById('fd-chat-send-message') : document.getElementById('fd-chat-message'); if (f) { f.focus(); } }, 140);
  }
  function closePanel() { panel.hidden = true; root.classList.remove('is-open'); stopPoll(); }
  bubble.addEventListener('click', function () { panel.hidden ? openPanel() : closePanel(); });
  close.addEventListener('click', closePanel);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) { closePanel(); } });
  document.addEventListener('click', function (e) { if (!panel.hidden && !root.contains(e.target)) { closePanel(); } });

  startForm.addEventListener('submit', function (e) {
    e.preventDefault();
    showError(startError, '');
    var data = {
      name: document.getElementById('fd-chat-name').value,
      email: document.getElementById('fd-chat-email').value,
      topic: document.getElementById('fd-chat-topic').value,
      message: document.getElementById('fd-chat-message').value
    };
    var btn = document.getElementById('fd-chat-start-submit'); setBusy(btn, true);
    api('start', data).then(function (res) {
      setBusy(btn, false);
      if (!res || !res.ok) { showError(startError, errorText(res && res.error)); return; }
      document.getElementById('fd-chat-message').value = '';
      document.getElementById('fd-chat-topic').value = '';
      showThread(res); startPoll();
    }).catch(function () { setBusy(btn, false); showError(startError, I.network); });
  });
  sendForm.addEventListener('submit', function (e) {
    e.preventDefault();
    if (!thread) { return; }
    var input = document.getElementById('fd-chat-send-message');
    var text = input.value.trim();
    if (!text) { showError(sendError, I.empty); return; }
    showError(sendError, '');
    var btn = document.getElementById('fd-chat-send-submit'); setBusy(btn, true);
    api('send', {message: text}).then(function (res) {
      setBusy(btn, false);
      if (!res || !res.ok) { showError(sendError, errorText(res && res.error)); return; }
      input.value = ''; renderMessages(res.messages || []); updateBadge(res.unread || 0);
    }).catch(function () { setBusy(btn, false); showError(sendError, I.network); });
  });

  // A quiet badge refresh on page load; never opens or marks anything read.
  api('state').then(function (res) {
    if (res && res.ok && res.thread) { thread = res.thread; updateBadge(res.unread || 0); }
  }).catch(function () {});
})();
</script>
HTML;
    $body = strtr($body, [
        '__ENDPOINT__' => h($endpoint),
        '__TITLE__' => h((string)$i18n['title']),
        '__ONLINE__' => h((string)$i18n['online']),
        '__SUBTITLE__' => h((string)$i18n['subtitle']),
        '__CLOSE__' => h($zh ? '关闭' : 'Close'),
        '__WELCOME_TITLE__' => h((string)$i18n['welcomeTitle']),
        '__WELCOME_BODY__' => h((string)$i18n['welcomeBody']),
        '__NAME__' => h((string)$i18n['name']),
        '__EMAIL__' => h((string)$i18n['email']),
        '__TOPIC__' => h((string)$i18n['topic']),
        '__MESSAGE__' => h((string)$i18n['message']),
        '__MESSAGE_PLACEHOLDER__' => h((string)$i18n['message']),
        '__START__' => h((string)$i18n['start']),
        '__SEND__' => h((string)$i18n['send']),
        '__NO_MESSAGES__' => h((string)$i18n['noMessages']),
        '__PRIVACY__' => h((string)$i18n['privacy']),
        '__CSRF_JSON__' => json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        '__SIGNED_IN__' => $signedIn ? 'true' : 'false',
    ]);

    $script = '<script>window.FD_CHAT_I18N = ' . $i18nJson . ';</script>';

    return $script . $body;
}
