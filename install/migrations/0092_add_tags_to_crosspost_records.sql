ALTER TABLE {prefix}crosspost_records
    ADD COLUMN extra_tags VARCHAR(1000) NOT NULL DEFAULT '' AFTER mode,
    ADD COLUMN include_post_tags TINYINT(1) NOT NULL DEFAULT 1 AFTER extra_tags;
