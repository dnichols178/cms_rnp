###STEP 1####

-- 1. Add per-node opt-in flag (defaults to 0 so 'home' and general pages stop logging)
ALTER TABLE `nodes`
  ADD COLUMN `track_analytics` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`;

-- 2. Add content-type default so new RFPs automatically opt into tracking
ALTER TABLE `content_types`
  ADD COLUMN `default_track_analytics` TINYINT(1) NOT NULL DEFAULT 0 AFTER `has_body`;

-- 3. Enable tracking on 'request_for_proposal' by default and on all existing RFP nodes
UPDATE `content_types` SET `default_track_analytics` = 1 WHERE `type` = 'request_for_proposal';
UPDATE `nodes` SET `track_analytics` = 1 WHERE `type` = 'request_for_proposal';

-- 4. Allowlist setting for non-node routes (e.g., /procurement)
INSERT INTO `site_settings` (`setting_key`, `setting_value`)
VALUES ('analytics_tracked_paths', 'procurement')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;

-- 5. Performance indexes for fast dashboard queries & log filtering
ALTER TABLE `analytics_hits`
  ADD INDEX `idx_device_created_session` (`device_type`, `is_staff`, `created_at`, `session_hash`),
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
