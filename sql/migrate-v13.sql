-- netmon Version 13: Festplatten-Überwachung (SMART-Werte vom Agenten netmon-smart)
-- Nur nötig, wenn du es von Hand einspielen willst – netmon ergänzt das sonst selbst.
ALTER TABLE device_events MODIFY event ENUM('neu','online','offline','ip_wechsel','port','smart') NOT NULL;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_key CHAR(64) NULL AFTER sw_info;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_push DATETIME NULL AFTER smart_key;
ALTER TABLE devices ADD UNIQUE INDEX IF NOT EXISTS idx_smart_key (smart_key);

CREATE TABLE IF NOT EXISTS smart_disks (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id   INT UNSIGNED NOT NULL,
  ident       VARCHAR(160) NOT NULL UNIQUE,
  serial      VARCHAR(64)  NULL,
  model       VARCHAR(96)  NULL,
  family      VARCHAR(96)  NULL,
  firmware    VARCHAR(32)  NULL,
  capacity    BIGINT UNSIGNED NULL,
  protocol    VARCHAR(8)   NULL,
  dev         VARCHAR(64)  NULL,
  name        VARCHAR(64)  NULL,
  retired     TINYINT(1)   NOT NULL DEFAULT 0,
  standby     TINYINT(1)   NOT NULL DEFAULT 0,
  stale       TINYINT(1)   NOT NULL DEFAULT 0,
  state       ENUM('ok','warn','bad') NOT NULL DEFAULT 'ok',
  state_info  VARCHAR(160) NULL,
  attrs       MEDIUMTEXT   NULL,
  baseline    TEXT         NULL,
  first_seen  DATETIME     NOT NULL,
  last_seen   DATETIME     NOT NULL,
  last_read   DATETIME     NULL,
  INDEX idx_dev (device_id),
  CONSTRAINT fk_sd_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS smart_readings (
  disk_id     INT UNSIGNED NOT NULL,
  ts          DATETIME     NOT NULL,
  health      TINYINT      NULL,
  temp        SMALLINT     NULL,
  poh         INT UNSIGNED NULL,
  realloc     INT UNSIGNED NULL,
  pending     INT UNSIGNED NULL,
  uncorr      INT UNSIGNED NULL,
  crc         INT UNSIGNED NULL,
  media_err   INT UNSIGNED NULL,
  used_pct    SMALLINT UNSIGNED NULL,
  spare       SMALLINT UNSIGNED NULL,
  PRIMARY KEY (disk_id, ts),
  INDEX idx_ts (ts),
  CONSTRAINT fk_sr_disk FOREIGN KEY (disk_id) REFERENCES smart_disks(id) ON DELETE CASCADE
) ENGINE=InnoDB;

UPDATE settings SET v = '13' WHERE k = 'schema_version';
