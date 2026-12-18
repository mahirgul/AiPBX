<?php
declare(strict_types=1);

/**
 * /apps/ai-engineer: the chat page for signed-in users while the AI
 * engineers are enabled.
 *
 * @var string $slug
 * @var array<string, mixed> $settings
 * @var array<string, mixed> $user
 * @var string $csrf_token
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

$s = \AiEngineer::settings();
$duty = \AiEngineer::onDuty();
$other = \AiEngineer::counterpart($duty);
$notices = \AiEngineer::recentNotices(12);
$unread = \AiEngineer::unreadCount();
$history = \AiEngineer::history();
$csrf = htmlspecialchars((string) $csrf_token, ENT_QUOTES);
$endpoint = '/apps/ai-engineer';
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
?>
<div class="card u-mb-20">
    <div class="card-header">
        <div class="card-title">
            <i class="fas fa-user-gear"></i>
            <?php echo htmlspecialchars($duty['name']); ?>
            <span class="badge <?php echo $duty['relief'] ? 'badge-info' : 'badge-success'; ?> u-ml-8">
                <?php echo $duty['relief'] ? 'Relief engineer' : 'On duty'; ?>
            </span>
        </div>
        <div class="u-muted u-fs-12">
            Model source: <code><?php echo htmlspecialchars($duty['source']); ?></code>
            <?php if ($s['relief_enabled']): ?>
                &middot; Relief: <?php echo htmlspecialchars($other['name']); ?>
                (<?php echo htmlspecialchars($s['relief_hours']); ?>)
            <?php endif; ?>
        </div>
    </div>
    <div class="u-p-16">
        <p class="u-muted u-fs-13 u-m-0">
            Ask about the phone system: trunks, calls, health checks, audio, dialplan, or anything else on this PBX.
            Answers are guidance, not changes. Check before you change a live system.
        </p>
    </div>
</div>

<div class="card u-mb-20">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-bell"></i> Notices <?php if ($unread > 0): ?><span class="badge badge-warning u-ml-8"><?php echo $unread; ?> new</span><?php endif; ?></div>
        <?php if ($unread > 0): ?>
            <button type="button" class="btn btn-secondary btn-sm" id="ai-engineer-mark-read" data-csrf="<?php echo $csrf; ?>">
                <i class="fas fa-check"></i> Mark all as read
            </button>
        <?php endif; ?>
    </div>
    <div class="u-p-16">
        <?php if ($notices === []): ?>
            <div class="u-muted u-fs-13">No notices yet.</div>
        <?php else: ?>
            <?php foreach ($notices as $n): ?>
                <?php
                $sev = (string) ($n['severity'] ?? 'info');
                $sevClass = $sev === 'critical' ? 'badge-danger' : ($sev === 'warn' ? 'badge-warning' : 'badge-info');
                ?>
                <div class="u-mb-12">
                    <div class="u-d-flex u-gap-8 u-ai-center u-wrap">
                        <span class="badge <?php echo $sevClass; ?>"><?php echo htmlspecialchars(strtoupper($sev)); ?></span>
                        <span class="u-fw-600 u-fs-13"><?php echo htmlspecialchars((string) $n['title']); ?></span>
                        <?php if (empty($n['read_at'])): ?><span class="badge badge-primary">New</span><?php endif; ?>
                        <span class="u-muted u-fs-12 u-ml-auto"><?php echo htmlspecialchars((string) $n['created_at']); ?></span>
                    </div>
                    <div class="u-fs-13 u-mt-4"><?php echo nl2br(htmlspecialchars((string) $n['body'])); ?></div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<div class="card u-mb-20">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-comments"></i> Chat with <?php echo htmlspecialchars($duty['name']); ?></div>
    </div>
    <div class="u-p-16">
        <div id="ai-engineer-chat-log" class="u-mb-12">
            <?php if ($history === []): ?>
                <div class="u-muted u-fs-13" id="ai-engineer-empty">No messages in this session yet.</div>
            <?php else: ?>
                <?php foreach ($history as $m): ?>
                    <div class="u-mb-8">
                        <div class="u-fw-600 u-fs-12"><?php echo ($m['role'] ?? '') === 'user' ? 'You' : htmlspecialchars($duty['name']); ?></div>
                        <div class="u-fs-13"><?php echo nl2br(htmlspecialchars((string) ($m['content'] ?? ''))); ?></div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div id="ai-engineer-error" class="alert alert-danger" hidden></div>

        <form id="ai-engineer-chat-form" method="post" action="<?php echo htmlspecialchars($endpoint); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="chat">
            <div class="form-group">
                <label class="form-label" for="ai-engineer-message">Your question</label>
                <textarea id="ai-engineer-message" name="message" class="form-control" rows="3" maxlength="4000" placeholder="Ask the engineer about the phone system..." required></textarea>
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-ai-center">
                <button type="submit" id="ai-engineer-send" class="btn btn-primary btn-sm">
                    <i class="fas fa-paper-plane"></i> Ask
                </button>
                <span class="u-muted u-fs-12">The conversation is kept in this sign-in session (last 12 messages).</span>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    'use strict';
    var endpoint = <?php echo json_encode($endpoint, $jsonFlags); ?>;
    var dutyName = <?php echo json_encode((string) $duty['name'], $jsonFlags); ?>;
    var form = document.getElementById('ai-engineer-chat-form');
    var log = document.getElementById('ai-engineer-chat-log');
    var empty = document.getElementById('ai-engineer-empty');
    var input = document.getElementById('ai-engineer-message');
    var sendBtn = document.getElementById('ai-engineer-send');
    var errorBox = document.getElementById('ai-engineer-error');

    function esc(text) {
        var d = document.createElement('div');
        d.textContent = text == null ? '' : String(text);
        return d.innerHTML;
    }
    function append(role, text, who) {
        if (!log) return;
        if (empty) { empty.hidden = true; }
        var row = document.createElement('div');
        row.className = 'u-mb-8';
        var label = role === 'user' ? 'You' : (who || dutyName);
        row.innerHTML = '<div class="u-fw-600 u-fs-12">' + esc(label) + '</div>'
            + '<div class="u-fs-13">' + esc(text).replace(/\n/g, '<br>') + '</div>';
        log.appendChild(row);
    }
    function showError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    }

    if (form) {
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var text = input ? input.value.trim() : '';
            if (!text || (sendBtn && sendBtn.disabled)) return;
            showError('');
            append('user', text, '');
            if (input) input.value = '';
            if (sendBtn) sendBtn.disabled = true;
            var data = new FormData(form);
            data.set('action', 'chat');
            data.set('message', text);
            var turnId = (window.crypto && typeof window.crypto.randomUUID === 'function')
                ? window.crypto.randomUUID()
                : String(Date.now()) + Math.random().toString(16).slice(2);
            data.set('turn_id', turnId);
            fetch(endpoint, {
                method: 'POST',
                body: data,
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).then(function (r) {
                return r.json();
            }).then(function (res) {
                if (res && res.success && res.message) {
                    append('assistant', res.message, res.engineer);
                } else {
                    showError((res && res.error) || 'The engineer did not answer.');
                }
            }).catch(function () {
                showError('Network error. The engineer did not answer.');
            }).finally(function () {
                if (sendBtn) sendBtn.disabled = false;
                if (input) input.focus();
            });
        });
    }

    var readBtn = document.getElementById('ai-engineer-mark-read');
    if (readBtn) {
        readBtn.addEventListener('click', function () {
            var data = new FormData();
            data.set('csrf_token', readBtn.dataset.csrf || '');
            data.set('action', 'mark_read');
            fetch(endpoint, {
                method: 'POST',
                body: data,
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).then(function () {
                window.location.reload();
            });
        });
    }
})();
</script>
