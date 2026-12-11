<?php
// netmon – Einstellungen: Standardwerte < config.php < Tabelle settings (Weboberfläche)
// Wird von den Erfassungsskripten und der Weboberfläche gemeinsam genutzt.

declare(strict_types=1);

const NETMON_DEFAULTS = [
    'subnet'              => '192.168.1.0/24',
    'strip_domain'        => '.fritz.box',
    'scan_interval'       => 5,      // Minuten
    'offline_after'       => 3,      // verpasste Scans
    'hide_offline_days'   => 3,      // Offline-Geräte nach so vielen Tagen im Baum/in Räumen ausblenden (0 = nie)
    'speedtest_enabled'   => 1,
    'speedtest_interval'  => 60,     // Minuten: 10, 15, 20, 30, 60, 120, 180, 360, 720, 1440
    'speedtest_tool'      => 'librespeed',   // librespeed (keine Sperren) oder ookla (sperrt bei häufigen Tests)
    'librespeed_server'   => 0,      // feste Server-ID (librespeed-cli --list), 0 = automatisch nach Ping
    'animations'          => 1,
    'keep_speedtest_days' => 30,
    'keep_event_days'     => 365,
    'keep_scan_days'      => 30,
    'keep_history_days'   => 7,     // Verlauf Port-Verkehr / AP-Status (je Minute)
    'keep_smart_days'     => 730,   // Verlauf der Festplatten-Werte (SMART)
    'smart_temp_max'      => 55,    // Festplatte: Warnung ab dieser Temperatur (°C)
    'smart_stale_hours'   => 3,     // Festplatte: Warnung, wenn der Agent so lange nichts meldet
    'vol_warn_pct'        => 90,    // Speicherplatz: Warnung, wenn ein Dateisystem so voll ist (%)
    'led_off'             => '',     // Switch-LEDs aus um HH:MM (leer = nie)
    'led_on'              => '',     // … und wieder an um HH:MM
    'scan_request'        => 0,      // „Jetzt scannen“ aus der Oberfläche
    'speedtest_request'   => 0,
    'room_layout'         => '',     // Positionen der Raumkarten (JSON)
    'rack_layout'         => '',
    'wan_blocked'         => '',     // Geräte, die netmon über die FritzBox vom Internet gesperrt hat (JSON: {Geräte-ID: IP})     // Positionen der Geräte in der Ansicht „Kabel“ (JSON: {Geräte-ID: [x, y]})
    'sug_dismissed'       => '',     // ignorierte Verbindungsvorschläge (JSON)
    'proxy_macs'          => '',     // Repeater mit MAC-Tarnung (JSON: {MAC: {ip: eigene IP}}), lernt der Scan selbst
    'quick_ports'         => '',     // Ports auf der Schnellzugriff-Seite (JSON: [[Geräte-ID, Port], …])
];

function netmon_pdo(array $cfg): PDO
{
    return new PDO($cfg['db']['dsn'], $cfg['db']['user'], $cfg['db']['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

// Version 13: Tabellen für die Festplatten-Überwachung (gleich lautend in sql/schema.sql und sql/migrate-v13.sql)
const NETMON_SQL_V13 = [
    "ALTER TABLE device_events MODIFY event ENUM('neu','online','offline','ip_wechsel','port','smart') NOT NULL",
    'CREATE TABLE IF NOT EXISTS smart_disks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, device_id INT UNSIGNED NOT NULL, ident VARCHAR(160) NOT NULL UNIQUE,
        serial VARCHAR(64) NULL, model VARCHAR(96) NULL, family VARCHAR(96) NULL, firmware VARCHAR(32) NULL,
        capacity BIGINT UNSIGNED NULL, protocol VARCHAR(8) NULL, dev VARCHAR(64) NULL, name VARCHAR(64) NULL,
        retired TINYINT(1) NOT NULL DEFAULT 0, standby TINYINT(1) NOT NULL DEFAULT 0, stale TINYINT(1) NOT NULL DEFAULT 0,
        state ENUM(\'ok\',\'warn\',\'bad\') NOT NULL DEFAULT \'ok\', state_info VARCHAR(160) NULL,
        attrs MEDIUMTEXT NULL, baseline TEXT NULL,
        first_seen DATETIME NOT NULL, last_seen DATETIME NOT NULL, last_read DATETIME NULL,
        INDEX idx_dev (device_id),
        CONSTRAINT fk_sd_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS smart_readings (
        disk_id INT UNSIGNED NOT NULL, ts DATETIME NOT NULL, health TINYINT NULL, temp SMALLINT NULL,
        poh INT UNSIGNED NULL, realloc INT UNSIGNED NULL, pending INT UNSIGNED NULL, uncorr INT UNSIGNED NULL,
        crc INT UNSIGNED NULL, media_err INT UNSIGNED NULL, used_pct SMALLINT UNSIGNED NULL, spare SMALLINT UNSIGNED NULL,
        PRIMARY KEY (disk_id, ts), INDEX idx_ts (ts),
        CONSTRAINT fk_sr_disk FOREIGN KEY (disk_id) REFERENCES smart_disks(id) ON DELETE CASCADE) ENGINE=InnoDB',
];

// Version 14: Belegung der Dateisysteme (der Agent ab Version 2 meldet zusätzlich df)
const NETMON_SQL_V14 = [
    'CREATE TABLE IF NOT EXISTS smart_volumes (
        device_id INT UNSIGNED NOT NULL, mount VARCHAR(160) NOT NULL, src VARCHAR(96) NULL, fstype VARCHAR(16) NULL,
        size BIGINT UNSIGNED NOT NULL, used BIGINT UNSIGNED NOT NULL, avail BIGINT UNSIGNED NOT NULL,
        disks VARCHAR(160) NULL, disk_id INT UNSIGNED NULL, warned TINYINT(1) NOT NULL DEFAULT 0, updated DATETIME NOT NULL,
        PRIMARY KEY (device_id, mount), INDEX idx_disk (disk_id),
        CONSTRAINT fk_sv_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS smart_volume_days (
        device_id INT UNSIGNED NOT NULL, mount VARCHAR(160) NOT NULL, day DATE NOT NULL,
        size BIGINT UNSIGNED NOT NULL, used BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (device_id, mount, day), INDEX idx_day (day),
        CONSTRAINT fk_svd_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB',
];

// Version 16: Platte ohne Gerät erlaubt – wird ein Gerät gelöscht, bleiben seine Platten samt Verlauf (gleich lautend in sql/migrate-v16.sql)
const NETMON_SQL_V16 = [
    'ALTER TABLE smart_disks DROP FOREIGN KEY IF EXISTS fk_sd_dev',
    'ALTER TABLE smart_disks MODIFY device_id INT UNSIGNED NULL',
    'ALTER TABLE smart_disks ADD CONSTRAINT fk_sd_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL',
];

// Datenbank automatisch auf den aktuellen Stand bringen (neue Spalten), einmal pro Version
const NETMON_SCHEMA = 16;

function netmon_upgrade(PDO $db): void
{
    try {
        $v = (int) ($db->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn() ?: 2);
    } catch (PDOException $e) {
        return;     // Tabellen fehlen noch – Anmeldeseite meldet das
    }
    if ($v >= NETMON_SCHEMA) {
        return;
    }
    if ($v < 3 && !$db->query("SHOW COLUMNS FROM devices LIKE 'location'")->fetch()) {
        $db->exec('ALTER TABLE devices ADD COLUMN location VARCHAR(64) NULL AFTER name');
    }
    // Version 4: Geräte ohne IP (Pseudo-Switch, unmanaged, geplant)
    if ($v < 4 && !$db->query("SHOW COLUMNS FROM devices LIKE 'is_virtual'")->fetch()) {
        $db->exec('ALTER TABLE devices MODIFY ip INT UNSIGNED NULL, ADD COLUMN is_virtual TINYINT(1) NOT NULL DEFAULT 0 AFTER is_private_mac');
    }
    // Version 5: Port-Abfrage für Netgear-Plus-Switches
    if ($v < 5) {
        if (!$db->query("SHOW COLUMNS FROM devices LIKE 'sw_pass'")->fetch()) {
            $db->exec('ALTER TABLE devices ADD COLUMN sw_pass VARCHAR(64) NULL AFTER notes, ADD COLUMN sw_uplink TINYINT UNSIGNED NULL AFTER sw_pass');
        }
        if (!$db->query("SHOW COLUMNS FROM device_events LIKE 'info'")->fetch()) {
            $db->exec("ALTER TABLE device_events MODIFY event ENUM('neu','online','offline','ip_wechsel','port') NOT NULL, ADD COLUMN info VARCHAR(80) NULL AFTER new_ip");
        }
        $db->exec('CREATE TABLE IF NOT EXISTS switch_ports (
            device_id INT UNSIGNED NOT NULL, port TINYINT UNSIGNED NOT NULL, link TINYINT(1) NOT NULL DEFAULT 0, speed VARCHAR(16) NULL,
            rx_bytes BIGINT UNSIGNED NULL, tx_bytes BIGINT UNSIGNED NULL, crc BIGINT UNSIGNED NULL, rx_bps BIGINT UNSIGNED NULL, tx_bps BIGINT UNSIGNED NULL,
            updated DATETIME NOT NULL, PRIMARY KEY (device_id, port),
            CONSTRAINT fk_port_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB');
    }
    // Version 6: Switch-Treiber, Geräteinfo, Port-Beschreibung, Kabeltest
    if ($v < 6) {
        if (!$db->query("SHOW COLUMNS FROM devices LIKE 'sw_driver'")->fetch()) {
            $db->exec('ALTER TABLE devices ADD COLUMN sw_driver VARCHAR(32) NULL AFTER sw_uplink, ADD COLUMN sw_info TEXT NULL AFTER sw_driver');
        }
        if (!$db->query("SHOW COLUMNS FROM switch_ports LIKE 'descr'")->fetch()) {
            $db->exec('ALTER TABLE switch_ports ADD COLUMN descr VARCHAR(32) NULL AFTER speed,
                       ADD COLUMN cable_result VARCHAR(48) NULL, ADD COLUMN cable_dist VARCHAR(16) NULL, ADD COLUMN cable_at DATETIME NULL');
        }
    }
    // Version 7: WLAN-Clients der Access Points
    if ($v < 7) {
        $db->exec('CREATE TABLE IF NOT EXISTS wifi_clients (
            mac CHAR(17) NOT NULL PRIMARY KEY, ap_id INT UNSIGNED NOT NULL, band VARCHAR(4) NULL, guest TINYINT(1) NOT NULL DEFAULT 0,
            signal_dbm SMALLINT NULL, tx_kbps INT UNSIGNED NULL, rx_kbps INT UNSIGNED NULL, online_s INT UNSIGNED NULL,
            ip VARCHAR(15) NULL, host VARCHAR(64) NULL, updated DATETIME NOT NULL, INDEX idx_ap (ap_id),
            CONSTRAINT fk_wifi_ap FOREIGN KEY (ap_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB');
    }
    // Version 8: Verlauf (je Minute) für Port-Verkehr und Access-Point-Status
    if ($v < 8) {
        $db->exec('CREATE TABLE IF NOT EXISTS port_history (
            device_id INT UNSIGNED NOT NULL, ts DATETIME NOT NULL, port TINYINT UNSIGNED NOT NULL,
            rx_bps BIGINT UNSIGNED NULL, tx_bps BIGINT UNSIGNED NULL, PRIMARY KEY (device_id, ts, port),
            CONSTRAINT fk_ph_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB');
        $db->exec('CREATE TABLE IF NOT EXISTS ap_history (
            device_id INT UNSIGNED NOT NULL, ts DATETIME NOT NULL, cpu TINYINT UNSIGNED NULL, mem TINYINT UNSIGNED NULL,
            clients SMALLINT UNSIGNED NOT NULL DEFAULT 0, c24 SMALLINT UNSIGNED NOT NULL DEFAULT 0, c5 SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            weak SMALLINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (device_id, ts),
            CONSTRAINT fk_ah_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB');
    }
    // Version 9: Benutzername für Geräte-Abfrage (FritzBox), Messwerte je Minute (DSL, Internet)
    if ($v < 9) {
        if (!$db->query("SHOW COLUMNS FROM devices LIKE 'sw_user'")->fetch()) {
            $db->exec('ALTER TABLE devices ADD COLUMN sw_user VARCHAR(32) NULL AFTER sw_pass');
        }
        $db->exec('CREATE TABLE IF NOT EXISTS dev_metrics (
            device_id INT UNSIGNED NOT NULL, k VARCHAR(16) NOT NULL, ts DATETIME NOT NULL, v DOUBLE NULL,
            PRIMARY KEY (device_id, k, ts), INDEX idx_ts (ts),
            CONSTRAINT fk_dm_dev FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE) ENGINE=InnoDB');
    }
    // Version 10: Port per Software abgeschaltet (Switch-Einstellung „Disable“)
    if ($v < 10 && !$db->query("SHOW COLUMNS FROM switch_ports LIKE 'admin_off'")->fetch()) {
        $db->exec('ALTER TABLE switch_ports ADD COLUMN admin_off TINYINT(1) NOT NULL DEFAULT 0 AFTER link');
    }
    // Version 11: fehlgeschlagene Anmeldungen (Schutz gegen Passwort-Raten, wenn netmon aus dem Internet erreichbar ist)
    if ($v < 11) {
        $db->exec('CREATE TABLE IF NOT EXISTS login_fails (   ip  VARCHAR(45) NOT NULL,   ts  DATETIME    NOT NULL,   INDEX idx_ip_ts (ip, ts), INDEX idx_ts (ts) ) ENGINE=InnoDB');
    }
    // Version 12: Rolle „Familie“ (ansehen + Anschlüsse sperren) und gemerkte Ansicht je Benutzer (einfach/profi)
    if ($v < 12) {
        $db->exec("ALTER TABLE users MODIFY role ENUM('admin','family','viewer') NOT NULL DEFAULT 'viewer'");
        if (!$db->query("SHOW COLUMNS FROM users LIKE 'ui_mode'")->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN ui_mode ENUM('einfach','profi') NOT NULL DEFAULT 'profi' AFTER role");
        }
    }
    // Version 13: Festplatten-Überwachung (SMART-Werte, die ein Agent auf dem Rechner per Cron schickt)
    if ($v < 13) {
        foreach (NETMON_SQL_V13 as $sql) {
            $db->exec($sql);
        }
        if (!$db->query("SHOW COLUMNS FROM devices LIKE 'smart_key'")->fetch()) {
            $db->exec('ALTER TABLE devices ADD COLUMN smart_key CHAR(64) NULL AFTER sw_info, ADD UNIQUE INDEX idx_smart_key (smart_key)');
        }
        if (!$db->query("SHOW COLUMNS FROM devices LIKE 'smart_push'")->fetch()) {
            $db->exec('ALTER TABLE devices ADD COLUMN smart_push DATETIME NULL AFTER smart_key');
        }
    }
    // Version 14: Belegung der Dateisysteme, Version des Agenten je Rechner
    if ($v < 14) {
        foreach (NETMON_SQL_V14 as $sql) {
            $db->exec($sql);
        }
        if (!$db->query("SHOW COLUMNS FROM devices LIKE 'smart_agent'")->fetch()) {
            $db->exec('ALTER TABLE devices ADD COLUMN smart_agent TINYINT UNSIGNED NULL AFTER smart_push');
        }
    }
    // Version 15: Festplatten per SSH abfragen (NAS) – Zugang je Gerät
    if ($v < 15) {
        $cols = [
            'smart_ssh_user'    => 'VARCHAR(64) NULL AFTER smart_agent',
            'smart_ssh_pass'    => 'VARCHAR(128) NULL AFTER smart_ssh_user',
            'smart_ssh_port'    => 'SMALLINT UNSIGNED NULL AFTER smart_ssh_pass',
            'smart_ssh_hostkey' => 'VARCHAR(100) NULL AFTER smart_ssh_port',
            'smart_ssh_try'     => 'DATETIME NULL AFTER smart_ssh_hostkey',
            'smart_ssh_err'     => 'VARCHAR(255) NULL AFTER smart_ssh_try',
        ];
        foreach ($cols as $c => $def) {
            if (!$db->query("SHOW COLUMNS FROM devices LIKE '$c'")->fetch()) {
                $db->exec("ALTER TABLE devices ADD COLUMN $c $def");
            }
        }
        // Drehzahl aus SMART (0 = SSD) – für den Filter HDD/SSD/NVMe
        if (!$db->query("SHOW COLUMNS FROM smart_disks LIKE 'rotation'")->fetch()) {
            $db->exec('ALTER TABLE smart_disks ADD COLUMN rotation SMALLINT UNSIGNED NULL AFTER protocol');
        }
        // Belegung je Tag: auch der freie Platz (für Prozent und Grenze im Diagramm)
        if (!$db->query("SHOW COLUMNS FROM smart_volume_days LIKE 'avail'")->fetch()) {
            $db->exec('ALTER TABLE smart_volume_days ADD COLUMN avail BIGINT UNSIGNED NULL AFTER used');
        }
    }
    // Version 16: Platten überleben das Löschen ihres Geräts (stehen dann als ausgemustert „ohne Gerät“ da)
    if ($v < 16) {
        foreach (NETMON_SQL_V16 as $sql) {
            $db->exec($sql);
        }
    }
    netmon_set($db, 'schema_version', NETMON_SCHEMA);
}

function netmon_settings(PDO $db, array $cfg): array
{
    $s = NETMON_DEFAULTS;
    foreach ($s as $k => $_) {
        if (array_key_exists($k, $cfg)) {
            $s[$k] = is_bool($cfg[$k]) ? (int) $cfg[$k] : $cfg[$k];
        }
    }
    try {
        foreach ($db->query('SELECT k, v FROM settings') as $row) {
            if (array_key_exists($row['k'], $s)) {
                $s[$row['k']] = is_int(NETMON_DEFAULTS[$row['k']]) ? (int) $row['v'] : $row['v'];
            }
        }
    } catch (PDOException $e) {
        // ältere Datenbank ohne Tabelle settings: Standardwerte und config.php reichen
    }
    return $s;
}

function netmon_set(PDO $db, string $k, $v): void
{
    $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
       ->execute([$k, (string) $v]);
}
