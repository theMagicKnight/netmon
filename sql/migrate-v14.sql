-- netmon Version 14: Belegung der Dateisysteme (der Agent netmon-smart ab Version 2 meldet zusätzlich df)
-- Nur nötig, wenn du es von Hand einspielen willst – netmon ergänzt das sonst selbst.
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_agent TINYINT UNSIGNED NULL AFTER smart_push;

CREATE TABLE IF NOT EXISTS smart_volumes (
  device_id   INT UNSIGNED NOT NULL,
  mount       VARCHAR(160) NOT NULL,
  src         VARCHAR(96)  NULL,
  fstype      VARCHAR(16)  NULL,
  size        BIGINT UNSIGNED NOT NULL,
  used        BIGINT UNSIGNED NOT NULL,
  avail       BIGINT UNSIGNED NOT NULL,
  disks       VARCHAR(160) NULL,
  disk_id     INT UNSIGNED NULL,
  warned      TINYINT(1)   NOT NULL DEFAULT 0,
  updated     DATETIME     NOT NULL,
  PRIMARY KEY (device_id, mount),
  INDEX idx_disk (disk_id),
  CONSTRAINT fk_sv_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS smart_volume_days (
  device_id   INT UNSIGNED NOT NULL,
  mount       VARCHAR(160) NOT NULL,
  day         DATE         NOT NULL,
  size        BIGINT UNSIGNED NOT NULL,
  used        BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (device_id, mount, day),
  INDEX idx_day (day),
  CONSTRAINT fk_svd_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

UPDATE settings SET v = '14' WHERE k = 'schema_version';
