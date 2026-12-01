<?php
// netmon – Festplatten per SSH abfragen (für NAS und Geräte mit eigener Firmware, z. B. WD My Cloud)
// netmon meldet sich an, schickt das Skript agent/netmon-smart.sh mit, führt es einmal aus („--stdout“)
// und löscht es wieder. Auf dem Gerät wird nichts installiert, kein Cron – übersteht Neustarts und Resets.
// Ausgewertet wird genau wie beim Agenten (smart_store).
//
// Von der Kommandozeile (tick.php alle 5 Minuten): fragt alle Geräte ab, die seit 55 Minuten nicht dran waren
//   php smart_ssh.php            fällige Geräte
//   php smart_ssh.php 12         nur Gerät 12, sofort

declare(strict_types=1);

require_once __DIR__ . '/smart_lib.php';
require_once __DIR__ . '/vendor/autoload.php';

use phpseclib3\Net\SSH2;

const SMART_SSH_EVERY_MIN = 55;

// Fingerabdruck wie bei „ssh-keygen -l“: SHA256:…
function smart_ssh_fingerprint(string $hostKey): string
{
    $blob = base64_decode(explode(' ', trim($hostKey))[1] ?? '', true) ?: $hostKey;
    return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
}

// Ein Gerät abfragen. $trustNewKey: neuen Host-Schlüssel übernehmen (Einrichten, „Jetzt testen“, nach einem Reset)
function smart_ssh_poll(PDO $db, int $deviceId, array $settings, bool $trustNewKey = false): array
{
    $st = $db->prepare('SELECT id, name, hostname, vendor, mac, INET_NTOA(ip) AS ip, smart_ssh_user, smart_ssh_pass, smart_ssh_port, smart_ssh_hostkey
                          FROM devices WHERE id = ?');
    $st->execute([$deviceId]);
    $dev = $st->fetch();
    if (!$dev || !$dev['smart_ssh_user']) {
        return ['ok' => false, 'error' => 'Für dieses Gerät ist keine SSH-Abfrage eingerichtet'];
    }
    $db->prepare('UPDATE devices SET smart_ssh_try = NOW() WHERE id = ?')->execute([$deviceId]);

    $fail = function (string $msg) use ($db, $deviceId): array {
        $db->prepare('UPDATE devices SET smart_ssh_err = ? WHERE id = ?')->execute([mb_substr($msg, 0, 255), $deviceId]);
        return ['ok' => false, 'error' => $msg];
    };

    $ip = (string) $dev['ip'];
    $port = (int) ($dev['smart_ssh_port'] ?: 22);
    if ($ip === '') {
        return $fail('Gerät hat keine IP-Adresse');
    }
    try {
        $ssh = new SSH2($ip, $port, 10);
        $hostKey = $ssh->getServerPublicHostKey();
        if ($hostKey === false) {
            return $fail("Keine Verbindung zu $ip:$port – ist SSH auf dem Gerät eingeschaltet?");
        }
        $fp = smart_ssh_fingerprint($hostKey);
        if ($dev['smart_ssh_hostkey'] && !hash_equals($dev['smart_ssh_hostkey'], $fp) && !$trustNewKey) {
            return $fail('Der SSH-Schlüssel des Geräts hat sich geändert (Reset oder neue Firmware?). '
                       . 'Wenn das stimmt: im Reiter Platten beim Gerät „Jetzt testen“ – das übernimmt den neuen Schlüssel.');
        }
        if (!$ssh->login((string) $dev['smart_ssh_user'], (string) $dev['smart_ssh_pass'])) {
            return $fail('Anmeldung abgelehnt – Benutzer und Passwort prüfen (WD My Cloud: Benutzer „sshd“, Passwort aus dem Dashboard)');
        }
        $script = (string) file_get_contents(dirname(__DIR__) . '/agent/netmon-smart.sh');
        if ($script === '' || str_contains($script, "\nNETMON_EOF")) {
            return $fail('agent/netmon-smart.sh fehlt oder ist beschädigt');
        }
        // Skript in eine Datei schreiben und ausführen – nicht über stdin, sonst könnten Befehle im Skript es mitlesen
        $cmd = "f=/tmp/netmon-smart.\$\$; cat > \"\$f\" <<'NETMON_EOF'\n" . rtrim($script, "\n")
             . "\nNETMON_EOF\nsh \"\$f\" --stdout; r=\$?; rm -f \"\$f\"; exit \$r\n";
        $ssh->setTimeout(150);
        $ssh->enableQuietMode();                   // Fehlerausgabe getrennt halten
        $out = (string) $ssh->exec($cmd);
        $err = trim((string) $ssh->getStdError());
        $ssh->disconnect();
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (stripos($msg, 'Connection refused') !== false || stripos($msg, 'Cannot connect') !== false) {
            $msg = "Keine Verbindung zu $ip:$port – ist SSH auf dem Gerät eingeschaltet?";
        } elseif (stripos($msg, 'timed out') !== false || stripos($msg, 'timeout') !== false) {
            $msg = "Zeitüberschreitung bei $ip:$port";
        }
        return $fail('SSH: ' . $msg);
    }

    $pos = strpos($out, '{');
    $payload = $pos === false ? null : json_decode(substr($out, $pos), true, 64, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($payload) || !isset($payload['disks'])) {
        $why = $err !== '' ? $err : trim($out);
        $why = preg_replace('/^netmon-smart:\s*/m', '', $why);
        if (str_contains($why, 'als root starten')) {
            $why = 'der Benutzer hat keine root-Rechte, smartctl braucht root (WD My Cloud: Benutzer „sshd“)';
        }
        return $fail('Das Gerät hat keine Daten geliefert: ' . mb_substr($why !== '' ? $why : 'leere Antwort', 0, 200));
    }

    $disks = smart_store($db, $dev, $payload, $settings);
    $db->prepare('UPDATE devices SET smart_ssh_err = NULL, smart_ssh_hostkey = ? WHERE id = ?')->execute([$fp, $deviceId]);
    return [
        'ok' => true, 'disks' => $disks, 'fs' => count((array) ($payload['fs'] ?? [])),
        'host' => (string) ($payload['host'] ?? ''), 'smartctl' => (string) ($payload['smartctl'] ?? ''), 'hostkey' => $fp,
        'keyChanged' => $dev['smart_ssh_hostkey'] && $dev['smart_ssh_hostkey'] !== $fp,
    ];
}

// ---------------------------------------------------------------
// Kommandozeile (Cron über tick.php)
// ---------------------------------------------------------------
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $lock = fopen(sys_get_temp_dir() . '/netmon-smart-ssh.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        exit(0);                                   // läuft schon
    }
    $cfg = require dirname(__DIR__) . '/config.php';
    require_once __DIR__ . '/settings.php';
    $db = netmon_pdo($cfg);
    $s = netmon_settings($db, $cfg);

    if (isset($argv[1]) && ctype_digit($argv[1])) {
        $ids = [(int) $argv[1]];
    } else {
        $ids = $db->query('SELECT id FROM devices WHERE smart_ssh_user IS NOT NULL
                             AND (smart_ssh_try IS NULL OR smart_ssh_try < NOW() - INTERVAL ' . SMART_SSH_EVERY_MIN . ' MINUTE)')
                  ->fetchAll(PDO::FETCH_COLUMN);
    }
    foreach ($ids as $id) {
        $r = smart_ssh_poll($db, (int) $id, $s);
        echo date('Y-m-d H:i:s') . " Gerät $id: " . ($r['ok']
            ? sprintf('ok – %d Platten, %d Dateisysteme', count($r['disks']), $r['fs'])
            : 'FEHLER ' . $r['error']) . "\n";
    }
}
