<?php
declare(strict_types=1);

/**
 * Admin page content for /plugins/ai-engineer.
 * The settings form is rendered by the core above this view.
 *
 * @var array<string, mixed> $plugin
 * @var array<string, mixed> $settings
 * @var string $csrf_token
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

$pluginTabs = [
    'ai-engineer-console' => ['label' => 'Engineer', 'icon' => 'fa-user-gear'],
    'ai-engineer-notices' => ['label' => 'Notices', 'icon' => 'fa-bell'],
];

$s = \AiEngineer::settings();
$duty = \AiEngineer::onDuty();
$other = \AiEngineer::counterpart($duty);
$nextEdge = \AiEngineerHandoff::nextEdge();
$handoffs = AiEngineerHandoff::history();
$notices = \AiEngineer::recentNotices(20);
$unread = \AiEngineer::unreadCount();
$csrf = htmlspecialchars((string) $csrf_token, ENT_QUOTES);
$dutyLabel = $duty['relief'] ? 'relief' : 'on duty';
?>
<section id="ai-engineer-console" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><i class="fas fa-user-gear"></i> <?php echo htmlspecialchars($s['name']); ?> and <?php echo htmlspecialchars($s['relief_name']); ?></h2>

    <div class="u-d-flex u-gap-16 u-wrap u-mb-16">
        <div class="card u-p-16 u-flex-1">
            <div class="u-muted u-fs-12">On duty now</div>
            <div class="u-fs-16 u-fw-600"><?php echo htmlspecialchars($duty['name']); ?> (<?php echo $dutyLabel; ?>)</div>
            <div class="u-muted u-fs-12 u-mt-4">Model source: <code><?php echo htmlspecialchars($duty['source']); ?></code></div>
            <div class="u-muted u-fs-12 u-mt-4">Reviewer: <?php echo htmlspecialchars($other['name']); ?></div>
        </div>
        <div class="card u-p-16 u-flex-1">
            <div class="u-muted u-fs-12">Status</div>
            <div class="u-fs-16 u-fw-600">
                <?php if ($s['enabled']): ?>
                    <span class="badge badge-success">Enabled</span>
                <?php else: ?>
                    <span class="badge badge-secondary">Disabled</span>
                <?php endif; ?>
                <?php if ($s['relief_enabled']): ?>
                    <span class="badge badge-info">Relief on</span>
                <?php else: ?>
                    <span class="badge badge-secondary">Relief off</span>
                <?php endif; ?>
            </div>
            <div class="u-muted u-fs-12 u-mt-4">Relief hours: <?php echo htmlspecialchars($s['relief_hours']); ?></div>
            <div class="u-muted u-fs-12 u-mt-4">Next schedule edge: <?php echo htmlspecialchars(date('Y-m-d H:i', $nextEdge)); ?></div>
            <div class="u-muted u-fs-12 u-mt-4">Notices: <?php echo $unread; ?> unread of <?php echo count($notices); ?> recent</div>
        </div>
    </div>

    <div class="u-d-flex u-gap-8 u-wrap u-ai-center u-mb-16">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button type="submit" name="ai_action" value="handoff" class="btn btn-primary btn-sm"<?php echo (!$s['enabled'] || !$s['relief_enabled'] || $duty['relief']) ? ' disabled' : ''; ?>>
                <i class="fas fa-moon"></i> Hand over to <?php echo htmlspecialchars($s['relief_name']); ?>
            </button>
        </form>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button type="submit" name="ai_action" value="take_back" class="btn btn-secondary btn-sm"<?php echo (!$s['enabled'] || !$s['relief_enabled'] || !$duty['relief']) ? ' disabled' : ''; ?>>
                <i class="fas fa-sun"></i> Take back for <?php echo htmlspecialchars($s['name']); ?>
            </button>
        </form>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button type="submit" name="ai_action" value="test_notice" class="btn btn-secondary btn-sm">
                <i class="fas fa-vial"></i> Add test notice
            </button>
        </form>
        <a class="btn btn-secondary btn-sm" href="/apps/ai-engineer">
            <i class="fas fa-comments"></i> Open the chat page
        </a>
    </div>

    <p class="u-muted u-fs-13">
        The chat page is at <code>/apps/ai-engineer</code>. Any signed-in user can open it while the engineers are enabled.
        Administrators can also ask for changes: add or remove an extension, create an IVR menu, or create an on-call schedule.
        The worker reads the health check results every 5 minutes and records a notice for every warn or fail result.
    </p>

    <?php if ($handoffs !== []): ?>
        <h3 class="u-fs-14 u-m-0-0-8">Recent handoffs</h3>
        <?php foreach (array_reverse($handoffs) as $h): ?>
            <div class="u-muted u-fs-12 u-mb-4">
                <?php echo htmlspecialchars(date('Y-m-d H:i', (int) ($h['at'] ?? 0))); ?> -
                <?php echo htmlspecialchars((string) ($h['from'] ?? '')); ?> to <?php echo htmlspecialchars((string) ($h['to'] ?? '')); ?>
                (<?php echo htmlspecialchars((string) ($h['reason'] ?? '')); ?>)
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<section id="ai-engineer-notices" class="u-pt-16 u-mb-20">
    <div class="u-d-flex u-jc-between u-ai-center u-wrap u-gap-8 u-mb-12">
        <h2 class="u-fs-16 u-m-0">Notices</h2>
        <?php if ($unread > 0): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button type="submit" name="ai_action" value="mark_read" class="btn btn-secondary btn-sm">
                    <i class="fas fa-check"></i> Mark all as read
                </button>
            </form>
        <?php endif; ?>
    </div>
    <?php if ($notices === []): ?>
        <div class="alert alert-info">No notices yet.</div>
    <?php else: ?>
        <?php foreach ($notices as $n): ?>
            <?php
            $sev = (string) ($n['severity'] ?? 'info');
            $sevClass = $sev === 'critical' ? 'badge-danger' : ($sev === 'warn' ? 'badge-warning' : 'badge-info');
            ?>
            <div class="card u-p-12 u-mb-8">
                <div class="u-d-flex u-gap-8 u-ai-center u-wrap">
                    <span class="badge <?php echo $sevClass; ?>"><?php echo htmlspecialchars(strtoupper($sev)); ?></span>
                    <span class="u-fw-600"><?php echo htmlspecialchars((string) $n['title']); ?></span>
                    <?php if (empty($n['read_at'])): ?>
                        <span class="badge badge-primary">New</span>
                    <?php endif; ?>
                    <?php if (!empty($n['emailed_at'])): ?>
                        <span class="badge badge-secondary">E-mailed</span>
                    <?php endif; ?>
                    <span class="u-muted u-fs-12 u-ml-auto"><?php echo htmlspecialchars((string) $n['created_at']); ?></span>
                </div>
                <div class="u-fs-13 u-mt-4"><?php echo nl2br(htmlspecialchars((string) $n['body'])); ?></div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
