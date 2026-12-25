ALTER TABLE `website_traffic_stats`
    ADD COLUMN `visit_minute` TINYINT UNSIGNED NOT NULL DEFAULT 60 AFTER `visit_hour`,
    DROP INDEX `website_traffic_stats_bucket_unique`,
    ADD UNIQUE KEY `website_traffic_stats_minute_unique`
        (`visit_date`, `visit_hour`, `visit_minute`, `page_name`, `device_category`);
