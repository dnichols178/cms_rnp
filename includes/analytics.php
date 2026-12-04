<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

/**
 * Check whether global analytics collection is currently active.
 */
function is_analytics_collection_enabled(): bool {
    static $enabled = null;
    if ($enabled === null) {
        try {
            $db = get_db();
            $stmt = $db->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'analytics_enabled' LIMIT 1");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            // Enabled by default unless explicitly set to '0'
            $enabled = ($val === false || $val === '1');
        } catch (\Throwable $e) {
            $enabled = true;
        }
    }
    return $enabled;
}

/**
 * Record an inbound request strictly for individual opted-in nodes.
 */
function record_pageview(?array $node = null, bool $is_404 = false): void {
    // 1. Master kill-switch check
    if (!is_analytics_collection_enabled()) {
        return;
    }

    // 2. Ignore 404s, non-200 HTTP responses, and non-GET requests (HEAD, POST, etc.)
    $status_code = http_response_code();
    if ($is_404 || ($status_code !== false && $status_code !== 200) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }

    // 3. Strictly require a database-backed node with track_analytics enabled
    // Excludes root/parent Views (/procurement, /news), home, custom pages, and static files
    if (empty($node['id']) || empty($node['track_analytics'])) {
        return;
    }

    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $url_path = parse_url($uri, PHP_URL_PATH) ?? '/';

    // 4. Exclude admin, API, static assets, robots.txt, and common scanner probes
    if (
        str_starts_with($url_path, base_path('admin')) ||
        str_starts_with($url_path, base_path('api')) ||
        preg_match('/\.(pdf|jpg|jpeg|png|webp|gif|svg|css|js|ico|txt|xml|gz|zip|woff2?|ttf|eot|mp4|webm)$/i', $url_path) ||
        preg_match('#^/(robots\.txt|sitemap.*\.xml(\.gz)?|favicon\.ico|apple-touch-icon.*|ads\.txt|\.well-known/.*|wp-login\.php|wp-admin.*|wp-content.*|xmlrpc\.php|\.env|search404|404)$#i', $url_path)
    ) {
        return;
    }

    // 5. Exclude logged-in staff and localhost traffic
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $is_staff = (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user']));
    if ($is_staff || $ip === '127.0.0.1' || $ip === '::1') {
        return;
    }

    // 6. Exclude bots, crawlers, headless browsers, and uptime monitors
    $ua = trim($_SERVER['HTTP_USER_AGENT'] ?? '');
    $bot_patterns = '/(bot|crawl|slurp|spider|mediapartners|lighthouse|headlesschrome|amazonbot|shapbot|meta-webindexer|seokicks|mj12bot|bytespider|petalbot|claudebot|perplexitybot|ahrefsbot|semrushbot|dotbot|uptimemonitoring|facebookexternalhit|facebot|qbusiness|prefetch proxy|internetdata|alittle)/i';
    if ($ua === '' || preg_match($bot_patterns, $ua)) {
        return;
    }

    $path = trim((string)($node['slug'] ?? ($_GET['q'] ?? $url_path)), '/');
    if ($path === '') {
        return;
    }

    $device = 'desktop';
    if (preg_match('/(mobile|android|iphone|ipod)/i', $ua)) {
        $device = 'mobile';
    } elseif (preg_match('/(ipad|tablet)/i', $ua)) {
        $device = 'tablet';
    }

    $session_hash = md5($ip . $ua . date('Y-m-d'));
    $referer = isset($_SERVER['HTTP_REFERER']) ? substr(trim($_SERVER['HTTP_REFERER']), 0, 255) : null;
    $node_id = (int)$node['id'];

    try {
        $db = get_db();
        $stmt = $db->prepare('
            INSERT INTO analytics_hits 
            (path, node_id, ip_address, user_agent, referer, device_type, session_hash, is_staff, downloads)
            VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0)
        ');
        $stmt->execute([
            $path,
            $node_id,
            $ip,
            substr($ua, 0, 255),
            $referer,
            $device,
            $session_hash
        ]);

        // 7. Probabilistic retention cleanup (~0.5% of tracked hits) to prune rows older than 90 days
        if (random_int(1, 200) === 1) {
            $db->exec('DELETE FROM analytics_hits WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY) LIMIT 2000');
        }
    } catch (\Throwable $e) {
        error_log('Analytics hit failure: ' . $e->getMessage());
    }
}

/**
 * Returns real-time analytics aggregation for the dashboard (cached for 15 seconds).
 */
function get_realtime_metrics(): array {
    $cache_file = sys_get_temp_dir() . '/frnp_realtime_metrics.json';
    if (is_file($cache_file) && (time() - filemtime($cache_file)) < 15) {
        $cached = json_decode((string)file_get_contents($cache_file), true);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $db = get_db();

    // 1. Single-pass query for active users (15m), today's views, and device breakdown
    $summary_stmt = $db->query('
        SELECT 
            device_type,
            COUNT(*) AS today_count,
            COUNT(DISTINCT CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN session_hash END) AS active_15m
        FROM analytics_hits
        WHERE created_at >= CURDATE()
          AND node_id IS NOT NULL
          AND downloads = 0
          AND device_type != "bot"
          AND is_staff = 0
        GROUP BY device_type
    ');

    $active_now = 0;
    $today_views = 0;
    $devices = ['desktop' => 0, 'mobile' => 0, 'tablet' => 0];

    foreach ($summary_stmt->fetchAll() as $row) {
        $type = $row['device_type'];
        $count = (int)$row['today_count'];
        $devices[$type] = $count;
        $today_views += $count;
        $active_now += (int)$row['active_15m'];
    }

    // 2. Top active opted-in nodes in the last 24 hours
    $pages_stmt = $db->query('
        SELECT path, COUNT(*) AS hits, COUNT(DISTINCT session_hash) AS unique_visitors
        FROM analytics_hits 
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
          AND node_id IS NOT NULL
          AND downloads = 0
          AND device_type != "bot"
          AND is_staff = 0
        GROUP BY path 
        ORDER BY hits DESC 
        LIMIT 10
    ');
    $top_pages = $pages_stmt->fetchAll();

    // 3. Parameterized external referrers (last 7 days)
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $ref_stmt = $db->prepare('
        SELECT referer, COUNT(*) AS count 
        FROM analytics_hits 
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
          AND node_id IS NOT NULL
          AND downloads = 0
          AND device_type != "bot"
          AND is_staff = 0
          AND referer IS NOT NULL 
          AND referer != "" 
          AND referer NOT LIKE :host
        GROUP BY referer 
        ORDER BY count DESC 
        LIMIT 10
    ');
    $ref_stmt->execute(['host' => '%' . $host . '%']);
    $referrers = $ref_stmt->fetchAll();

    $result = [
        'active_15m'  => $active_now,
        'today_views' => $today_views,
        'top_pages'   => $top_pages,
        'devices'     => $devices,
        'referrers'   => $referrers
    ];

    @file_put_contents($cache_file, json_encode($result), LOCK_EX);
    return $result;
}
