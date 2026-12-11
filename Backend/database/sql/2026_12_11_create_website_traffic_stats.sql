CREATE TABLE IF NOT EXISTS `website_traffic_stats` (
    `visit_date` DATE NOT NULL,
    `visit_hour` TINYINT UNSIGNED NOT NULL,
    `page_name` VARCHAR(40) NOT NULL,
    `device_category` VARCHAR(12) NOT NULL,
    `page_views` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY `website_traffic_stats_bucket_unique`
        (`visit_date`, `visit_hour`, `page_name`, `device_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
