-- netmon Version 16: Platten bleiben erhalten, wenn ihr Gerät gelöscht wird (stehen dann als ausgemustert „ohne Gerät“ da)
-- Nur nötig, wenn du es von Hand einspielen willst – netmon ergänzt das sonst selbst.
ALTER TABLE smart_disks DROP FOREIGN KEY IF EXISTS fk_sd_dev;
ALTER TABLE smart_disks MODIFY device_id INT UNSIGNED NULL;
ALTER TABLE smart_disks ADD CONSTRAINT fk_sd_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL;

UPDATE settings SET v = '16' WHERE k = 'schema_version';
