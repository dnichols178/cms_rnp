###STEP 1####

-- 1. Add per-node opt-in flag (defaults to 0; does not modify updated_at on existing rows)
ALTER TABLE `nodes`
  ADD COLUMN `track_analytics` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`;

-- 2. Add content-type default column (kept at 0 so new nodes start unchecked unless explicitly enabled)
ALTER TABLE `content_types`
  ADD COLUMN `default_track_analytics` TINYINT(1) NOT NULL DEFAULT 0 AFTER `has_body`;

-- 3. Initialize the master site-wide analytics collection switch ('1' = active, '0' = paused)
INSERT INTO `site_settings` (`setting_key`, `setting_value`)
VALUES ('analytics_enabled', '1')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;

-- 4. Performance indexes for fast dashboard queries & log filtering (run individually)
ALTER TABLE `analytics_hits`
  ADD INDEX `idx_device_created_session` (`device_type`, `is_staff`, `created_at`, `session_hash`);

ALTER TABLE `analytics_hits`
  ADD INDEX `idx_created_referer` (`created_at`, `device_type`, `referer`(100));

ALTER TABLE `watchdog`
  ADD INDEX `idx_type_id` (`type`, `id`);

###STEP 1.5###

<rule name="Block Scanner Probes" stopProcessing="true">
  <match url="^(wp-login\.php|wp-admin|wp-content|wp-includes|xmlrpc\.php|\.env|ads\.txt)" ignoreCase="true" />
  <action type="CustomResponse" statusCode="404" statusReason="Not Found" statusDescription="Not Found" />
</rule>
<rule name="Ignore Missing Static Assets" stopProcessing="true">
  <match url="\.(pdf|jpg|jpeg|png|webp|gif|svg|css|js|ico|txt|xml|gz|zip|woff2?|ttf|eot|mp4|webm)$" ignoreCase="true" />
  <conditions>
    <add input="{REQUEST_FILENAME}" matchType="IsFile" negate="true" />
  </conditions>
  <action type="CustomResponse" statusCode="404" statusReason="Not Found" statusDescription="The requested file was not found." />
</rule>

###STEP 2####

DELETE FROM analytics_hits WHERE device_type = 'bot' OR is_staff = 1 OR node_id IS NULL;
DELETE FROM watchdog WHERE type = 'page_not_found';
OPTIMIZE TABLE analytics_hits, watchdog;
