-- Optional: enquiry.php creates this table automatically on the first enquiry.
-- (It also adds the Zoho columns to an existing table automatically.)
-- Run it yourself in phpMyAdmin (SQL tab) only if you prefer to create it up front.
CREATE TABLE IF NOT EXISTS enquiries (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  submitted_at  DATETIME     NOT NULL COMMENT 'UTC',
  full_name     VARCHAR(100) NOT NULL,
  company       VARCHAR(150) NOT NULL,
  email         VARCHAR(150) NOT NULL,
  phone         VARCHAR(16)  NOT NULL,
  enquiry_type  VARCHAR(80)  NOT NULL,
  message       TEXT         NOT NULL,
  source_page   VARCHAR(120) NULL,
  consent       TINYINT(1)   NOT NULL DEFAULT 1,
  email_sent    TINYINT(1)   NOT NULL DEFAULT 0,
  status        ENUM('new','contacted','closed') NOT NULL DEFAULT 'new',
  zoho_status   ENUM('off','pending','sent','failed') NOT NULL DEFAULT 'off',
  zoho_lead_id  VARCHAR(30)  NULL,
  zoho_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  zoho_error    VARCHAR(255) NULL,
  KEY idx_submitted (submitted_at),
  KEY idx_status (status),
  KEY idx_zoho (zoho_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
