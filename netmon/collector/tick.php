<?php
// netmon – Taktgeber, läuft per Cron jede Minute (/etc/cron.d/netmon)
// Entscheidet anhand der Einstellungen, ob Scan, Speedtest oder Aufräumen fällig sind.

declare(strict_types=1);

// Nur von der Kommandozeile (Cron), nie über den Browser
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$cfg = require dirname(__DIR__) . '/config.php';
require __DIR__ . '/settings.php';

$db = netmon_pdo($cfg);
netmon_upgrade($db);   // neue Spalten/Tabellen nach einem Update, auch ohne Aufruf der Weboberfläche
$s  = netmon_settings($db, $cfg);

$minute = (int) date('G') * 60 + (int) date('i');   // Minute des Tages

$run = function (string $script, array $args = []) {
    $cmd = sprintf('%s %s %s >> %s 2>&1 &',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . "/$script.php"),
        implode(' ', array_map('escapeshellarg', $args)),
        escapeshellarg("/var/log/netmon-$script.log"));
    exec($cmd);
};

// Netzwerkscan
$scanEvery = max(1, (int) $s['scan_interval']);
if ($minute % $scanEvery === 0 || $s['scan_request']) {
    if ($s['scan_request']) {
        netmon_set($db, 'scan_request', 0);
    }
    $run('scan');
    $run('switches');   // Port-Status der Netgear-Plus-Switches im selben Takt
}

// Speedtest, versetzt um 7 Minuten, damit er nicht mit dem Scan zusammenfällt
// (alle Intervalle teilen 1440, deshalb passt der Takt über Mitternacht)
if ($s['speedtest_enabled']) {
    $speedEvery = max(10, (int) $s['speedtest_interval']);
    // Ookla sperrt die kostenlose CLI bei häufigen Tests („Limit reached“) -> höchstens stündlich
    if ($s['speedtest_tool'] === 'ookla') {
        $speedEvery = max(60, $speedEvery);
    }
    if ((($minute - 7) % $speedEvery + $speedEvery) % $speedEvery === 0 || $s['speedtest_request']) {
        if ($s['speedtest_request']) {
            netmon_set($db, 'speedtest_request', 0);
        }
        $run('speedtest');
    }
}

// Switch-LEDs nach Zeitplan
$hm = date('H:i');
if ($s['led_off'] !== '' && $hm === $s['led_off']) {
    $run('leds', ['aus']);
} elseif ($s['led_on'] !== '' && $hm === $s['led_on']) {
    $run('leds', ['an']);
}

// Festplatten: stündlich prüfen, ob sich ein Agent nicht mehr meldet
if ($minute % 60 === 13) {
    require_once __DIR__ . '/smart_lib.php';
    try {
        smart_check_stale($db, $s);
    } catch (PDOException $e) {
        error_log('netmon tick smart: ' . $e->getMessage());
    }
}

// Festplatten per SSH (NAS): alle 5 Minuten nachsehen, ob ein Gerät dran ist (je Gerät stündlich)
if ($minute % 5 === 2) {
    try {
        if ($db->query('SELECT 1 FROM devices WHERE smart_ssh_user IS NOT NULL LIMIT 1')->fetchColumn()) {
            $run('smart_ssh');
        }
    } catch (PDOException $e) {
        error_log('netmon tick smart_ssh: ' . $e->getMessage());
    }
}

// Nächtliches Aufräumen um 3:30 Uhr
if ($minute === 3 * 60 + 30) {
    $run('cleanup');
}
