CREATE TABLE {prefix}crosspost_records (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id INT UNSIGNED NOT NULL,
    service VARCHAR(40) NOT NULL,
    destination VARCHAR(190) NOT NULL,
    remote_id VARCHAR(190) NOT NULL,
    remote_url VARCHAR(255) NOT NULL,
    mode VARCHAR(20) NOT NULL,
    sent_at DATETIME NOT NULL,
    INDEX {prefix}crosspost_records_post (post_id, service)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
