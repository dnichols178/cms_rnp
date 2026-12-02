<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

/**
 * Determine whether the current node or custom route is opted into analytics.
 */
function should_track_pageview(?array $node, string $normalized_path): bool {
    // 1. Database-backed nodes: strictly obey the node's track_analytics flag
    if (!empty($node['id'])) {
        return !empty($node['track_analytics']);
    }

    // 2. Non-node routes (views, custom forms): check site_settings allowlist
    static $allowed_paths = null;
    if ($allowed_paths === null) {
        try {
            $db = get_db();
            $stmt = $db->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'analytics_tracked_paths' LIMIT 1");
            $stmt->execute();
            $raw = (string)$stmt->fetchColumn();
            $allowed_paths = array_filter(array_map(
                static fn(string $p): string => trim($p, " \t\n\r\0\x0B/"),
                preg_split('/\r\n|\r|\n/', $raw) ?: []
            ));
        } catch (\Throwable $e) {
            $allowed_paths = [];
        }
    }

    return in_array($normalized_path, $allowed_paths, true);
}

/**
 * Record an inbound request for real-time site analytics.
 */
function record_pageview(?array $node = null, bool $is_404 = false): void {
    // 1. Ignore 404s, non-200 HTTP responses, and non-GET requests (HEAD, POST, OPTIONS, etc.)
    $status_code = http_response_code();
    if ($is_404 || ($status_code !== false && $status_code !== 200) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }

    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $url_path = parse_url($uri, PHP_URL_PATH) ?? '/';

    // 2. Ignore admin, API, static assets, robots.txt, sitemaps, and common scanner probes
    if (
        str_starts_with($url_path, base_path('admin')) ||
        str_starts_with($url_path, base_path('api')) ||
        preg_match('/\.(pdf|jpg|jpeg|png|webp|gif|svg|css|js|ico|txt|xml|gz|zip|woff2?|ttf|eot|mp4|webm)$/i', $url_path) ||
        preg_match('#^/(robots\.txt|sitemap.*\.xml(\.gz)?|favicon\.ico|apple-touch-icon.*|ads\.txt|\.well-known/.*|wp-login\.php|wp-admin.*|wp-content.*|xmlrpc\.php|\.env|search404|404)$#i', $url_path)
    ) {
        return;
    }

    // 3. Normalize path and exit early if this page/route is not selected for tracking
    $path = trim($_GET['q'] ?? $url_path, '/');
    if ($path === '' || $path === 'cms' || $path === 'cms/index.php') {
        $path = 'home';
    } else {
        $path = preg_replace('#^cms/#', '', $path);
    }

    if (!should_track_pageview($node, $path)) {
        return;
    }

    // 4. Exclude logged-in staff and localhost traffic
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $is_staff = (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user']));
    if ($is_staff || $ip === '127.0.0.1' || $ip === '::1') {
        return;
    }

    // 5. Exclude bots, crawlers, headless browsers, and uptime monitors
    $ua = trim($_SERVER['HTTP_USER_AGENT'] ?? '');
    $bot_patterns = '/(bot|crawl|slurp|spider|mediapartners|lighthouse|headlesschrome|amazonbot|shapbot|meta-webindexer|seokicks|mj12bot|bytespider|petalbot|claudebot|perplexitybot|ahrefsbot|semrushbot|dotbot|uptimemonitoring|facebookexternalhit|facebot|qbusiness|prefetch proxy|internetdata|alittle)/i';
    if ($ua === '' || preg_match($bot_patterns, $ua)) {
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
    $node_id = !empty($node['id']) ? (int)$node['id'] : null;

    try {
        $db = get_db();
        $stmt = $db->prepare('
            INSERT INTO analytics_hits 
            (path, node_id, ip_address, user_agent, referer, device_type, session_hash, is_staff)
            VALUES (?, ?, ?, ?, ?, ?, ?, 0)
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

        // 6. Probabilistic retention cleanup (~0.5% of tracked hits) to prune rows older than 90 days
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

    // 2. Top active opted-in pages in the last 24 hours
    $pages_stmt = $db->query('
        SELECT path, COUNT(*) AS hits, COUNT(DISTINCT session_hash) AS unique_visitors
        FROM analytics_hits 
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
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
