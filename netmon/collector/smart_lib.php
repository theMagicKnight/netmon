<?php
// netmon – Festplatten-Überwachung (SMART)
// Der Agent netmon-smart (agent/netmon-smart.sh) läuft auf dem Rechner mit den Platten, liest sie mit smartctl aus
// und schickt das Ergebnis an smart_push.php. Hier wird es ausgewertet, gespeichert und mit der letzten Meldung verglichen.
//
// Verstanden werden beide Ausgaben von smartctl:
//   - JSON (smartctl ab 7.0, Option -j) – bevorzugt
//   - Text (ältere smartctl, z. B. auf NAS-Firmware) – Kopfdaten, Attributtabelle, NVMe-Gesundheitslog

declare(strict_types=1);

// Werte, die in smart_readings landen, und ihre Bezeichnung in Ereignissen und Oberfläche
const SMART_KEYS = ['health', 'temp', 'poh', 'realloc', 'pending', 'uncorr', 'crc', 'media_err', 'used_pct', 'spare'];
const SMART_COUNTERS = [
    'realloc'   => 'ersetzte Sektoren',
    'pending'   => 'wartende Sektoren',
    'uncorr'    => 'unlesbare Sektoren',
    'crc'       => 'Übertragungsfehler',
    'media_err' => 'Medienfehler',
];
// ATA-Attribut-ID -> Schlüssel
const SMART_ATA_IDS = [5 => 'realloc', 197 => 'pending', 198 => 'uncorr', 199 => 'crc'];

// ---------------------------------------------------------------
// Auswerten: eine Platte aus der Meldung des Agenten
// ---------------------------------------------------------------

// Ergebnis: Kopfdaten, Werte (vals), Attributliste, Ruhezustand oder Fehler
function smart_parse_disk(array $d): array
{
    $dev = mb_substr((string) ($d['dev'] ?? ''), 0, 64);
    if (isset($d['json']) && is_array($d['json'])) {
        $r = smart_parse_json($d['json']);
    } elseif (isset($d['text']) && is_string($d['text'])) {
        $r = smart_parse_text($d['text']);
    } else {
        $r = smart_empty();
        $r['error'] = 'keine Daten';
    }
    $r['dev'] = $dev ?: ($r['dev'] ?? '');
    if (!$r['standby'] && !$r['error'] && ($r['serial'] === null || $r['serial'] === '')) {
        $r['error'] = 'keine Seriennummer – USB-Gehäuse reicht SMART evtl. nicht durch';
    }
    $r['ident'] = $r['serial'] ? mb_substr(($r['model'] ?? '?') . '|' . $r['serial'], 0, 160) : null;
    return $r;
}

function smart_empty(): array
{
    return [
        'serial' => null, 'model' => null, 'family' => null, 'firmware' => null, 'capacity' => null, 'protocol' => null,
        'rotation' => null, 'standby' => false, 'error' => null, 'vals' => array_fill_keys(SMART_KEYS, null),
        'attrs' => [], 'failing' => [], 'crit_warn' => null,
    ];
}

function smart_int(mixed $v): ?int
{
    if (is_int($v)) {
        return $v;
    }
    if (is_float($v)) {
        return (int) $v;
    }
    if (is_string($v) && preg_match('/-?\d+/', str_replace(['.', ',', "\u{a0}", ' '], '', $v), $m)) {
        return (int) $m[0];
    }
    return null;
}

function smart_parse_json(array $j): array
{
    $r = smart_empty();
    foreach ($j['smartctl']['messages'] ?? [] as $m) {
        $s = (string) ($m['string'] ?? '');
        if (stripos($s, 'STANDBY') !== false || stripos($s, 'SLEEP') !== false) {
            $r['standby'] = true;
        }
    }
    $r['model']    = $j['model_name'] ?? $j['scsi_model_name'] ?? $j['model_number'] ?? null;
    $r['family']   = $j['model_family'] ?? null;
    $r['serial']   = $j['serial_number'] ?? null;
    $r['firmware'] = $j['firmware_version'] ?? $j['scsi_revision'] ?? null;
    $r['capacity'] = isset($j['user_capacity']['bytes']) ? (int) $j['user_capacity']['bytes']
        : (isset($j['nvme_total_capacity']) ? (int) $j['nvme_total_capacity'] : null);
    $r['protocol'] = isset($j['device']['protocol']) ? mb_substr((string) $j['device']['protocol'], 0, 8) : null;
    $r['rotation'] = isset($j['rotation_rate']) && is_numeric($j['rotation_rate']) ? (int) $j['rotation_rate'] : null;   // 0 = SSD
    if ($r['standby']) {
        return $r;
    }
    if (!isset($j['smart_status']) && !isset($j['ata_smart_attributes']) && !isset($j['nvme_smart_health_information_log'])) {
        $msg = '';
        foreach ($j['smartctl']['messages'] ?? [] as $m) {
            $msg = (string) ($m['string'] ?? $msg);
        }
        if ($r['serial'] === null) {
            $r['error'] = $msg !== '' ? mb_substr($msg, 0, 120) : 'smartctl lieferte keine SMART-Werte';
            return $r;
        }
    }

    $v = &$r['vals'];
    if (isset($j['smart_status']['passed'])) {
        $v['health'] = $j['smart_status']['passed'] ? 1 : 0;
    }
    $v['temp'] = smart_int($j['temperature']['current'] ?? null);
    $v['poh']  = smart_int($j['power_on_time']['hours'] ?? null);

    foreach ($j['ata_smart_attributes']['table'] ?? [] as $a) {
        $id  = (int) ($a['id'] ?? 0);
        $raw = $a['raw']['value'] ?? null;
        $rawStr = (string) ($a['raw']['string'] ?? $raw ?? '');
        $failed = (string) ($a['when_failed'] ?? '');
        $r['attrs'][] = [$id, (string) ($a['name'] ?? ''), smart_int($a['value'] ?? null), smart_int($a['worst'] ?? null),
                         smart_int($a['thresh'] ?? null), $rawStr, $failed !== '' ? $failed : null];
        if (isset(SMART_ATA_IDS[$id])) {
            // Rohwert: bei manchen Herstellern stecken in den oberen Bytes weitere Zähler – nur die unteren 32 Bit zählen
            $v[SMART_ATA_IDS[$id]] = is_int($raw) ? ($raw & 0xFFFFFFFF) : smart_int($rawStr);
        }
        if ($id === 194 && $v['temp'] === null) {
            $v['temp'] = smart_int($rawStr);
        }
        if ($id === 9 && $v['poh'] === null) {
            $v['poh'] = smart_int($rawStr);
        }
        if ($failed === 'now' || stripos($failed, 'FAILING_NOW') !== false) {
            $r['failing'][] = (string) ($a['name'] ?? $id);
        }
    }

    if (isset($j['nvme_smart_health_information_log'])) {
        $n = $j['nvme_smart_health_information_log'];
        $r['protocol'] = 'NVMe';
        $r['crit_warn'] = smart_int($n['critical_warning'] ?? null);
        $v['media_err'] = smart_int($n['media_errors'] ?? null);
        $v['used_pct']  = smart_int($n['percentage_used'] ?? null);
        $v['spare']     = smart_int($n['available_spare'] ?? null);
        $v['temp']    ??= smart_int($n['temperature'] ?? null);
        $v['poh']     ??= smart_int($n['power_on_hours'] ?? null);
        $labels = [
            'critical_warning' => 'Critical Warning', 'temperature' => 'Temperature', 'available_spare' => 'Available Spare',
            'available_spare_threshold' => 'Available Spare Threshold', 'percentage_used' => 'Percentage Used',
            'data_units_read' => 'Data Units Read', 'data_units_written' => 'Data Units Written', 'power_cycles' => 'Power Cycles',
            'power_on_hours' => 'Power On Hours', 'unsafe_shutdowns' => 'Unsafe Shutdowns', 'media_errors' => 'Media and Data Integrity Errors',
            'num_err_log_entries' => 'Error Information Log Entries',
        ];
        foreach ($labels as $k => $label) {
            if (isset($n[$k])) {
                $r['attrs'][] = [null, $label, null, null, null, (string) $n[$k], null];
            }
        }
        if (isset($n['available_spare_threshold'], $n['available_spare']) && $n['available_spare'] < $n['available_spare_threshold']) {
            $r['failing'][] = 'Available Spare';
        }
    }
    return $r;
}

function smart_parse_text(string $t): array
{
    $r = smart_empty();
    $t = str_replace("\r", '', $t);
    if (preg_match('/Device is in (STANDBY|SLEEP)/i', $t)) {
        $r['standby'] = true;
    }
    $field = function (string $label) use ($t): ?string {
        return preg_match('/^' . preg_quote($label, '/') . ':\s*(.+)$/mi', $t, $m) ? trim($m[1]) : null;
    };
    $r['model']    = $field('Device Model') ?? $field('Model Number') ?? $field('Product');
    $r['family']   = $field('Model Family');
    $r['serial']   = $field('Serial Number') ?? $field('Serial number');
    $r['firmware'] = $field('Firmware Version') ?? $field('Revision');
    if (($vendor = $field('Vendor')) && $r['model'] && !str_contains($r['model'], $vendor)) {
        $r['model'] = $vendor . ' ' . $r['model'];
    }
    if (($rot = $field('Rotation Rate')) !== null) {
        $r['rotation'] = stripos($rot, 'Solid State') !== false ? 0 : smart_int($rot);
    }
    $cap = $field('User Capacity') ?? $field('Total NVM Capacity') ?? $field('Namespace 1 Size/Capacity');
    if ($cap !== null && preg_match('/^([\d.,\s\x{a0}]+?)\s*(bytes|\[)/u', $cap, $m)) {
        $r['capacity'] = (int) preg_replace('/\D/', '', $m[1]);
    }
    if ($r['standby']) {
        return $r;
    }
    if (str_contains($t, 'NVMe Log') || preg_match('/^Critical Warning:/mi', $t)) {
        $r['protocol'] = 'NVMe';
    } elseif (preg_match('/^(ATA Version|SATA Version) is:/mi', $t) || str_contains($t, 'ATTRIBUTE_NAME')) {
        $r['protocol'] = 'ATA';
    } elseif ($field('Transport protocol') !== null || $field('Vendor') !== null) {
        $r['protocol'] = 'SCSI';
    }

    $v = &$r['vals'];
    if (preg_match('/self-assessment test result:\s*(\S+)/i', $t, $m) || preg_match('/^SMART Health Status:\s*(\S+)/mi', $t, $m)) {
        $v['health'] = in_array(strtoupper($m[1]), ['PASSED', 'OK'], true) ? 1 : 0;
    }

    // ATA-Attributtabelle:  ID# ATTRIBUTE_NAME FLAG VALUE WORST THRESH TYPE UPDATED WHEN_FAILED RAW_VALUE
    if (preg_match_all('/^\s*(\d{1,3})\s+(\S+)\s+0x[0-9a-f]{4}\s+(\d+)\s+(\d+)\s+(\d+|---)\s+\S+\s+\S+\s+(\S+)\s+(.+)$/mi', $t, $all, PREG_SET_ORDER)) {
        foreach ($all as $a) {
            $id = (int) $a[1];
            $rawStr = trim($a[7]);
            $failed = $a[6] === '-' ? null : $a[6];
            $r['attrs'][] = [$id, $a[2], (int) $a[3], (int) $a[4], $a[5] === '---' ? null : (int) $a[5], $rawStr, $failed];
            $first = preg_match('/^\d+/', $rawStr, $mm) ? (int) $mm[0] : null;
            if (isset(SMART_ATA_IDS[$id])) {
                $v[SMART_ATA_IDS[$id]] = $first;
            }
            if (($id === 194 || $id === 190) && $v['temp'] === null) {
                $v['temp'] = $first;
            }
            if ($id === 9) {
                $v['poh'] = $first;
            }
            if ($failed !== null && stripos($failed, 'FAILING_NOW') !== false) {
                $r['failing'][] = $a[2];
            }
        }
    }

    // NVMe-Gesundheitslog
    if ($r['protocol'] === 'NVMe') {
        $nv = function (string $label) use ($field): ?int {
            $x = $field($label);
            return $x === null ? null : smart_int(preg_replace('/\[.*$/', '', $x));
        };
        $cw = $field('Critical Warning');
        $r['crit_warn'] = $cw !== null ? (int) hexdec(preg_replace('/^0x/i', '', $cw)) : null;
        $v['media_err'] = $nv('Media and Data Integrity Errors');
        $v['used_pct']  = $nv('Percentage Used');
        $v['spare']     = $nv('Available Spare');
        $v['temp']    ??= $nv('Temperature');
        $v['poh']     ??= $nv('Power On Hours');
        foreach (['Critical Warning', 'Temperature', 'Available Spare', 'Available Spare Threshold', 'Percentage Used', 'Data Units Read',
                  'Data Units Written', 'Power Cycles', 'Power On Hours', 'Unsafe Shutdowns', 'Media and Data Integrity Errors',
                  'Error Information Log Entries'] as $label) {
            if (($x = $field($label)) !== null) {
                $r['attrs'][] = [null, $label, null, null, null, $x, null];
            }
        }
        $thr = $nv('Available Spare Threshold');
        if ($thr !== null && $v['spare'] !== null && $v['spare'] < $thr) {
            $r['failing'][] = 'Available Spare';
        }
    }
    // SCSI/SAS: Temperatur und Defektliste
    if ($v['temp'] === null && preg_match('/^Current Drive Temperature:\s*(\d+)/mi', $t, $m)) {
        $v['temp'] = (int) $m[1];
    }
    if ($v['realloc'] === null && preg_match('/^Elements in grown defect list:\s*(\d+)/mi', $t, $m)) {
        $v['realloc'] = (int) $m[1];
    }
    if ($v['poh'] === null && preg_match('/number of hours powered up\s*=\s*([\d.]+)/i', $t, $m)) {
        $v['poh'] = (int) $m[1];
    }

    if ($v['health'] === null && !$r['attrs'] && $r['serial'] === null) {
        $r['error'] = preg_match('/^(Smartctl open device.+|.*Unknown USB bridge.+|.*failed:.+)$/mi', $t, $m)
            ? mb_substr(trim($m[1]), 0, 120) : 'smartctl lieferte keine SMART-Werte';
    }
    return $r;
}

// ---------------------------------------------------------------
// Ampel: ok / warn / bad mit Begründung
// ---------------------------------------------------------------
function smart_assess(array $p, ?array $baseline, int $tempMax): array
{
    $v = $p['vals'];
    $bad = $warn = [];
    if ($v['health'] === 0) {
        $bad[] = 'Selbsttest: FAILED';
    }
    foreach ($p['failing'] as $f) {
        $bad[] = "$f unter Grenzwert";
    }
    if ($v['pending'] > 0) {
        $bad[] = $v['pending'] . ' wartende Sektoren';
    }
    if ($v['uncorr'] > 0) {
        $bad[] = $v['uncorr'] . ' unlesbare Sektoren';
    }
    if ($v['media_err'] > 0) {
        $bad[] = $v['media_err'] . ' Medienfehler';
    }
    if ($p['crit_warn'] > 0) {
        $bad[] = sprintf('NVMe-Warnung 0x%02X', $p['crit_warn']);
    }
    if ($v['used_pct'] !== null && $v['used_pct'] >= 100) {
        $bad[] = 'Verschleiß ' . $v['used_pct'] . ' %';
    } elseif ($v['used_pct'] !== null && $v['used_pct'] >= 80) {
        $warn[] = 'Verschleiß ' . $v['used_pct'] . ' %';
    }
    if ($v['realloc'] > 0) {
        $warn[] = $v['realloc'] . ' ersetzte Sektoren';
    }
    // Übertragungsfehler zählen nie zurück – nur warnen, wenn seit der ersten Meldung neue dazukamen (Kabel/Adapter prüfen)
    $crc0 = $baseline['crc'] ?? $v['crc'];
    if ($v['crc'] !== null && $v['crc'] > (int) $crc0) {
        $warn[] = ($v['crc'] - (int) $crc0) . ' neue Übertragungsfehler (Kabel?)';
    }
    if ($v['temp'] !== null && $v['temp'] > $tempMax) {
        $warn[] = 'zu warm: ' . $v['temp'] . ' °C';
    }
    $state = $bad ? 'bad' : ($warn ? 'warn' : 'ok');
    $info = implode(' · ', array_merge($bad, $warn));
    return [$state, $info !== '' ? mb_substr($info, 0, 160) : null];
}

// ---------------------------------------------------------------
// Speichern und vergleichen
// ---------------------------------------------------------------

// Kurzname für Ereignisse: „sdb WD10EADS“
function smart_short(array $disk): string
{
    $dev = preg_replace('#^/dev/#', '', (string) ($disk['dev'] ?? ''));
    $model = (string) ($disk['name'] ?? '') !== '' ? (string) $disk['name'] : preg_replace('/^(WDC|ST|HGST|TOSHIBA|Samsung SSD|SAMSUNG)\s+/i', '', (string) ($disk['model'] ?? 'Platte'));
    $model = preg_replace('/-[0-9A-Z]{2,}$/', '', $model);    // WD10EADS-00L5B1 -> WD10EADS
    return trim(($dev ? "$dev " : '') . $model);
}

function smart_event(PDO $db, int $deviceId, string $info): void
{
    $db->prepare("INSERT INTO device_events (device_id, event, info, created_at) VALUES (?, 'smart', ?, NOW())")
       ->execute([$deviceId, mb_substr($info, 0, 80)]);
}

function smart_fmt_bytes(?int $b): string
{
    if (!$b) {
        return '';
    }
    $tb = $b / 1e12;
    return $tb >= 1 ? rtrim(rtrim(number_format($tb, 1, ',', ''), '0'), ',') . ' TB' : round($b / 1e9) . ' GB';
}

// Meldung eines Agenten verarbeiten. $device: Zeile aus devices. Rückgabe: Kurzfassung je Platte für die Ausgabe des Agenten.
function smart_store(PDO $db, array $device, array $payload, array $settings): array
{
    $deviceId = (int) $device['id'];
    $tempMax  = (int) $settings['smart_temp_max'];
    $out = [];
    $db->prepare('UPDATE devices SET smart_push = NOW() WHERE id = ?')->execute([$deviceId]);

    foreach (array_slice((array) ($payload['disks'] ?? []), 0, 64) as $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $p = smart_parse_disk($raw);
        if ($p['ident'] === null) {
            $out[] = ['dev' => $p['dev'], 'skipped' => $p['standby'] ? 'schläft (nicht geweckt)' : ($p['error'] ?? 'nicht erkannt')];
            // schlafende Platte ohne Kopfdaten: über das Gerät zuordnen, damit „zuletzt gemeldet“ stimmt
            if ($p['standby'] && $p['dev'] !== '') {
                $db->prepare('UPDATE smart_disks SET last_seen = NOW(), standby = 1, stale = 0 WHERE device_id = ? AND dev = ? AND retired = 0')
                   ->execute([$deviceId, $p['dev']]);
            }
            continue;
        }

        $st = $db->prepare('SELECT * FROM smart_disks WHERE ident = ?');
        $st->execute([$p['ident']]);
        $disk = $st->fetch() ?: null;

        if ($disk === null) {
            $db->prepare('INSERT INTO smart_disks (device_id, ident, serial, model, family, firmware, capacity, protocol, rotation, dev, standby,
                                                   first_seen, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')
               ->execute([$deviceId, $p['ident'], mb_substr((string) $p['serial'], 0, 64), $p['model'] ? mb_substr($p['model'], 0, 96) : null,
                          $p['family'] ? mb_substr($p['family'], 0, 96) : null, $p['firmware'] ? mb_substr($p['firmware'], 0, 32) : null,
                          $p['capacity'], $p['protocol'], $p['rotation'], $p['dev'], (int) $p['standby']]);
            $disk = ['id' => (int) $db->lastInsertId(), 'device_id' => $deviceId, 'dev' => $p['dev'], 'model' => $p['model'], 'name' => null,
                     'state' => 'ok', 'baseline' => null, 'retired' => 0, 'stale' => 0, 'new' => true];
            $short = smart_short($disk);
            smart_event($db, $deviceId, 'neue Platte: ' . $short . (preg_match('/\d\s*[GT]B\b/i', $short) ? '' : ' ' . smart_fmt_bytes($p['capacity'])));
        } else {
            // Platte eines gelöschten Geräts taucht wieder auf: mit ihrem ganzen Verlauf zurückholen
            if ($disk['device_id'] === null) {
                $db->prepare('UPDATE smart_disks SET retired = 0 WHERE id = ?')->execute([$disk['id']]);
                $disk['retired'] = 0;
                smart_event($db, $deviceId, 'Platte wieder da (Verlauf übernommen): ' . smart_short($disk));
            }
            // Kopfdaten auffrischen (auch wenn die Platte in einen anderen Rechner gewandert ist)
            $db->prepare('UPDATE smart_disks SET device_id = ?, dev = ?, firmware = COALESCE(?, firmware), family = COALESCE(?, family),
                                 capacity = COALESCE(?, capacity), protocol = COALESCE(?, protocol), rotation = COALESCE(?, rotation),
                                 last_seen = NOW(), standby = ?, stale = 0
                           WHERE id = ?')
               ->execute([$deviceId, $p['dev'], $p['firmware'] ? mb_substr($p['firmware'], 0, 32) : null,
                          $p['family'] ? mb_substr($p['family'], 0, 96) : null, $p['capacity'], $p['protocol'], $p['rotation'],
                          (int) $p['standby'], $disk['id']]);
            $disk['dev'] = $p['dev'];
        }

        if ($p['standby']) {
            $out[] = ['dev' => $p['dev'], 'model' => $p['model'], 'state' => $disk['state'], 'info' => 'schläft – nicht geweckt'];
            continue;
        }

        $v = $p['vals'];
        $baseline = $disk['baseline'] ? json_decode((string) $disk['baseline'], true) : null;
        if ($baseline === null) {
            $baseline = array_filter($v, fn($x) => $x !== null) + ['ts' => date('Y-m-d H:i:s')];
            $db->prepare('UPDATE smart_disks SET baseline = ? WHERE id = ?')->execute([json_encode($baseline), $disk['id']]);
        }
        [$state, $info] = smart_assess($p, $baseline, $tempMax);

        // Vergleich mit der letzten Meldung
        $prev = $db->prepare('SELECT * FROM smart_readings WHERE disk_id = ? ORDER BY ts DESC LIMIT 1');
        $prev->execute([$disk['id']]);
        $prev = $prev->fetch() ?: null;
        $retired = (int) ($disk['retired'] ?? 0) === 1;
        $events = 0;
        if ($prev !== null && !$retired) {
            $short = smart_short($disk);
            foreach (SMART_COUNTERS as $k => $label) {
                if ($v[$k] !== null && $prev[$k] !== null && $v[$k] > (int) $prev[$k]) {
                    smart_event($db, $deviceId, "$short: $label {$prev[$k]}→{$v[$k]}");
                    $events++;
                }
            }
            if ($v['health'] === 0 && (int) $prev['health'] !== 0) {
                smart_event($db, $deviceId, "$short: Selbsttest FAILED");
                $events++;
            }
            if ($v['temp'] !== null && $v['temp'] > $tempMax && ($prev['temp'] === null || (int) $prev['temp'] <= $tempMax)) {
                smart_event($db, $deviceId, "$short: zu warm, {$v['temp']} °C");
                $events++;
            }
            $rank = ['ok' => 0, 'warn' => 1, 'bad' => 2];
            if (!$events && $rank[$state] > $rank[$disk['state']] && $info) {
                smart_event($db, $deviceId, "$short: $info");
            }
        } elseif ($prev === null && $state !== 'ok' && $info && !$retired) {
            // erste Meldung, aber schon auffällig (z. B. alte Platte im USB-Gehäuse)
            smart_event($db, $deviceId, smart_short($disk) . ": $info");
        }

        // Zeitpunkt einmal festlegen: smart_disks.last_read zeigt genau auf diese Messung
        $now = $db->query('SELECT NOW()')->fetchColumn();
        $db->prepare('INSERT IGNORE INTO smart_readings (disk_id, ts, health, temp, poh, realloc, pending, uncorr, crc, media_err, used_pct, spare)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$disk['id'], $now, $v['health'], $v['temp'], $v['poh'], $v['realloc'], $v['pending'], $v['uncorr'], $v['crc'],
                      $v['media_err'], $v['used_pct'], $v['spare']]);
        $db->prepare('UPDATE smart_disks SET state = ?, state_info = ?, attrs = ?, last_read = ? WHERE id = ?')
           ->execute([$state, $info, json_encode($p['attrs'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $now, $disk['id']]);

        $out[] = ['dev' => $p['dev'], 'model' => $p['model'], 'state' => $state, 'info' => $info ?? 'alles in Ordnung',
                  'temp' => $v['temp'], 'new' => !empty($disk['new'])];
    }
    // Agent ab Version 2: Belegung der Dateisysteme
    $db->prepare('UPDATE devices SET smart_agent = ? WHERE id = ?')->execute([max(1, min(255, (int) ($payload['agent'] ?? 1))), $deviceId]);
    if (isset($payload['fs']) && is_array($payload['fs'])) {
        smart_store_volumes($db, $deviceId, $payload['fs'], $settings);
    }
    return $out;
}

// ---------------------------------------------------------------
// Belegung der Dateisysteme (df vom Agenten, Werte in KiB)
// ---------------------------------------------------------------

// Blockgerät aus /sys (sda, nvme0n1, mmcblk0) auf die Schreibweise von smartctl bringen (/dev/sda, /dev/nvme0)
function smart_blk_norm(string $name): string
{
    $name = preg_replace('#^/dev/#', '', trim($name));
    return preg_replace('/^(nvme\d+)n\d+$/', '$1', $name);
}

function smart_store_volumes(PDO $db, int $deviceId, array $fs, array $settings): void
{
    $warnPct = max(50, min(99, (int) ($settings['vol_warn_pct'] ?? 90)));
    // Platten dieses Rechners nach Gerätename
    $byDev = [];
    $st = $db->prepare('SELECT id, dev FROM smart_disks WHERE device_id = ? AND retired = 0 AND dev IS NOT NULL');
    $st->execute([$deviceId]);
    foreach ($st as $r) {
        $byDev[smart_blk_norm((string) $r['dev'])] = (int) $r['id'];
    }
    $old = [];
    $st = $db->prepare('SELECT mount, warned FROM smart_volumes WHERE device_id = ?');
    $st->execute([$deviceId]);
    foreach ($st as $r) {
        $old[$r['mount']] = (int) $r['warned'];
    }

    $seen = [];
    $up = $db->prepare('INSERT INTO smart_volumes (device_id, mount, src, fstype, size, used, avail, disks, disk_id, warned, updated)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                        ON DUPLICATE KEY UPDATE src = VALUES(src), fstype = VALUES(fstype), size = VALUES(size), used = VALUES(used),
                          avail = VALUES(avail), disks = VALUES(disks), disk_id = VALUES(disk_id), warned = VALUES(warned), updated = NOW()');
    $day = $db->prepare('INSERT INTO smart_volume_days (device_id, mount, day, size, used, avail) VALUES (?, ?, CURDATE(), ?, ?, ?)
                         ON DUPLICATE KEY UPDATE size = VALUES(size), used = VALUES(used), avail = VALUES(avail)');
    foreach (array_slice($fs, 0, 64) as $f) {
        if (!is_array($f)) {
            continue;
        }
        $mount = mb_substr(trim((string) ($f['mount'] ?? '')), 0, 160);
        $size = (int) ($f['size'] ?? 0) * 1024;
        $used = (int) ($f['used'] ?? 0) * 1024;
        $avail = (int) ($f['avail'] ?? 0) * 1024;
        if ($mount === '' || $size <= 0 || $used < 0 || $avail < 0 || isset($seen[$mount])) {
            continue;
        }
        $seen[$mount] = true;
        $names = array_values(array_unique(array_filter(array_map('smart_blk_norm', preg_split('/\s+/', (string) ($f['disks'] ?? '')) ?: []))));
        $ids = array_values(array_unique(array_filter(array_map(fn($n) => $byDev[$n] ?? null, $names))));
        // eindeutig einer Platte zugeordnet (auch RAID 1 über mehrere Partitionen derselben Platte)
        $diskId = count($ids) === 1 && count($names) === 1 ? $ids[0] : null;

        $pct = $used + $avail > 0 ? $used / ($used + $avail) * 100 : 0;
        $warned = $old[$mount] ?? 0;
        if ($pct >= $warnPct && !$warned) {
            smart_event($db, $deviceId, sprintf('Speicher fast voll: %s %d %% (%s frei)', $mount, (int) floor($pct), smart_fmt_free($avail)));
            $warned = 1;
        } elseif ($pct < $warnPct - 2) {
            $warned = 0;        // erst nach etwas Luft wieder scharf, damit es an der Grenze nicht ständig meldet
        }
        $up->execute([$deviceId, $mount, mb_substr((string) ($f['src'] ?? ''), 0, 96) ?: null, mb_substr((string) ($f['type'] ?? ''), 0, 16) ?: null,
                      $size, $used, $avail, $names ? mb_substr(implode(' ', $names), 0, 160) : null, $diskId, $warned]);
        $day->execute([$deviceId, $mount, $size, $used, $avail]);
    }
    // nicht mehr eingehängt: entfernen (der Tagesverlauf bleibt bis zum Aufräumen)
    $gone = array_diff(array_keys($old), array_keys($seen));
    if ($gone) {
        $del = $db->prepare('DELETE FROM smart_volumes WHERE device_id = ? AND mount = ?');
        foreach ($gone as $m) {
            $del->execute([$deviceId, $m]);
        }
    }
}

// freier Platz lesbar: 950 MB, 12 GB, 1,4 TB
function smart_fmt_free(int $b): string
{
    if ($b >= 1e12) {
        return rtrim(rtrim(number_format($b / 1e12, 1, ',', ''), '0'), ',') . ' TB';
    }
    return $b >= 1e10 ? round($b / 1e9) . ' GB' : ($b >= 1e9 ? number_format($b / 1e9, 1, ',', '') . ' GB' : round($b / 1e6) . ' MB');
}

// Agent meldet sich nicht mehr: einmal je Gerät ein Ereignis, Platten grau (Aufruf stündlich aus tick.php)
function smart_check_stale(PDO $db, array $settings): int
{
    $h = max(1, (int) $settings['smart_stale_hours']);
    $st = $db->prepare('SELECT device_id, COUNT(*) AS n, MIN(last_seen) AS since FROM smart_disks
                         WHERE retired = 0 AND stale = 0 AND device_id IS NOT NULL AND last_seen < NOW() - INTERVAL ? HOUR GROUP BY device_id');
    $st->execute([$h]);
    $n = 0;
    foreach ($st->fetchAll() as $r) {
        smart_event($db, (int) $r['device_id'], sprintf('Festplatten: keine Meldung seit %s (%d Platte%s)',
            date('d.m. H:i', strtotime($r['since'])), $r['n'], $r['n'] > 1 ? 'n' : ''));
        $n++;
    }
    $db->prepare('UPDATE smart_disks SET stale = 1 WHERE retired = 0 AND stale = 0 AND last_seen < NOW() - INTERVAL ? HOUR')->execute([$h]);
    return $n;
}
