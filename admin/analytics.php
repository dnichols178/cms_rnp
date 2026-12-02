<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/analytics.php';

require_permission('administer_site');

$db = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_tracking_scope') {
    validate_csrf();

    $selected_types = $_POST['default_types'] ?? [];
    if (!is_array($selected_types)) {
        $selected_types = [];
    }

    $all_types = $db->query('SELECT type FROM content_types')->fetchAll(PDO::FETCH_COLUMN);
    $upd_ct = $db->prepare('UPDATE content_types SET default_track_analytics = ? WHERE type = ?');
    $upd_nodes = $db->prepare('UPDATE nodes SET track_analytics = ? WHERE type = ?');

    foreach ($all_types as $ct) {
        $enabled = in_array($ct, $selected_types, true) ? 1 : 0;
        $upd_ct->execute([$enabled, $ct]);

        if (!empty($_POST['sync_existing'])) {
            $upd_nodes->execute([$enabled, $ct]);
        }
    }

    $paths_input = trim($_POST['tracked_paths'] ?? '');
    $stmt_set = $db->prepare("
        INSERT INTO site_settings (setting_key, setting_value)
        VALUES ('analytics_tracked_paths', ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt_set->execute([$paths_input]);

    // Clear dashboard cache immediately
    @unlink(sys_get_temp_dir() . '/frnp_realtime_metrics.json');

    set_flash('success', 'Analytics tracking rules updated.');
    header('Location: ' . base_path('admin/analytics.php'));
    exit;
}

$metrics = get_realtime_metrics();

$content_types = $db->query('
    SELECT ct.type, ct.name, ct.default_track_analytics,
           SUM(CASE WHEN n.track_analytics = 1 THEN 1 ELSE 0 END) AS tracked_count,
           COUNT(n.id) AS total_count
    FROM content_types ct
    LEFT JOIN nodes n ON n.type = ct.type
    GROUP BY ct.type, ct.name, ct.default_track_analytics
    ORDER BY ct.name ASC
')->fetchAll();

$tracked_paths_stmt = $db->query("SELECT setting_value FROM site_settings WHERE setting_key = 'analytics_tracked_paths' LIMIT 1");
$tracked_paths = (string)$tracked_paths_stmt->fetchColumn();
?>
<!DOCTYPE html>
<html>
<head>
    <title>Real-Time Site Analytics - FRNP CMS</title>
    <link rel="stylesheet" href="<?= base_path('assets/css/admin.css') ?>">
</head>
<body class="stat-body">
    <div class="admin-wrapper">
        <?php require __DIR__ . '/nav.php'; ?>
        <main class="admin-main">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">
                <h1>Site Intelligence » Real-Time Tracker</h1>
                <span style="font-size:0.85rem; color:#64748b;">Auto-refreshing every 30s (when active) • <?= date('H:i:s T') ?></span>
            </div>

            <?php render_flash_messages(); ?>

            <div class="stat-grid">
                <div class="stat-card">
                    <div class="stat-val"><span class="live-pulse"></span><?= number_format($metrics['active_15m']) ?></div>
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
                <!-- Most Active Content Today -->
                <section class="card">
                    <h3>Top Visited Pages (Last 24 Hours)</h3>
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

            <!-- Selective Page Tracking Scope -->
            <section class="card" style="margin-top: 25px;">
                <h3>Tracking Scope & Opt-In Rules</h3>
                <p style="color:#64748b; font-size:0.9rem; margin-bottom:15px;">
                    Only opted-in nodes and listed routes record hits. Individual pages can also be toggled on their edit screen.
                </p>
                <form method="POST">
                    <input type="hidden" name="action" value="save_tracking_scope">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(get_csrf_token()) ?>">

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 25px;">
                        <div>
                            <strong>Default Tracking by Content Type</strong>
                            <div style="margin-top:10px; display:flex; flex-direction:column; gap:8px;">
                                <?php foreach ($content_types as $ct): ?>
                                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                        <input type="checkbox" name="default_types[]" value="<?= htmlspecialchars($ct['type']) ?>"
                                            <?= !empty($ct['default_track_analytics']) ? 'checked' : '' ?>>
                                        <span>
                                            <?= htmlspecialchars($ct['name']) ?>
                                            <small style="color:#64748b;">(<?= (int)$ct['tracked_count'] ?> / <?= (int)$ct['total_count'] ?> nodes active)</small>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <label style="display:flex; align-items:center; gap:8px; margin-top:12px; font-size:0.85rem; color:#475569; cursor:pointer;">
                                <input type="checkbox" name="sync_existing" value="1">
                                Apply these defaults to all existing nodes on save
                            </label>
                        </div>

                        <div>
                            <strong>Tracked Non-Node Routes (one slug per line)</strong>
                            <textarea name="tracked_paths" rows="4" style="width:100%; margin-top:8px; font-family:monospace;"
                                      placeholder="procurement
volunteer/science-bowl"><?= htmlspecialchars($tracked_paths) ?></textarea>
                            <small style="color:#64748b;">Used for views or custom forms without a node ID (omit <code>home</code> to exclude it).</small>
                        </div>
                    </div>

                    <div style="margin-top:15px;">
                        <button type="submit" class="btn-primary">Save Tracking Rules</button>
                    </div>
                </form>
            </section>
        </main>
    </div>

    <script>
    setInterval(() => {
        if (!document.hidden) {
            window.location.reload();
        }
    }, 30000);
    </script>
</body>
</html>
