ALTER TABLE `analytics_hits`
  ADD COLUMN `downloads` int unsigned NOT NULL DEFAULT 0 AFTER `is_staff`,
  ADD INDEX `idx_node_downloads` (`node_id`, `downloads`, `created_at`);
