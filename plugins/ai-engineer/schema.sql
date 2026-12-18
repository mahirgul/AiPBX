-- AI VoIP Engineer plugin tables. Only plg_* tables belong to this plugin.

CREATE TABLE IF NOT EXISTS plg_ai_engineer_notices (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at DATETIME NOT NULL,
  severity VARCHAR(8) NOT NULL DEFAULT 'info',
  title VARCHAR(150) NOT NULL DEFAULT '',
  body TEXT NOT NULL,
  source VARCHAR(32) NOT NULL DEFAULT 'ai-engineer',
  dedupe_key VARCHAR(64) NOT NULL DEFAULT '',
  read_at DATETIME NULL DEFAULT NULL,
  emailed_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_ai_engineer_notices_dedupe (dedupe_key, created_at),
  KEY idx_ai_engineer_notices_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plg_ai_engineer_turns (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  turn_id VARCHAR(64) NOT NULL,
  action_id VARCHAR(64) NULL DEFAULT NULL,
  question_hash VARCHAR(64) NOT NULL DEFAULT '',
  engineer_key VARCHAR(16) NOT NULL DEFAULT '',
  engineer_name VARCHAR(64) NOT NULL DEFAULT '',
  model_source VARCHAR(64) NOT NULL DEFAULT '',
  reviewer_name VARCHAR(64) NOT NULL DEFAULT '',
  reviewer_source VARCHAR(64) NOT NULL DEFAULT '',
  delegated TINYINT(1) NOT NULL DEFAULT 0,
  council_reviewed TINYINT(1) NOT NULL DEFAULT 0,
  council_agreed TINYINT(1) NOT NULL DEFAULT 0,
  council_reconciled TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(16) NOT NULL DEFAULT 'processing',
  response_json MEDIUMTEXT NULL,
  error_text VARCHAR(500) NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_engineer_turn (turn_id),
  UNIQUE KEY uq_ai_engineer_action (action_id),
  KEY idx_ai_engineer_turns_engineer (engineer_key, created_at),
  KEY idx_ai_engineer_turns_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
