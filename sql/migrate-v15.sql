-- netmon Version 15: Festplatten per SSH abfragen (NAS), Plattenart HDD/SSD, freier Platz im Tagesverlauf
-- Nur nötig, wenn du es von Hand einspielen willst – netmon ergänzt das sonst selbst.
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_ssh_user VARCHAR(64) NULL AFTER smart_agent;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_ssh_pass VARCHAR(128) NULL AFTER smart_ssh_user;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_ssh_port SMALLINT UNSIGNED NULL AFTER smart_ssh_pass;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_ssh_hostkey VARCHAR(100) NULL AFTER smart_ssh_port;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_ssh_try DATETIME NULL AFTER smart_ssh_hostkey;
ALTER TABLE devices ADD COLUMN IF NOT EXISTS smart_ssh_err VARCHAR(255) NULL AFTER smart_ssh_try;
ALTER TABLE smart_disks ADD COLUMN IF NOT EXISTS rotation SMALLINT UNSIGNED NULL AFTER protocol;
ALTER TABLE smart_volume_days ADD COLUMN IF NOT EXISTS avail BIGINT UNSIGNED NULL AFTER used;

UPDATE settings SET v = '15' WHERE k = 'schema_version';
