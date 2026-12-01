<?php
// netmon – Annahme der Festplatten-Werte vom Agenten netmon-smart (agent/netmon-smart.sh)
// POST, JSON, Header „X-Netmon-Key: <Schlüssel>“. Den Schlüssel erzeugt der Admin im Reiter „Platten“ je Gerät.
// Ohne Anmeldung erreichbar – der Schlüssel ist die Anmeldung. Gespeichert wird nur sein SHA-256.

declare(strict_types=1);

require __DIR__ . '/db.php';
require __DIR__ . '/collector/smart_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function smart_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    smart_fail(405, 'POST erwartet – dieser Pfad ist für den Agenten netmon-smart');
}
$key = trim((string) ($_SERVER['HTTP_X_NETMON_KEY'] ?? ''));
if (!preg_match('/^[0-9a-f]{32,64}$/', $key)) {
    usleep(500000);
    smart_fail(403, 'Schlüssel fehlt oder ist ungültig');
}
$st = db()->prepare('SELECT id, name, hostname, INET_NTOA(ip) AS ip FROM devices WHERE smart_key = ?');
$st->execute([hash('sha256', $key)]);
$device = $st->fetch();
if (!$device) {
    usleep(800000);   // Ausprobieren bremsen
    smart_fail(403, 'Schlüssel unbekannt – im Reiter „Platten“ neu erzeugen');
}

$body = file_get_contents('php://input', false, null, 0, 8 * 1024 * 1024) ?: '';
$payload = json_decode($body, true, 64, JSON_INVALID_UTF8_SUBSTITUTE);
if (!is_array($payload)) {
    smart_fail(400, 'Ungültige Daten (kein JSON) – ' . json_last_error_msg());
}

try {
    $disks = smart_store(db(), $device, $payload, settings());
} catch (Throwable $e) {
    error_log('netmon smart_push: ' . $e->getMessage());
    smart_fail(500, 'Serverfehler, Details im Apache-Log');
}
echo json_encode(['ok' => true, 'device' => $device['name'] ?: ($device['hostname'] ?: $device['ip']), 'disks' => $disks],
                 JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
