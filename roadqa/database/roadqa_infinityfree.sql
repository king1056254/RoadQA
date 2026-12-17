-- RoadQA portal schema for InfinityFree MySQL 8 / MariaDB.
-- In phpMyAdmin, select the database created in the hosting control panel, then import this file.
-- This file intentionally does not create a database or seed an administrator.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS roadqa_schema_migrations (
    version INT UNSIGNED NOT NULL,
    applied_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(16) NOT NULL,
    is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
    must_change_password TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_created_by (created_by),
    CONSTRAINT fk_users_created_by
        FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS work_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(160) NOT NULL,
    external_ref VARCHAR(160) NOT NULL DEFAULT '',
    instructions TEXT NOT NULL,
    tasker_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    annotation_json LONGTEXT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    submitted_at VARCHAR(32) NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_work_items_tasker_status (tasker_id, status, updated_at),
    KEY idx_work_items_status_updated (status, updated_at),
    KEY idx_work_items_created_by (created_by),
    CONSTRAINT fk_work_items_tasker
        FOREIGN KEY (tasker_id) REFERENCES users (id),
    CONSTRAINT fk_work_items_creator
        FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS work_revisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    work_item_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    submitted_by BIGINT UNSIGNED NOT NULL,
    annotation_json LONGTEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_work_revisions_item_revision (work_item_id, revision),
    KEY idx_work_revisions_submitted_by (submitted_by),
    CONSTRAINT fk_work_revisions_item
        FOREIGN KEY (work_item_id) REFERENCES work_items (id) ON DELETE CASCADE,
    CONSTRAINT fk_work_revisions_submitter
        FOREIGN KEY (submitted_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS work_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    work_item_id BIGINT UNSIGNED NOT NULL,
    reviewer_id BIGINT UNSIGNED NOT NULL,
    previous_status VARCHAR(32) NOT NULL,
    status VARCHAR(32) NOT NULL,
    feedback TEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_work_reviews_item_created (work_item_id, created_at),
    KEY idx_work_reviews_reviewer (reviewer_id),
    CONSTRAINT fk_work_reviews_item
        FOREIGN KEY (work_item_id) REFERENCES work_items (id) ON DELETE CASCADE,
    CONSTRAINT fk_work_reviews_reviewer
        FOREIGN KEY (reviewer_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_id BIGINT UNSIGNED NULL,
    actor_label VARCHAR(100) NOT NULL,
    action VARCHAR(64) NOT NULL,
    entity_type VARCHAR(32) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    details_json LONGTEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_audit_events_entity (entity_type, entity_id, created_at),
    KEY idx_audit_events_actor (actor_id),
    CONSTRAINT fk_audit_events_actor
        FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    failures INT UNSIGNED NOT NULL,
    window_started_at BIGINT UNSIGNED NOT NULL,
    locked_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (attempt_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qa_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    work_item_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    source_type VARCHAR(32) NOT NULL DEFAULT 'engine',
    source_label TEXT NOT NULL,
    verdict VARCHAR(64) NOT NULL,
    report_json LONGTEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_qa_reports_created (created_at),
    KEY idx_qa_reports_work_item (work_item_id),
    KEY idx_qa_reports_created_by (created_by),
    CONSTRAINT fk_qa_reports_work_item
        FOREIGN KEY (work_item_id) REFERENCES work_items (id) ON DELETE SET NULL,
    CONSTRAINT fk_qa_reports_creator
        FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS correction_proposals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    work_item_id BIGINT UNSIGNED NULL,
    qa_report_id BIGINT UNSIGNED NULL,
    original_json LONGTEXT NOT NULL,
    proposed_json LONGTEXT NOT NULL,
    reason TEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    created_by BIGINT UNSIGNED NULL,
    created_by_label VARCHAR(100) NOT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_by_label VARCHAR(100) NULL,
    decision_feedback TEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    reviewed_at VARCHAR(32) NULL,
    PRIMARY KEY (id),
    KEY idx_correction_proposals_status_created (status, created_at),
    KEY idx_correction_proposals_work_item (work_item_id),
    KEY idx_correction_proposals_qa_report (qa_report_id),
    KEY idx_correction_proposals_created_by (created_by),
    KEY idx_correction_proposals_reviewed_by (reviewed_by),
    CONSTRAINT fk_correction_proposals_work_item
        FOREIGN KEY (work_item_id) REFERENCES work_items (id) ON DELETE SET NULL,
    CONSTRAINT fk_correction_proposals_qa_report
        FOREIGN KEY (qa_report_id) REFERENCES qa_reports (id) ON DELETE SET NULL,
    CONSTRAINT fk_correction_proposals_creator
        FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_correction_proposals_reviewer
        FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO roadqa_schema_migrations (version, applied_at)
VALUES (3, UTC_TIMESTAMP());
