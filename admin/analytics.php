<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/analytics.php';

require_permission('administer_site');

$db = get_db();

// Normalize status filter for Currently Tracked Pages:
// 'published' (default), 'unpublished', or 'all'
$status_filter = strtolower(trim($_GET['status'] ?? 'published'));
if (!in_array($status_filter, ['published', 'unpublished', 'all'], true)) {
    $status_filter = 'published';
}

$status_query_suffix = ($status_filter !== 'published') ? ('?status=' . urlencode($status_filter)) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validate_csrf();
    $action = $_POST['action'] ?? '';

    // 1. Toggle global analytics collection on/off
    if ($action === 'toggle_global') {
        $new_state = ($_POST['enabled'] ?? '0') === '1' ? '1' : '0';
        $stmt = $db->prepare("
            INSERT INTO site_settings (setting_key, setting_value)
            VALUES ('analytics_enabled', ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([$new_state]);
        @unlink(sys_get_temp_dir() . '/frnp_realtime_metrics.json');

        set_flash('success', $new_state === '1' ? 'Analytics collection resumed.' : 'Analytics collection paused site-wide.');
        header('Location: ' . base_path('admin/analytics.php' . $status_query_suffix));
        exit;
    }

    // 2. Purge analytics_hits records older than 30 days
    if ($action === 'purge_old_analytics') {
        $stmt = $db->prepare('DELETE FROM analytics_hits WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        $stmt->execute();
        $deleted_count = $stmt->rowCount();

        @unlink(sys_get_temp_dir() . '/frnp_realtime_metrics.json');
        watchdog('system', "Purged {$deleted_count} analytics_hits records older than 30 days.", 'notice');
        set_flash('success', "Deleted {$deleted_count} analytics record(s) older than 30 days.");
        header('Location: ' . base_path('admin/analytics.php' . $status_query_suffix));
        exit;
    }

    // 3. Stop tracking a specific node without altering its updated_at timestamp
    if ($action === 'disable_node_tracking') {
        $target_id = (int)($_POST['node_id'] ?? 0);
        if ($target_id > 0) {
            $stmt = $db->prepare('UPDATE nodes SET track_analytics = 0, updated_at = updated_at WHERE id = ?');
            $stmt->execute([$target_id]);
            @unlink(sys_get_temp_dir() . '/frnp_realtime_metrics.json');
            set_flash('success', 'Stopped analytics tracking for that page.');
        }
        header('Location: ' . base_path('admin/analytics.php' . $status_query_suffix));
        exit;
    }
}

$collection_enabled = is_analytics_collection_enabled();
$metrics = get_realtime_metrics();

$status_where = '';
if ($status_filter === 'published') {
    $status_where = " AND (n.status = 'published' OR n.status = '1' OR n.status = 1)";
} elseif ($status_filter === 'unpublished') {
    $status_where = " AND (n.status != 'published' AND n.status != '1' AND n.status != 1)";
}

$tracked_sql = "
    SELECT n.id, n.title, n.slug, n.status, ct.name AS type_name,
           COALESCE(SUM(CASE WHEN a.device_type != 'bot' AND a.is_staff = 0 AND a.downloads = 0 THEN 1 ELSE 0 END), 0) AS total_hits,
           COUNT(DISTINCT CASE WHEN a.device_type != 'bot' AND a.is_staff = 0 AND a.downloads = 0 THEN a.session_hash END) AS unique_sessions,
           COALESCE(SUM(CASE WHEN a.device_type != 'bot' AND a.is_staff = 0 THEN a.downloads ELSE 0 END), 0) AS downloads
    FROM nodes n
    JOIN content_types ct ON ct.type = n.type
    LEFT JOIN analytics_hits a ON a.node_id = n.id
    WHERE n.track_analytics = 1
    {$status_where}
    GROUP BY n.id, n.title, n.slug, n.status, ct.name
    ORDER BY total_hits DESC, downloads DESC, n.title ASC
";

$tracked_nodes = $db->query($tracked_sql)->fetchAll();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Real-Time Site Analytics - FRNP CMS</title>
    <link rel="stylesheet" href="<?= base_path('assets/css/admin.css') ?>">
</head>
<body class="stat-body">
    <div class="admin-wrapper">
        <?php require __DIR__ . '/nav.php'; ?>
        <main class="admin-main">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px; flex-wrap:wrap; gap:12px;">
                <div>
                    <h1 style="margin:0;">Site Intelligence » Page Analytics</h1>
                    <span style="font-size:0.85rem; color:#64748b;">
                        Status:
                        <?php if ($collection_enabled): ?>
                            <strong style="color:#059669;">Active</strong> • Auto-refreshing every 30s (when tab is active) • <?= date('H:i:s T') ?>
                        <?php else: ?>
                            <strong style="color:#dc2626;">Paused</strong> • No new page views or downloads are being recorded
                        <?php endif; ?>
                    </span>
                </div>

                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <form method="POST" style="margin:0;" onsubmit="return confirm('Delete all analytics records older than 30 days? This action cannot be undone.');">
                        <input type="hidden" name="action" value="purge_old_analytics">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(get_csrf_token()) ?>">
                        <button type="submit" class="btn-secondary" style="color:#b91c1c; border-color:#fca5a5;">
                            Clear Analytics Older Than 30 Days
                        </button>
                    </form>

                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="action" value="toggle_global">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(get_csrf_token()) ?>">
                        <?php if ($collection_enabled): ?>
                            <input type="hidden" name="enabled" value="0">
                            <button type="submit" class="btn-secondary" style="color:#b91c1c; border-color:#fca5a5;">
                                Pause Analytics Collection
                            </button>
                        <?php else: ?>
                            <input type="hidden" name="enabled" value="1">
                            <button type="submit" class="btn-primary">
                                Resume Analytics Collection
                            </button>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <?php render_flash_messages(); ?>

            <div class="stat-grid">
                <div class="stat-card">
                    <div class="stat-val">
                        <?php if ($collection_enabled): ?><span class="live-pulse"></span><?php endif; ?>
                        <?= number_format($metrics['active_15m']) ?>
                    </div>
                    <div class="stat-label">Active Users (Last 15 Min)</div>
                </div>
                <div class="stat-card">
                    <div class="stat-val"><?= number_format($metrics['today_views']) ?></div>
                    <div class="stat-label">Tracked Hits Today</div>
                </div>
                <div class="stat-card">
                    <div class="stat-val"><?= number_format($metrics['devices']['mobile'] ?? 0) ?></div>
                    <div class="stat-label">Mobile Traffic Today</div>
                </div>
                <div class="stat-card">
                    <div class="stat-val"><?= number_format($metrics['devices']['desktop'] ?? 0) ?></div>
                    <div class="stat-label">Desktop Traffic Today</div>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1.8fr 1fr; gap: 25px;">
                <!-- Most Active Tracked Pages -->
                <section class="card">
                    <h3>Top Tracked Pages (Last 24 Hours)</h3>
                    <table>
                        <thead>
                            <tr><th>Route / Slug</th><th style="text-align:right;">Views</th><th style="text-align:right;">Unique Sessions</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($metrics['top_pages'])): ?>
                                <tr><td colspan="3" style="text-align:center; color:#777;">No tracked visits recorded in the last 24 hours.</td></tr>
                            <?php else: ?>
                                <?php foreach ($metrics['top_pages'] as $p): ?>
                                <tr>
                                    <td>
                                        <strong><a href="<?= htmlspecialchars(base_path($p['path'])) ?>">/<?= htmlspecialchars($p['path']) ?></a></strong>
                                    </td>
                                    <td style="text-align:right; font-weight:600;"><?= number_format((int)$p['hits']) ?></td>
                                    <td style="text-align:right; color:#64748b;"><?= number_format((int)$p['unique_visitors']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </section>

                <!-- Inbound Referrals -->
                <section class="card">
                    <h3>External Referrers (Last 7 Days)</h3>
                    <table>
                        <thead>
                            <tr><th>Origin URL</th><th style="text-align:right;">Hits</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($metrics['referrers'])): ?>
                                <tr><td colspan="2" style="text-align:center; color:#777;">Direct / bookmark traffic only.</td></tr>
                            <?php else: ?>
                                <?php foreach ($metrics['referrers'] as $r): ?>
                                <tr>
                                    <td style="max-width:240px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">
                                        <a href="<?= htmlspecialchars($r['referer']) ?>" rel="nofollow"><?= htmlspecialchars($r['referer']) ?></a>
                                    </td>
                                    <td style="text-align:right; font-weight:600;"><?= number_format((int)$r['count']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </section>
            </div>

            <!-- Currently Opted-In Individual Pages -->
            <section class="card" style="margin-top: 25px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; flex-wrap:wrap; gap:12px;">
                    <h3 style="margin:0;">Currently Tracked Pages (<?= count($tracked_nodes) ?>)</h3>

                    <form method="GET" style="display:flex; align-items:center; gap:10px; margin:0;">
                        <label for="status_filter" style="font-size:0.85rem; font-weight:600; color:#475569;">Status:</label>
                        <select id="status_filter" name="status" onchange="this.form.submit()" style="padding:5px 10px; font-size:0.85rem; border:1px solid #cbd5e1; border-radius:4px;">
                            <option value="published" <?= $status_filter === 'published' ? 'selected' : '' ?>>Published</option>
                            <option value="unpublished" <?= $status_filter === 'unpublished' ? 'selected' : '' ?>>Unpublished</option>
                            <option value="all" <?= $status_filter === 'all' ? 'selected' : '' ?>>All (Published & Unpublished)</option>
                        </select>
                        <?php if ($status_filter !== 'published'): ?>
                            <a href="<?= base_path('admin/analytics.php') ?>" class="btn-secondary" style="font-size:0.78rem; padding:5px 10px; text-decoration:none;">Reset</a>
                        <?php endif; ?>
                    </form>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>Page Title</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Path</th>
                            <th style="text-align:right;">Total Views</th>
                            <th style="text-align:right;">Unique Sessions</th>
                            <th style="text-align:right;">Downloads</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($tracked_nodes)): ?>
                            <tr>
                                <td colspan="8" style="text-align:center; color:#777;">
                                    No tracked <?= htmlspecialchars($status_filter === 'all' ? '' : $status_filter . ' ') ?>pages match the current filter.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($tracked_nodes as $tn): ?>
                            <?php $is_pub = ($tn['status'] === 'published' || $tn['status'] === '1' || (string)$tn['status'] === '1'); ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($tn['title']) ?></strong></td>
                                <td><span style="font-size:0.82rem; color:#475569;"><?= htmlspecialchars($tn['type_name']) ?></span></td>
                                <td>
                                    <?php if ($is_pub): ?>
                                        <span style="font-size:0.78rem; font-weight:600; color:#065f46; background:#d1fae5; padding:2px 8px; border-radius:10px;">Published</span>
                                    <?php else: ?>
                                        <span style="font-size:0.78rem; font-weight:600; color:#92400e; background:#fef3c7; padding:2px 8px; border-radius:10px;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$tn['status']))) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><a href="<?= htmlspecialchars(base_path($tn['slug'])) ?>">/<?= htmlspecialchars($tn['slug']) ?></a></td>
                                <td style="text-align:right; font-weight:600;"><?= number_format((int)$tn['total_hits']) ?></td>
                                <td style="text-align:right; color:#64748b;"><?= number_format((int)$tn['unique_sessions']) ?></td>
                                <td style="text-align:right; font-weight:600;"><?= number_format((int)$tn['downloads']) ?></td>
                                <td style="text-align:right; white-space:nowrap;">
                                    <a href="<?= base_path('admin/node_edit.php?id=' . (int)$tn['id']) ?>" class="btn-secondary" style="font-size:0.78rem; padding:4px 8px; text-decoration:none;">Edit</a>
                                    <form method="POST" style="display:inline; margin-left:4px;">
                                        <input type="hidden" name="action" value="disable_node_tracking">
                                        <input type="hidden" name="node_id" value="<?= (int)$tn['id'] ?>">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(get_csrf_token()) ?>">
                                        <button type="submit" class="btn-secondary" style="font-size:0.78rem; padding:4px 8px; color:#b91c1c;">
                                            Stop Tracking
                                        </button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </section>
        </main>
    </div>

    <?php if ($collection_enabled): ?>
    <script>
    setInterval(() => {
        if (!document.hidden) {
            window.location.reload();
        }
    }, 30000);
    </script>
    <?php endif; ?>
</body>
</html>
