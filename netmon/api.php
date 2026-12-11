<?php
// netmon – JSON-Schnittstelle für die Weboberfläche (nur mit Anmeldung)
// Lesen (GET):     status, tree, speed, events, devices, settings*, users*, smart, smart_disk
// Schreiben (POST, JSON + Header X-CSRF-Token):
//   save_device*, delete_device*, save_settings*, save_zone*, delete_zone*,
//   save_user*, delete_user*, run_now*, change_password,
//   smart_agent*, smart_agent_remove*, smart_ssh_save*, smart_disk_save*, smart_disk_delete*, transfer_device*
// Lesen nur für Admins: delete_info (was beim Löschen verloren ginge, Vorschlag zum Übertragen)
// * nur für Admins

declare(strict_types=1);

require __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const DEVICE_TYPES = ['router', 'switch', 'ap', 'server', 'nas', 'pc', 'laptop', 'pi', 'iot', 'kamera', 'tv', 'handy',
                      'tablet', 'drucker', 'konsole', 'lautsprecher', 'funk', 'sonstiges'];
const INFRA_TYPES  = ['router', 'switch', 'ap'];
const SMART_HOST_TYPES = ['server', 'nas', 'pi', 'pc', 'laptop'];   // typische Geräte für den Festplatten-Agenten

final class HttpError extends RuntimeException {}

try {
    if (current_user() === null) {
        throw new HttpError('Bitte anmelden', 401);
    }
    $action = $_GET['action'] ?? '';
    if ($action === 'switch_pages') {   // Download statt JSON
        admin();
        switchPages((int) ($_GET['id'] ?? 0));
        exit;
    }
    $out = match ($action) {
        'status'          => status(),
        'tree'            => tree(),
        'speed'           => speed($_GET['range'] ?? '7d'),
        'events'          => events(),
        'devices'         => devices(),
        'settings'        => admin() ?? settingsGet(),
        'users'           => admin() ?? usersGet(),
        'save_device'     => admin() ?? saveDevice(body()),
        'delete_device'   => admin() ?? deleteDevice(body()),
        'delete_info'     => admin() ?? deleteInfo((int) ($_GET['id'] ?? 0)),
        'transfer_device' => admin() ?? transferDevice(body()),
        'create_device'   => admin() ?? createDevice(body()),
        'save_room_layout'=> admin() ?? saveRoomLayout(body()),
        'save_rack_layout'=> admin() ?? saveRackLayout(body()),
        'switch_poll'     => admin() ?? switchPoll(body()),
        'switch_cable'    => admin() ?? switchCable(body()),
        'switch_port'     => family() ?? switchPortSet(body()),
        'quick'           => quick(),
        'quick_pin'       => admin() ?? quickPin(body()),
        'leds_all'        => family() ?? ledsAll(body()),
        'router_action'   => family() ?? routerAction(body()),
        'wan_get'         => wanGet((int) ($_GET['id'] ?? 0)),
        'wan_set'         => family() ?? wanSet(body()),
        'connect'         => admin() ?? connectDevices(body()),
        'dismiss_suggestion' => admin() ?? dismissSuggestion(body()),
        'switch_drivers'  => admin() ?? switchDriverList(),
        'history'         => deviceHistory((int) ($_GET['id'] ?? 0), (string) ($_GET['range'] ?? '1h')),
        'live'            => deviceLive((int) ($_GET['id'] ?? 0)),
        'save_settings'   => admin() ?? settingsSave(body()),
        'save_zone'       => admin() ?? zoneSave(body()),
        'delete_zone'     => admin() ?? zoneDelete(body()),
        'save_user'       => admin() ?? userSave(body()),
        'delete_user'     => admin() ?? userDelete(body()),
        'run_now'         => admin() ?? runNow(body()),
        'change_password' => changePassword(body()),
        'smart'           => smartList(),
        'smart_disk'      => smartDisk((int) ($_GET['id'] ?? 0), (string) ($_GET['range'] ?? '30d')),
        'smart_volume'    => smartVolume((int) ($_GET['device'] ?? 0), (string) ($_GET['mount'] ?? ''), (string) ($_GET['range'] ?? '30d')),
        'smart_agent'     => admin() ?? smartAgent(body()),
        'smart_agent_remove' => admin() ?? smartAgentRemove(body()),
        'smart_ssh_save'  => admin() ?? smartSshSave(body()),
        'smart_disk_save' => admin() ?? smartDiskSave(body()),
        'smart_disk_delete' => admin() ?? smartDiskDelete(body()),
        default           => throw new InvalidArgumentException('Unbekannte Aktion'),
    };
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
} catch (HttpError $e) {
    http_response_code($e->getCode());
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('netmon api: ' . $e->getMessage());
    echo json_encode(['error' => 'Serverfehler, Details im Apache-Log'], JSON_UNESCAPED_UNICODE);
}

// ---------------------------------------------------------------

// Gibt null zurück, wenn der Benutzer Admin ist, sonst Abbruch mit 403
function admin(): ?array
{
    if (!is_admin()) {
        throw new HttpError('Nur für Admins', 403);
    }
    return null;
}

function family(): ?array
{
    if (!can_switch()) {
        throw new HttpError('Dein Konto darf nur ansehen – zum Sperren bitte den Admin fragen', 403);
    }
    return null;
}

function body(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new InvalidArgumentException('POST erwartet');
    }
    if (!hash_equals(csrf_token(), (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        throw new HttpError('Sitzung abgelaufen, bitte Seite neu laden', 403);
    }
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($data)) {
        throw new InvalidArgumentException('Ungültige Daten');
    }
    return $data;
}

function displayName(array $d): string
{
    foreach (['name', 'hostname', 'vendor', 'mac'] as $k) {
        if (!empty($d[$k])) {
            return (string) $d[$k];
        }
    }
    return 'unbekannt';
}

// Kopfzeile: letzter Scan, letzter Speedtest, Anzahl online
function status(): array
{
    $db = db();
    $scan  = $db->query('SELECT started_at, hosts_up, duration_ms FROM scans ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    $speed = $db->query('SELECT created_at, download_mbps, upload_mbps, ping_ms, error FROM speedtests ORDER BY created_at DESC, id DESC LIMIT 1')->fetch() ?: null;
    $cnt   = $db->query('SELECT SUM(is_online) AS online, COUNT(*) AS total FROM devices WHERE is_virtual = 0')->fetch();
    $new24 = (int) $db->query("SELECT COUNT(*) FROM device_events WHERE event = 'neu' AND created_at > NOW() - INTERVAL 1 DAY")->fetchColumn();
    return [
        'scan'   => $scan,
        'speed'  => $speed,
        'online' => (int) $cnt['online'],
        'total'  => (int) $cnt['total'],
        'new24h' => $new24,
        'subnet' => settings()['subnet'],
        'speedtestEnabled' => (bool) settings()['speedtest_enabled'],
        'animations'       => (bool) settings()['animations'],
        'user'   => ['name' => current_user()['username'], 'role' => current_user()['role']],
    ];
}

// Baum: Router -> Switches -> Bereiche -> Geräte, als flache Liste mit parent
function tree(): array
{
    $db = db();
    $devs  = $db->query(
        'SELECT id, mac, ip AS ipn, INET_NTOA(ip) AS ip, hostname, vendor, name, location, device_type, parent_id, port,
                is_private_mac, is_virtual, is_online, missed_scans, last_seen, sw_uplink,
                TIMESTAMPDIFF(HOUR, last_seen, NOW()) AS off_hours
           FROM devices ORDER BY ipn IS NULL, ipn, name'
    )->fetchAll();
    $ports = switchPorts();
    $wifi = wifiByMac();
    $hideDays = (int) settings()['hide_offline_days'];
    $typeOf = array_column($devs, 'device_type', 'id');
    $zones = $db->query('SELECT id, name, ip_from, ip_to, zone_type, parent_device_id FROM zones ORDER BY sort, ip_from')->fetchAll();

    // Wurzel: erster Router, sonst ein virtueller Knoten
    $rootId = null;
    foreach ($devs as $d) {
        if ($d['device_type'] === 'router') {
            $rootId = 'd' . $d['id'];
            break;
        }
    }
    $nodes = [];
    if ($rootId === null) {
        $rootId = 'root';
        $nodes['root'] = ['id' => 'root', 'parent' => null, 'kind' => 'infra', 'label' => settings()['subnet'], 'online' => true];
    }

    foreach ($zones as $z) {
        $nodes['z' . $z['id']] = [
            'id'       => 'z' . $z['id'],
            'parent'   => $z['parent_device_id'] ? 'd' . $z['parent_device_id'] : $rootId,
            'kind'     => 'zone',
            'label'    => $z['name'],
            'zoneType' => $z['zone_type'],
            'range'    => long2ip((int) $z['ip_from']) . ' – ' . long2ip((int) $z['ip_to']),
        ];
    }

    foreach ($devs as $d) {
        $id = 'd' . $d['id'];
        $w = $d['mac'] ? ($wifi[$d['mac']] ?? null) : null;
        // WLAN-Geräte, die nur an Router/AP „geparkt“ oder gar nicht zugeordnet sind, hängen am AP, an dem sie gerade angemeldet sind
        $wifiAuto = $w && isset($typeOf[$w['apId']]) && $w['apId'] !== (int) $d['id']
            && (!$d['parent_id'] || in_array($typeOf[$d['parent_id']] ?? '', ['router', 'ap'], true));
        if ($id === $rootId) {
            $parent = null;
        } elseif ($wifiAuto && ($typeOf[$w['apId']] ?? '') === 'router') {
            // WLAN des Routers als eigener, zuklappbarer Zweig unter dem Router
            $parent = 'w' . $w['apId'];
            $nodes[$parent] ??= ['id' => $parent, 'parent' => 'd' . $w['apId'], 'kind' => 'zone', 'zoneType' => 'wlan',
                                 'label' => 'WLAN', 'range' => 'Geräte im WLAN des Routers'];
        } elseif ($wifiAuto) {
            $parent = 'd' . $w['apId'];
        } elseif ($d['parent_id']) {
            $parent = 'd' . $d['parent_id'];
        } else {
            $parent = $rootId;
            foreach ($d['ipn'] === null ? [] : $zones as $z) {
                if ((int) $d['ipn'] >= (int) $z['ip_from'] && (int) $d['ipn'] <= (int) $z['ip_to']) {
                    $parent = 'z' . $z['id'];
                    break;
                }
            }
        }
        $nodes[$id] = [
            'id'        => $id,
            'dbId'      => (int) $d['id'],
            'parent'    => $parent,
            'kind'      => in_array($d['device_type'], INFRA_TYPES, true) ? 'infra' : 'device',
            'label'     => displayName($d),
            'ip'        => $d['ip'],
            'mac'       => $d['mac'],
            'vendor'    => $d['vendor'],
            'hostname'  => $d['hostname'],
            'location'  => $d['location'],
            'type'      => $d['device_type'],
            'port'      => $d['port'],
            'online'    => (bool) $d['is_online'],
            'missed'    => (int) $d['missed_scans'],
            'private'   => (bool) $d['is_private_mac'],
            'virtual'   => (bool) $d['is_virtual'],
            'lastSeen'  => $d['last_seen'],
            'stale'     => $hideDays > 0 && !$d['is_online'] && !$d['is_virtual'] && (int) $d['off_hours'] >= $hideDays * 24,
            'wifi'      => $w,
            'wifiAuto'  => $wifiAuto,
            'ports'     => $ports[(int) $d['id']] ?? null,
            'uplink'    => $d['sw_uplink'] !== null ? (int) $d['sw_uplink'] : null,
        ];
    }

    // Verweise auf nicht vorhandene Eltern und Zyklen auflösen -> an die Wurzel hängen
    foreach ($nodes as $id => $n) {
        if ($n['parent'] !== null && !isset($nodes[$n['parent']])) {
            $nodes[$id]['parent'] = $rootId;
        }
    }
    foreach (array_keys($nodes) as $id) {
        $seen = [$id => true];
        $p = $nodes[$id]['parent'];
        while ($p !== null) {
            if (isset($seen[$p])) {
                $nodes[$id]['parent'] = $id === $rootId ? null : $rootId;
                break;
            }
            $seen[$p] = true;
            $p = $nodes[$p]['parent'] ?? null;
        }
    }

    $layout = json_decode((string) settings()['room_layout'], true);
    $rack = json_decode((string) settings()['rack_layout'], true);
    return ['root' => $rootId, 'nodes' => array_values($nodes), 'hideDays' => $hideDays, 'roomLayout' => is_array($layout) ? $layout : (object) [],
            'rackLayout' => is_array($rack) && $rack ? $rack : (object) []];
}

// WLAN-Clients aller APs: MAC => Zeile (leer, solange die Tabelle fehlt)
function wifiByMac(): array
{
    $out = [];
    try {
        foreach (db()->query('SELECT mac, ap_id, band, guest, signal_dbm, tx_kbps, rx_kbps, online_s, host, updated FROM wifi_clients') as $r) {
            $out[$r['mac']] = [
                'apId' => (int) $r['ap_id'], 'band' => $r['band'], 'guest' => (bool) $r['guest'],
                'signal' => $r['signal_dbm'] !== null ? (int) $r['signal_dbm'] : null,
                'tx' => $r['tx_kbps'] !== null ? (int) $r['tx_kbps'] : null, 'rx' => $r['rx_kbps'] !== null ? (int) $r['rx_kbps'] : null,
                'online' => $r['online_s'] !== null ? (int) $r['online_s'] : null, 'host' => $r['host'], 'updated' => $r['updated'],
            ];
        }
    } catch (PDOException $e) {
    }
    return $out;
}

// Port-Status aller abgefragten Switches: device_id => Liste
function switchPorts(): array
{
    $out = [];
    try {
        $rows = db()->query('SELECT device_id, port, link, admin_off, speed, descr, rx_bps, tx_bps, crc, updated, cable_result, cable_dist, cable_at FROM switch_ports ORDER BY device_id, port')->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
    foreach ($rows as $r) {
        $out[(int) $r['device_id']][] = [
            'p' => (int) $r['port'], 'link' => (bool) $r['link'], 'off' => (bool) ($r['admin_off'] ?? 0), 'speed' => $r['speed'],
            'rx' => $r['rx_bps'] !== null ? (int) $r['rx_bps'] : null, 'tx' => $r['tx_bps'] !== null ? (int) $r['tx_bps'] : null,
            'crc' => $r['crc'] !== null ? (int) $r['crc'] : null, 'updated' => $r['updated'], 'desc' => $r['descr'],
            'cable' => $r['cable_result'] !== null ? ['result' => $r['cable_result'], 'dist' => $r['cable_dist'], 'at' => $r['cable_at']] : null,
        ];
    }
    return $out;
}

// Speedtest-Verlauf
function speed(string $range): array
{
    $db = db();
    $days = match ($range) {
        '24h'  => 1,
        '7d'   => 7,
        '30d'  => 30,
        '365d' => 365,
        default => throw new InvalidArgumentException('Ungültiger Zeitraum'),
    };

    if ($days > 30) {
        // Langzeit: verdichtete Tageswerte plus Tagesmittel der Rohdaten
        $st = $db->prepare(
            "SELECT t, down, up, ping FROM (
               SELECT day AS t, down_avg AS down, up_avg AS up, ping_avg AS ping
                 FROM speedtests_daily WHERE day >= CURDATE() - INTERVAL ? DAY
               UNION ALL
               SELECT DATE(created_at), AVG(download_mbps), AVG(upload_mbps), AVG(ping_ms)
                 FROM speedtests WHERE error IS NULL AND created_at >= CURDATE() - INTERVAL ? DAY
                GROUP BY DATE(created_at)
             ) x ORDER BY t"
        );
        $st->execute([$days, $days]);
        $rows = $st->fetchAll();
        $points = array_map(fn($r) => [
            't' => (string) $r['t'], 'down' => num($r['down']), 'up' => num($r['up']), 'ping' => num($r['ping']), 'error' => null,
        ], $rows);
        $daily = true;
    } else {
        $st = $db->prepare(
            'SELECT created_at, download_mbps, upload_mbps, ping_ms, error
               FROM speedtests WHERE created_at >= NOW() - INTERVAL ? DAY ORDER BY created_at'
        );
        $st->execute([$days]);
        $points = array_map(fn($r) => [
            't' => $r['created_at'], 'down' => num($r['download_mbps']), 'up' => num($r['upload_mbps']),
            'ping' => num($r['ping_ms']), 'error' => $r['error'],
        ], $st->fetchAll());
        $daily = false;
    }

    $ok = array_filter($points, fn($p) => $p['down'] !== null);
    $stat = fn(string $k, callable $fn) => $ok ? round($fn(array_column($ok, $k)), 1) : null;

    return [
        'range'  => $range,
        'daily'  => $daily,
        'points' => array_values($points),
        'errors' => count($points) - count($ok),
        'stats'  => [
            'down' => ['avg' => $stat('down', fn($a) => array_sum($a) / count($a)), 'min' => $stat('down', 'min'), 'max' => $stat('down', 'max')],
            'up'   => ['avg' => $stat('up',   fn($a) => array_sum($a) / count($a)), 'min' => $stat('up', 'min'),   'max' => $stat('up', 'max')],
            'ping' => ['avg' => $stat('ping', fn($a) => array_sum($a) / count($a)), 'min' => $stat('ping', 'min'), 'max' => $stat('ping', 'max')],
        ],
    ];
}

function num(mixed $v): ?float
{
    return $v === null ? null : round((float) $v, 2);
}

// Letzte Statuswechsel
function events(): array
{
    $rows = db()->query(
        'SELECT e.created_at, e.event, INET_NTOA(e.old_ip) AS old_ip, INET_NTOA(e.new_ip) AS new_ip, e.info,
                d.id, d.name, d.location, d.hostname, d.vendor, d.mac
           FROM device_events e JOIN devices d ON d.id = e.device_id
          ORDER BY e.id DESC LIMIT 1000'
    )->fetchAll();
    return array_map(fn($r) => [
        't'      => $r['created_at'],
        'event'  => $r['event'],
        'oldIp'  => $r['old_ip'],
        'newIp'  => $r['new_ip'],
        'device' => displayName($r),
        'location' => $r['location'],
        'info'   => $r['info'],
        'vendor' => $r['vendor'],
        'mac'    => $r['mac'],
        'search' => mb_strtolower(implode(' ', array_filter([$r['name'], $r['location'], $r['hostname'], $r['vendor'], $r['mac'], $r['old_ip'], $r['new_ip'], $r['info']]))),
        'dbId'   => (int) $r['id'],
    ], $rows);
}

// Geräteliste zum Bearbeiten
function devices(): array
{
    $rows = db()->query(
        'SELECT id, mac, INET_NTOA(ip) AS ip, ip AS ipn, hostname, vendor, name, location, device_type, parent_id, port, notes,
                is_private_mac, is_virtual, is_online, first_seen, last_seen, sw_uplink, sw_driver, sw_user, sw_info, COALESCE(LENGTH(sw_pass), 0) > 0 AS has_sw_pass, COALESCE(LENGTH(sw_pass) > 0 AND sw_pass <> CHAR(45 USING utf8mb4), 0) AS has_real_pass
           FROM devices ORDER BY ipn IS NULL, ipn, name'
    )->fetchAll();
    $ports = switchPorts();
    $wifi = wifiByMac();
    $byMac = [];
    foreach ($rows as $r) {
        if ($r['mac']) {
            $byMac[$r['mac']] = $r;
        }
    }
    $clientsOf = [];
    foreach ($wifi as $mac => $w) {
        $dev = $byMac[$mac] ?? null;
        $named = $dev && ($dev['name'] || $dev['hostname']);
        $clientsOf[$w['apId']][] = ['mac' => $mac, 'id' => $dev ? (int) $dev['id'] : null,
                                    'name' => $named ? displayName($dev) : ($w['host'] ?: ($dev ? displayName($dev) : $mac)),
                                    'location' => $dev['location'] ?? null] + $w;
    }
    foreach ($clientsOf as &$list) {
        usort($list, fn($a, $b) => ($b['signal'] ?? -999) <=> ($a['signal'] ?? -999));
    }
    unset($list);
    // Welches Gerät steckt an welchem Port? Aus „Hängt an“ + „Port“ der Geräte
    $onPort = [];
    foreach ($rows as $r) {
        if ($r['parent_id'] !== null && preg_match('/^\d+$/', (string) $r['port'])) {
            $onPort[(int) $r['parent_id']][(int) $r['port']][] = displayName($r);
        }
    }
    $parents = [];
    foreach ($rows as $r) {
        if (in_array($r['device_type'], INFRA_TYPES, true)) {
            $parents[] = ['id' => (int) $r['id'], 'label' => displayName($r) . ' (' . ($r['ip'] ?? 'ohne IP') . ')'];
        }
    }
    $locations = array_values(array_unique(array_filter(array_map(fn($r) => $r['location'], $rows))));
    natcasesort($locations);
    $wanBlocked = json_decode((string) settings()['wan_blocked'], true) ?: [];
    return [
        'dismissed' => json_decode((string) settings()['sug_dismissed'], true) ?: [],
        'quickPorts' => array_map(fn($x) => $x[0] . ':' . $x[1], quickList()),
        'protectedPorts' => (function () { require_once NETMON_DIR . '/collector/switch_drivers.php'; return (object) switch_protected_ports(db()); })(),
        'types'     => DEVICE_TYPES,
        'parents'   => $parents,
        'locations' => array_values($locations),
        'devices' => array_map(fn($r) => [
            'id'        => (int) $r['id'],
            'wanBlocked'=> isset($wanBlocked[(int) $r['id']]),
            'mac'       => $r['mac'],
            'ip'        => $r['ip'],
            'ipn'       => (int) $r['ipn'],
            'hostname'  => $r['hostname'],
            'vendor'    => $r['vendor'],
            'name'      => $r['name'],
            'location'  => $r['location'],
            'type'      => $r['device_type'],
            'parentId'  => $r['parent_id'] !== null ? (int) $r['parent_id'] : null,
            'port'      => $r['port'],
            'notes'     => $r['notes'],
            'private'   => (bool) $r['is_private_mac'],
            'virtual'   => (bool) $r['is_virtual'],
            'swPass'    => (bool) $r['has_sw_pass'],
            'swRealPass'=> (bool) $r['has_real_pass'],
            'wifi'      => $r['mac'] ? ($wifi[$r['mac']] ?? null) : null,
            'wifiClients' => $clientsOf[(int) $r['id']] ?? null,
            'uplink'    => $r['sw_uplink'] !== null ? (int) $r['sw_uplink'] : null,
            'driver'    => $r['sw_driver'],
            'swUser'    => $r['sw_user'],
            'swInfo'    => $r['sw_info'] ? json_decode($r['sw_info'], true) : null,
            'ports'     => $ports[(int) $r['id']] ?? null,
            'onPort'    => $onPort[(int) $r['id']] ?? (object) [],
            'online'    => (bool) $r['is_online'],
            'firstSeen' => $r['first_seen'],
            'lastSeen'  => $r['last_seen'],
        ], $rows),
    ];
}

function saveDevice(array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    if ($id <= 0) {
        throw new InvalidArgumentException('Gerät fehlt');
    }
    $clean = fn($v, int $max) => ($v = trim((string) ($v ?? ''))) === '' ? null : mb_substr($v, 0, $max);

    $type = $in['type'] ?? null;
    if ($type === '' || $type === null) {
        $type = null;
    } elseif (!in_array($type, DEVICE_TYPES, true)) {
        throw new InvalidArgumentException('Ungültiger Gerätetyp');
    }

    $parent = $in['parentId'] ?? null;
    $parent = ($parent === '' || $parent === null) ? null : (int) $parent;
    if ($parent === $id) {
        throw new InvalidArgumentException('Ein Gerät kann nicht an sich selbst hängen');
    }

    // Switch-Zugang: leeres Feld = unverändert, „-“ = löschen
    if (array_key_exists('swUplink', $in)) {
        $u = trim((string) $in['swUplink']);
        if ($u !== '' && (!ctype_digit($u) || (int) $u < 1 || (int) $u > 52)) {
            throw new InvalidArgumentException('Uplink-Port: Zahl von 1 bis 52');
        }
        db()->prepare('UPDATE devices SET sw_uplink = ? WHERE id = ?')->execute([$u === '' ? null : (int) $u, $id]);
    }
    if (array_key_exists('swDriver', $in) && $in['swDriver'] !== 'auto') {
        db()->prepare('UPDATE devices SET sw_driver = ? WHERE id = ?')->execute([$in['swDriver'] === '' ? null : mb_substr((string) $in['swDriver'], 0, 32), $id]);
    }
    if (array_key_exists('swUser', $in)) {
        db()->prepare('UPDATE devices SET sw_user = ? WHERE id = ?')->execute([$clean($in['swUser'], 32), $id]);
    }
    $pw = (string) ($in['swPass'] ?? '');
    if ($pw === '-') {
        db()->prepare('UPDATE devices SET sw_pass = NULL, sw_info = NULL WHERE id = ?')->execute([$id]);
        db()->prepare('DELETE FROM switch_ports WHERE device_id = ?')->execute([$id]);
    } elseif ($pw !== '') {
        db()->prepare('UPDATE devices SET sw_pass = ? WHERE id = ?')->execute([mb_substr($pw, 0, 64), $id]);
    }

    $st = db()->prepare('UPDATE devices SET name = ?, location = ?, device_type = ?, parent_id = ?, port = ?, notes = ? WHERE id = ?');
    $st->execute([$clean($in['name'] ?? null, 64), $clean($in['location'] ?? null, 64), $type, $parent, $clean($in['port'] ?? null, 16), $clean($in['notes'] ?? null, 2000), $id]);
    return ['ok' => true];
}

// Gerät ohne IP von Hand anlegen (unmanaged Switch, geplanter AP, Netzwerkdose …)
function createDevice(array $in): array
{
    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('Bitte einen Namen angeben');
    }
    $db = db();
    $db->prepare("INSERT INTO devices (mac, ip, name, is_virtual, is_online, first_seen, last_seen) VALUES (NULL, NULL, ?, 1, 0, NOW(), NOW())")
       ->execute([mb_substr($name, 0, 64)]);
    $id = (int) $db->lastInsertId();
    saveDevice(['id' => $id] + $in);
    return ['ok' => true, 'id' => $id];
}

// Positionen der Raumkarten (Grundriss), für alle Benutzer gleich
function saveRoomLayout(array $in): array
{
    $layout = [];
    foreach (($in['layout'] ?? []) as $room => $pos) {
        $room = mb_substr(trim((string) $room), 0, 64);
        if ($room === '' || !is_array($pos) || count($layout) >= 200) {
            continue;
        }
        $layout[$room] = [max(0, min(6000, (int) ($pos[0] ?? 0))), max(0, min(6000, (int) ($pos[1] ?? 0)))];
    }
    netmon_set(db(), 'room_layout', $layout ? json_encode($layout, JSON_UNESCAPED_UNICODE) : '');
    return ['ok' => true];
}

// Positionen in der Ansicht „Kabel“ (Router/Switches frei angeordnet), für alle Benutzer gleich
function saveRackLayout(array $in): array
{
    $layout = [];
    foreach (($in['layout'] ?? []) as $id => $pos) {
        if (!ctype_digit((string) $id) || !is_array($pos) || count($layout) >= 200) {
            continue;
        }
        $layout[(string) (int) $id] = [max(0, min(8000, (int) ($pos[0] ?? 0))), max(0, min(8000, (int) ($pos[1] ?? 0)))];
    }
    netmon_set(db(), 'rack_layout', $layout ? json_encode($layout) : '');
    return ['ok' => true];
}

// Verbindungsvorschlag übernehmen: Kind hängt an Elternteil (Port), optional mit Uplink-Port des Kindes
function connectDevices(array $in): array
{
    $child = (int) ($in['child'] ?? 0);
    $parent = (int) ($in['parent'] ?? 0);
    $port = trim((string) ($in['port'] ?? ''));
    $uplink = trim((string) ($in['uplink'] ?? ''));
    if ($child <= 0 || $parent <= 0 || $child === $parent) {
        throw new InvalidArgumentException('Ungültige Geräte');
    }
    foreach ([$port, $uplink] as $p) {
        if ($p !== '' && (!ctype_digit($p) || (int) $p < 1 || (int) $p > 52)) {
            throw new InvalidArgumentException('Ungültiger Port');
        }
    }
    // Hängt das neue Elternteil bisher (auch über Umwege) unter dem Kind, wäre das eine Schleife. Die neue Angabe gilt:
    // den Zweig, über den das Elternteil unter dem Kind hängt, an die bisherige Stelle des Kindes umhängen
    // (typisch: der Router war versehentlich unter einen Switch gehängt worden).
    $st = db()->prepare('SELECT parent_id FROM devices WHERE id = ?');
    $moved = null;
    for ($p = $parent, $prev = null, $n = 0; $p && $n < 50; $n++) {
        if ($p === $child) {
            $st->execute([$child]);
            $up = $st->fetchColumn() ?: null;
            db()->prepare('UPDATE devices SET parent_id = ?, port = NULL WHERE id = ?')->execute([$up, $prev]);
            $moved = $prev;
            break;
        }
        $st->execute([$p]);
        [$prev, $p] = [$p, (int) $st->fetchColumn()];
    }
    db()->prepare('UPDATE devices SET parent_id = ?, port = ? WHERE id = ?')->execute([$parent, $port === '' ? null : $port, $child]);
    if ($uplink !== '') {
        db()->prepare('UPDATE devices SET sw_uplink = ? WHERE id = ?')->execute([(int) $uplink, $child]);
    }
    return ['ok' => true, 'moved' => $moved];
}

// Vorschlag ignorieren (oder wieder zulassen); Schlüssel enthält die Beschreibung, eine Änderung macht ihn neu
function dismissSuggestion(array $in): array
{
    $key = (string) ($in['key'] ?? '');
    if (!preg_match('/^\d+:\d+:[\p{L}\p{N}]{1,64}:\d+$/u', $key)) {
        throw new InvalidArgumentException('Ungültiger Vorschlag');
    }
    $list = json_decode((string) settings(true)['sug_dismissed'], true) ?: [];
    $list = array_values(array_diff($list, [$key]));
    if (empty($in['undo'])) {
        $list[] = $key;
    }
    $list = array_slice($list, -300);
    netmon_set(db(), 'sug_dismissed', json_encode($list, JSON_UNESCAPED_UNICODE));
    return ['ok' => true, 'dismissed' => $list];
}

function switchDriverList(): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    return switch_driver_list();
}

// Switch sofort abfragen (Knopf „Ports abfragen“); mit neuem Passwort wird es erst nach Erfolg gespeichert
function switchDevice(int $id): array
{
    $st = db()->prepare('SELECT id, INET_NTOA(ip) AS ip, sw_pass, sw_user, sw_driver, sw_uplink FROM devices WHERE id = ? AND ip IS NOT NULL AND is_virtual = 0');
    $st->execute([$id]);
    $dev = $st->fetch();
    if (!$dev) {
        throw new InvalidArgumentException('Gerät ohne IP kann nicht abgefragt werden');
    }
    return $dev;
}

// „Verbinden & abfragen“: Treiber wählen oder erkennen, anmelden, Ports + Info lesen; Zugang erst nach Erfolg speichern
function switchPoll(array $in): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $dev = switchDevice((int) ($in['id'] ?? 0));
    $pass = (string) ($in['swPass'] ?? '');
    $driver = (string) ($in['swDriver'] ?? '');
    if ($driver === '' || $driver === 'auto') {
        $driver = switch_detect($dev['ip']);
        if ($driver === null) {
            throw new InvalidArgumentException('Für dieses Gerät gibt es noch keinen passenden Treiber. Mit „Analyse-Paket“ kannst du die Seiten für einen neuen Treiber einsammeln.');
        }
    } elseif (!isset(SWITCH_DRIVERS[$driver])) {
        throw new InvalidArgumentException('Unbekannter Treiber');
    } elseif (!(switch_driver_class($driver))::detect($dev['ip']) && ($found = switch_detect($dev['ip'])) !== null) {
        $driver = $found;   // gewählter Treiber passt nicht zum Gerät, ein anderer schon (z. B. neue Netgear-Oberfläche)
    }
    $dev['sw_driver'] = $driver;
    if ($pass === '' && !$dev['sw_pass']) {
        if ((switch_driver_class($driver))::NEEDS_PASS) {
            throw new InvalidArgumentException('Bitte das Passwort der Weboberfläche eintragen');
        }
        $pass = '-';   // Gerät ohne Anmeldung (Speedport): Platzhalter, damit es regelmäßig abgefragt wird
    }
    $user = trim((string) ($in['swUser'] ?? ''));
    if ($user !== '') {
        $dev['sw_user'] = mb_substr($user, 0, 32);
    }
    try {
        $ports = switch_poll(db(), $dev, $pass !== '' ? $pass : null, true);
    } catch (SwitchParseError $e) {
        // Anmeldung hat geklappt, nur der Seitenaufbau ist unbekannt: Zugang trotzdem merken, damit das Analyse-Paket alle Seiten holen kann
        db()->prepare('UPDATE devices SET sw_driver = ?, sw_pass = COALESCE(?, sw_pass), sw_user = COALESCE(?, sw_user) WHERE id = ?')
           ->execute([$driver, $pass !== '' ? mb_substr($pass, 0, 64) : null, $user !== '' ? $dev['sw_user'] : null, $dev['id']]);
        throw new InvalidArgumentException($e->getMessage() . ' – Zugang ist gespeichert, das Analyse-Paket enthält jetzt alle Seiten.');
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
    db()->prepare('UPDATE devices SET sw_driver = ?, sw_pass = COALESCE(?, sw_pass), sw_user = COALESCE(?, sw_user) WHERE id = ?')
       ->execute([$driver, $pass !== '' ? mb_substr($pass, 0, 64) : null, $user !== '' ? $dev['sw_user'] : null, $dev['id']]);
    $st = db()->prepare('SELECT COUNT(*) FROM wifi_clients WHERE ap_id = ?');
    $st->execute([$dev['id']]);
    $n = (int) $st->fetchColumn();
    $clients = $driver === 'tplink_archer' || (!$ports && $n) ? $n : null;
    return ['ok' => true, 'driver' => $driver, 'ports' => count($ports), 'up' => count(array_filter($ports, fn($p) => $p['link'])), 'clients' => $clients];
}

// Port sperren / freigeben (Gerät daran ist vom Netz getrennt; Uplink nie)
function switchPortSet(array $in): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $dev = switchDevice((int) ($in['id'] ?? 0));
    $port = (int) ($in['port'] ?? 0);
    $on = !empty($in['on']);
    if ($port < 1 || $port > 52) {
        throw new InvalidArgumentException('Ungültiger Port');
    }
    if (!$on && $dev['sw_uplink'] !== null && (int) $dev['sw_uplink'] === $port) {
        throw new InvalidArgumentException('Der Uplink-Port wird nicht abgeschaltet – sonst wäre der Switch nicht mehr erreichbar');
    }
    if (!$dev['sw_pass'] || !$dev['sw_driver']) {
        throw new InvalidArgumentException('Erst Treiber und Passwort einrichten');
    }
    if (!switch_can_portoff(switch_driver_class($dev['sw_driver']))) {
        throw new InvalidArgumentException('Dieser Switch kann Ports nicht abschalten');
    }
    try {
        switch_port_enable(db(), $dev, $port, $on);
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
    return ['ok' => true];
}

// Schnellzugriff (Handy): angeheftete Ports mit Zustand, Status in Kurzform, letzte Ereignisse
function quickList(): array
{
    $l = json_decode((string) settings()['quick_ports'], true);
    return is_array($l) ? array_values(array_filter($l, fn($x) => is_array($x) && count($x) === 2)) : [];
}

function quick(): array
{
    $db = db();
    $devs = [];
    foreach ($db->query('SELECT id, INET_NTOA(ip) AS ip, name, hostname, mac, vendor, device_type, parent_id, port, is_online, location,
                                sw_driver, COALESCE(LENGTH(sw_pass), 0) > 0 AS has_pass, is_virtual
                           FROM devices') as $d) {
        $devs[(int) $d['id']] = $d;
    }
    $ports = switchPorts();
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $guard = switch_protected_ports($db);

    // Wer hängt woran: Kabel (parent_id) und WLAN (Client-Liste des Access Points)
    $kids = [];
    foreach ($devs as $d) {
        if ($d['parent_id'] !== null) {
            $kids[(int) $d['parent_id']][] = (int) $d['id'];
        }
    }
    $byMac = [];
    foreach ($devs as $d) {
        if ($d['mac']) {
            $byMac[strtoupper($d['mac'])] = (int) $d['id'];
        }
    }
    $wifiOf = [];   // AP-ID => Geräte-IDs im WLAN
    $apOf = [];     // Geräte-ID => AP-ID
    foreach (wifiByMac() as $mac => $w) {
        $id = $byMac[strtoupper($mac)] ?? null;
        if ($id !== null && isset($devs[$w['apId']]) && !isset($kids[$id]) && $devs[$id]['parent_id'] === null) {
            $wifiOf[$w['apId']][] = $id;
            $apOf[$id] = $w['apId'];
        }
    }
    $below = function (array $start) use ($kids, $wifiOf): array {
        $seen = [];
        $stack = $start;
        while ($stack) {
            $x = array_pop($stack);
            if (isset($seen[$x])) {
                continue;
            }
            $seen[$x] = true;
            array_push($stack, ...($kids[$x] ?? []), ...($wifiOf[$x] ?? []));
        }
        return array_keys($seen);
    };

    // Welches Gerät benutzt gerade netmon? (nur im Heimnetz erkennbar)
    $me = null;
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    foreach ($devs as $d) {
        if ($ip !== '' && $d['ip'] === $ip && !in_array($ip, switch_own_ips_safe(), true)) {
            $me = (int) $d['id'];
            break;
        }
    }
    $via = null;
    if ($me !== null) {
        $d = $devs[$me];
        if (isset($apOf[$me])) {
            $via = 'WLAN von ' . displayName($devs[$apOf[$me]]);
        } elseif ($d['parent_id'] !== null && isset($devs[(int) $d['parent_id']])) {
            $via = 'Kabel an ' . displayName($devs[(int) $d['parent_id']]) . ($d['port'] !== null && $d['port'] !== '' ? ' (Anschluss ' . $d['port'] . ')' : '');
        }
    }
    $where = $me !== null ? ['device' => displayName($devs[$me]), 'via' => $via]
        : ['device' => null, 'via' => null, 'remote' => !preg_match('/^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.|127\.)/', $ip)];

    $ageOf = [];   // Sekunden seit der letzten Abfrage je Port (in der Datenbank gerechnet – PHP und MariaDB können verschiedene Zeitzonen haben)
    foreach ($db->query('SELECT device_id, port, TIMESTAMPDIFF(SECOND, updated, NOW()) AS age FROM switch_ports') as $r) {
        $ageOf[$r['device_id'] . ':' . $r['port']] = (int) $r['age'];
    }
    $out = [];
    foreach (quickList() as [$id, $p]) {
        $sw = $devs[(int) $id] ?? null;
        if (!$sw) {
            continue;
        }
        $pi = null;
        foreach ($ports[(int) $id] ?? [] as $x) {
            if ($x['p'] === (int) $p) {
                $pi = $x;
            }
        }
        $direct = [];
        $who = [];
        foreach ($devs as $d) {
            if ((int) $d['parent_id'] === (int) $id && (string) $d['port'] === (string) $p) {
                $who[] = displayName($d);
                $direct[] = (int) $d['id'];
            }
        }
        $aff = [];
        foreach ($below($direct) as $x) {
            if (!$devs[$x]['is_virtual']) {
                $aff[] = ['name' => displayName($devs[$x]), 'online' => (bool) $devs[$x]['is_online'], 'me' => $x === $me];
            }
        }
        usort($aff, fn($a, $b) => [$b['me'], $b['online'], $a['name']] <=> [$a['me'], $a['online'], $b['name']]);
        // Geht das Schalten überhaupt? Gründe in Alltagssprache
        $why = null;
        if (!$sw['has_pass'] || !$sw['sw_driver']) {
            $why = 'Der Switch „' . displayName($sw) . '“ ist in netmon noch nicht eingerichtet (Passwort fehlt).';
        } else {
            try {
                if (!switch_can_portoff(switch_driver_class($sw['sw_driver']))) {
                    $why = 'Der Switch „' . displayName($sw) . '“ kann Anschlüsse nicht abschalten.';
                }
            } catch (RuntimeException $e) {
                $why = 'Unbekannter Switch-Typ.';
            }
        }
        $stale = $pi === null || ($ageOf[$id . ':' . $p] ?? 0) > 600;
        $out[] = ['id' => (int) $id, 'p' => (int) $p, 'switch' => displayName($sw), 'location' => $sw['location'],
                  'label' => ($pi['desc'] ?? '') !== '' ? $pi['desc'] : ($who ? implode(', ', $who) : 'Anschluss ' . $p),
                  'desc' => $pi['desc'] ?? null, 'who' => $who, 'link' => $pi['link'] ?? false, 'off' => $pi['off'] ?? false,
                  'speed' => $pi['speed'] ?? null, 'updated' => $pi['updated'] ?? null, 'guard' => $guard[$id . ':' . $p] ?? null,
                  'affected' => $aff, 'onlineCount' => count(array_filter($aff, fn($a) => $a['online'])),
                  'self' => in_array(true, array_column($aff, 'me'), true), 'cannot' => $why, 'stale' => $stale];
    }
    // Router und Access Points mit schaltbaren Funktionen (Speedport, TP-Link Archer …): WLAN, Gäste-WLAN, neu verbinden
    $routers = [];
    foreach ($db->query("SELECT id, sw_driver, sw_pass, sw_info FROM devices WHERE sw_driver IS NOT NULL AND sw_pass IS NOT NULL AND sw_pass <> ''") as $r) {
        try {
            $acts = (switch_driver_class($r['sw_driver']))::ACTIONS;
        } catch (Throwable $e) {
            continue;
        }
        if (!$acts) {
            continue;
        }
        $rid = (int) $r['id'];
        $m = [];
        $st = $db->prepare("SELECT k, v FROM dev_metrics WHERE device_id = ? AND k IN ('wlan_on', 'guest_on') AND ts > NOW() - INTERVAL 15 MINUTE ORDER BY ts");
        $st->execute([$rid]);
        foreach ($st as $x) {
            $m[$x['k']] = (int) $x['v'];   // der jüngste Wert gewinnt
        }
        $info = json_decode((string) $r['sw_info'], true) ?: [];
        // betroffen beim WLAN-Ausschalten: alle WLAN-Geräte – und alles, was dahinter hängt (z. B. Repeater mit seinen Geräten)
        $wl = [];
        foreach (array_diff($below($wifiOf[$rid] ?? []), [$rid]) as $x) {
            if (!$devs[$x]['is_virtual']) {
                $wl[] = ['name' => displayName($devs[$x]), 'online' => (bool) $devs[$x]['is_online'], 'me' => $x === $me];
            }
        }
        usort($wl, fn($a, $b) => [$b['me'], $b['online'], $a['name']] <=> [$a['me'], $a['online'], $b['name']]);
        $routers[] = ['id' => $rid, 'name' => displayName($devs[$rid]), 'model' => $info['model'] ?? null, 'type' => $devs[$rid]['device_type'],
                      'location' => $devs[$rid]['location'],
                      'canAct' => !in_array($r['sw_pass'], ['', '-'], true), 'actions' => array_keys($acts),
                      'wlan' => $m['wlan_on'] ?? null, 'guest' => $m['guest_on'] ?? null,
                      'ssid' => $info['wlan']['ssid'] ?? null, 'guestSsid' => $info['wlan']['guestSsid'] ?? null,
                      'wifiAffected' => $wl, 'self' => in_array(true, array_column($wl, 'me'), true)];
    }

    $ledDevs = 0;
    foreach ($db->query("SELECT sw_driver FROM devices WHERE sw_pass IS NOT NULL AND sw_pass <> '' AND sw_driver IS NOT NULL") as $r) {
        try {
            $ledDevs += switch_can_leds(switch_driver_class($r['sw_driver'])) ? 1 : 0;
        } catch (RuntimeException $e) {
        }
    }
    $s = settings();
    $ev = $db->query("SELECT e.device_id, e.event, e.info, e.created_at, COALESCE(d.name, d.hostname, INET_NTOA(d.ip)) AS label, d.device_type
                        FROM device_events e LEFT JOIN devices d ON d.id = e.device_id ORDER BY e.created_at DESC, e.id DESC LIMIT 60")->fetchAll();
    // Für die einfache Ansicht: nur Sperren/Freigeben und Ausfälle von Router, Switches, Access Points – in Alltagssprache
    $labelOf = [];
    foreach ($out as $q) {
        $labelOf[$q['id'] . ':' . $q['p']] = $q['label'];
    }
    $simple = [];
    foreach ($ev as $e) {
        if ($e['event'] === 'port' && preg_match('/^Port (\d+) (gesperrt|freigegeben)$/', (string) $e['info'], $m)) {
            $what = $labelOf[$e['device_id'] . ':' . $m[1]] ?? ($e['label'] . ', Anschluss ' . $m[1]);
            $simple[] = ['t' => $e['created_at'], 'text' => "„{$what}“ {$m[2]}", 'kind' => $m[2] === 'gesperrt' ? 'off' : 'on'];
        } elseif ($e['event'] === 'port' && in_array($e['device_type'], ['router', 'ap'], true) && !str_starts_with((string) $e['info'], 'Port ')) {
            $simple[] = ['t' => $e['created_at'], 'text' => $e['label'] . ': ' . $e['info'], 'kind' => preg_match('/aus|neu/', (string) $e['info']) ? 'off' : 'on'];
        } elseif (in_array($e['event'], ['offline', 'online'], true) && in_array($e['device_type'], ['router', 'switch', 'ap'], true)) {
            $simple[] = ['t' => $e['created_at'], 'text' => $e['label'] . ($e['event'] === 'offline' ? ' ist ausgefallen' : ' läuft wieder'),
                         'kind' => $e['event'] === 'offline' ? 'bad' : 'on'];
        }
        if (count($simple) >= 6) {
            break;
        }
    }
    return ['ports' => $out, 'routers' => $routers, 'status' => status(), 'internet' => internetState(), 'where' => $where,
            'leds' => ['count' => $ledDevs, 'off' => $s['led_off'], 'on' => $s['led_on']],
            'events' => array_slice($ev, 0, 6), 'simpleEvents' => $simple,
            'admin' => is_admin(), 'canSwitch' => can_switch(), 'user' => current_user()['username']];
}

function switch_own_ips_safe(): array
{
    return function_exists('netmon_own_ips') ? netmon_own_ips() : [];
}

// Ampel für die einfache Ansicht: läuft das Internet?
function internetState(): array
{
    $db = db();
    $s = settings();
    $dsl = null;
    try {
        $r = $db->query("SELECT m.v, m.ts, COALESCE(d.name, d.hostname) AS router FROM dev_metrics m JOIN devices d ON d.id = m.device_id
                          WHERE m.k = 'dsl_ok' AND m.ts > NOW() - INTERVAL 15 MINUTE ORDER BY m.ts DESC LIMIT 1")->fetch();
        if ($r) {
            $dsl = (int) $r['v'];
        }
    } catch (PDOException $e) {
    }
    // Ookla-Sperre („Limit reached“) sagt nichts über die Leitung -> solche Fehlversuche überspringen
    $sp = $db->query("SELECT created_at, download_mbps, upload_mbps, ping_ms, error, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age
                        FROM speedtests WHERE error IS NULL OR error NOT LIKE '%Limit reached%'
                        ORDER BY created_at DESC, id DESC LIMIT 1")->fetch() ?: null;
    $fresh = $sp && (int) $sp['age'] <= max(30, 3 * (int) $s['speedtest_interval']);
    if ($dsl === 0) {
        return ['state' => 'bad', 'text' => 'Internet gestört', 'detail' => 'Der Router meldet: keine DSL-Verbindung.'];
    }
    if ($fresh && $sp['error']) {
        return ['state' => 'warn', 'text' => 'Internet gestört?', 'detail' => 'Der letzte Geschwindigkeitstest um ' . substr($sp['created_at'], 11, 5) . ' ist fehlgeschlagen.'];
    }
    if ($fresh) {
        $slow = (float) $sp['download_mbps'] < 5;
        return ['state' => $slow ? 'warn' : 'ok', 'text' => $slow ? 'Internet langsam' : 'Internet läuft',
                'detail' => sprintf('%s Mbit/s runter · %s Mbit/s hoch · gemessen %s Uhr', round((float) $sp['download_mbps']),
                                    round((float) $sp['upload_mbps']), substr($sp['created_at'], 11, 5))];
    }
    if ($dsl === 1) {
        return ['state' => 'ok', 'text' => 'Internet läuft', 'detail' => 'Der Router ist mit dem Internet verbunden.'];
    }
    return ['state' => 'unknown', 'text' => 'Internet: keine aktuelle Messung', 'detail' => 'Es gibt keinen aktuellen Geschwindigkeitstest.'];
}

// Port an den Schnellzugriff heften / lösen
function quickPin(array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    $p = (int) ($in['port'] ?? 0);
    $list = array_values(array_filter(quickList(), fn($x) => !((int) $x[0] === $id && (int) $x[1] === $p)));
    if (!empty($in['pin']) && $id > 0 && $p > 0) {
        $list[] = [$id, $p];
    }
    netmon_set(db(), 'quick_ports', json_encode(array_slice($list, 0, 20)));
    return ['ok' => true, 'pinned' => array_map(fn($x) => $x[0] . ':' . $x[1], $list)];
}

// Router schalten: WLAN, Gäste-WLAN, neu verbinden (Familie und Admin), neu starten (nur Admin)
function routerAction(array $in): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $dev = switchDevice((int) ($in['id'] ?? 0));
    $key = (string) ($in['act'] ?? '');
    if (!$dev['sw_driver']) {
        throw new InvalidArgumentException('Erst den Treiber einrichten');
    }
    $acts = (switch_driver_class($dev['sw_driver']))::ACTIONS;
    if (!isset($acts[$key])) {
        throw new InvalidArgumentException('Das kann dieses Gerät nicht');
    }
    if ($key === 'reboot' && !is_admin()) {
        throw new HttpError('Neu starten darf nur der Admin', 403);
    }
    if (in_array((string) $dev['sw_pass'], ['', '-'], true)) {
        throw new InvalidArgumentException('Zum Schalten braucht netmon das Gerätepasswort des Routers – Gerät öffnen → Einstellungen → Passwort');
    }
    try {
        return ['ok' => true, 'msg' => switch_router_action(db(), $dev, $key)];
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
}

// Internet sperren über den Router (FritzBox-Kindersicherung): welcher Router kann das, und mit Passwort?
function wanRouter(): ?array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $st = db()->query("SELECT id, INET_NTOA(ip) AS ip, COALESCE(name, hostname, INET_NTOA(ip)) AS label, sw_pass, sw_user, sw_driver
                         FROM devices WHERE device_type = 'router' AND sw_driver IS NOT NULL AND ip IS NOT NULL AND is_virtual = 0
                          AND sw_pass IS NOT NULL AND sw_pass NOT IN ('', '-') ORDER BY ip");
    foreach ($st as $r) {
        if ((switch_driver_class($r['sw_driver']))::WAN_BLOCK) {
            return $r;
        }
    }
    return null;
}

function wanTarget(int $id): array
{
    $st = db()->prepare("SELECT id, INET_NTOA(ip) AS ip, device_type, COALESCE(name, hostname, INET_NTOA(ip)) AS label FROM devices WHERE id = ? AND is_virtual = 0");
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d || !$d['ip']) {
        throw new InvalidArgumentException('Gerät ohne IP');
    }
    return $d;
}

function wanGet(int $id): array
{
    $d = wanTarget($id);
    $r = wanRouter();
    if (!$r || $d['device_type'] === 'router' || (int) $r['id'] === (int) $d['id']) {
        return ['supported' => false];
    }
    $own = in_array($d['ip'], netmon_own_ips(), true);
    try {
        $a = switch_locked(db(), (int) $r['id'], 15, fn() => switch_open($r)->session(fn(SwitchDriver $x) => $x->wanAccess($d['ip'])));
        return ['supported' => true, 'router' => $r['label'], 'blocked' => $a['blocked'], 'access' => $a['access'],
                'self' => $own, 'you' => $d['ip'] === client_ip()];
    } catch (RuntimeException $e) {
        return ['supported' => true, 'router' => $r['label'], 'error' => $e->getMessage()];
    }
}

function wanSet(array $in): array
{
    $d = wanTarget((int) ($in['id'] ?? 0));
    $r = wanRouter();
    if (!$r) {
        throw new InvalidArgumentException('Kein Router eingerichtet, der Geräte vom Internet sperren kann (FritzBox mit Benutzer und Passwort)');
    }
    $block = !empty($in['block']);
    try {
        switch_locked(db(), (int) $r['id'], 15, fn() => switch_open($r)->session(fn(SwitchDriver $x) => $x->setWanBlocked($d['ip'], $block)));
        $a = switch_open($r)->session(fn(SwitchDriver $x) => $x->wanAccess($d['ip']));
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
    if ($a['blocked'] !== $block) {
        throw new InvalidArgumentException('Die FritzBox hat die Änderung nicht übernommen – bitte nochmal versuchen');
    }
    $msg = ($block ? 'Internet gesperrt' : 'Internet freigegeben') . ' (über ' . $r['label'] . ')';
    db()->prepare("INSERT INTO device_events (device_id, event, info, created_at) VALUES (?, 'port', ?, NOW())")
        ->execute([$d['id'], $msg]);
    $list = json_decode((string) settings()['wan_blocked'], true) ?: [];
    if ($block) {
        $list[$d['id']] = $d['ip'];
    } else {
        unset($list[$d['id']]);
    }
    netmon_set(db(), 'wan_blocked', json_encode((object) $list));
    return ['ok' => true, 'msg' => $msg, 'blocked' => $a['blocked'], 'access' => $a['access']];
}

// LEDs aller Switches, die das können, sofort an/aus
function ledsAll(array $in): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $on = !empty($in['on']);
    $ok = 0;
    $err = [];
    foreach (db()->query("SELECT id, INET_NTOA(ip) AS ip, COALESCE(name, hostname, INET_NTOA(ip)) AS label, sw_pass, sw_user, sw_driver
                            FROM devices WHERE sw_pass IS NOT NULL AND sw_pass <> '' AND ip IS NOT NULL AND is_virtual = 0") as $d) {
        try {
            if (!switch_can_leds(switch_driver_class($d['sw_driver'] ?: 'netgear_plus'))) {
                continue;
            }
            switch_leds(db(), $d, $on);
            $ok++;
        } catch (Throwable $e) {
            $err[] = $d['label'] . ': ' . $e->getMessage();
        }
    }
    return ['ok' => true, 'count' => $ok, 'errors' => $err];
}

// Kabeltest an einem Port (der Port ist dabei kurz ohne Link)
function switchCable(array $in): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $dev = switchDevice((int) ($in['id'] ?? 0));
    $port = (int) ($in['port'] ?? 0);
    if ($port < 1 || $port > 52) {
        throw new InvalidArgumentException('Ungültiger Port');
    }
    if ($dev['sw_uplink'] !== null && (int) $dev['sw_uplink'] === $port) {
        throw new InvalidArgumentException('Der Uplink-Port wird nicht getestet – sonst wäre der Switch kurz nicht erreichbar');
    }
    if (!$dev['sw_pass']) {
        throw new InvalidArgumentException('Erst den Zugang einrichten');
    }
    try {
        $r = switch_locked(db(), (int) $dev['id'], 20, fn() => switch_open($dev)->session(fn(SwitchDriver $d) => $d->cableTest($port)));
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
    db()->prepare('UPDATE switch_ports SET cable_result = ?, cable_dist = ?, cable_at = NOW() WHERE device_id = ? AND port = ?')
       ->execute([mb_substr($r['result'], 0, 48), $r['dist'] !== null ? mb_substr($r['dist'], 0, 16) : null, $dev['id'], $port]);
    return ['ok' => true] + $r;
}

// Verlauf aus der Minuten-Abfrage: Port-Verkehr (Switch) oder Status (Access Point), für längere Zeiträume gemittelt
function deviceHistory(int $id, string $range): array
{
    [$sec, $step] = match ($range) {
        '24h'   => [86400, 300],
        '7d'    => [7 * 86400, 1800],
        default => [3600, 60],
    };
    $from = date('Y-m-d H:i:s', time() - $sec);
    $b = "FLOOR(UNIX_TIMESTAMP(ts) / $step) * $step";
    $st = db()->prepare("SELECT port, $b AS t, ROUND(AVG(rx_bps)) AS rx, ROUND(AVG(tx_bps)) AS tx
                           FROM port_history WHERE device_id = ? AND ts >= ? GROUP BY port, t ORDER BY port, t");
    $st->execute([$id, $from]);
    $ports = [];
    foreach ($st as $r) {
        $ports[(int) $r['port']][] = [(int) $r['t'], num($r['rx']), num($r['tx'])];
    }
    $st = db()->prepare("SELECT $b AS t, ROUND(AVG(cpu)) AS cpu, ROUND(AVG(mem)) AS mem, ROUND(AVG(clients), 1) AS clients,
                                ROUND(AVG(c24), 1) AS c24, ROUND(AVG(c5), 1) AS c5, ROUND(AVG(weak), 1) AS weak
                           FROM ap_history WHERE device_id = ? AND ts >= ? GROUP BY t ORDER BY t");
    $st->execute([$id, $from]);
    $ap = [];
    foreach ($st as $r) {
        $ap[] = [(int) $r['t'], num($r['cpu']), num($r['mem']), num($r['clients']), num($r['c24']), num($r['c5']), num($r['weak'])];
    }
    // Messwerte (Router): Zählerstände (…_total) als Höchstwert, sonst Mittelwert
    $st = db()->prepare("SELECT k, $b AS t, IF(k LIKE '%\\_total', MAX(v), AVG(v)) AS v
                           FROM dev_metrics WHERE device_id = ? AND ts >= ? GROUP BY k, t ORDER BY k, t");
    $st->execute([$id, $from]);
    $metrics = [];
    foreach ($st as $r) {
        $metrics[$r['k']][] = [(int) $r['t'], $r['v'] === null ? null : round((float) $r['v'], 2)];
    }
    return ['range' => $range, 'from' => time() - $sec, 'to' => time(), 'step' => $step, 'ports' => (object) $ports, 'ap' => $ap,
            'metrics' => (object) $metrics];
}

// Live-Ansicht: das Gerät jetzt abfragen (der Browser ruft das alle paar Sekunden auf, solange der Reiter offen ist)
function deviceLive(int $id): array
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $dev = switchDevice($id);
    if (!$dev['sw_pass']) {
        throw new InvalidArgumentException('Für dieses Gerät ist kein Zugang eingerichtet');
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();   // andere Anfragen der Seite nicht blockieren, während das Gerät antwortet
    }
    try {
        return switch_live(db(), $dev);
    } catch (RuntimeException $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
}

// Analyse-Paket: alle Seiten der Weboberfläche als Textdatei zum Herunterladen
function switchPages(int $id): void
{
    require_once NETMON_DIR . '/collector/switch_drivers.php';
    $dev = switchDevice($id);
    $note = '';
    try {
        $pages = $dev['sw_pass']
            ? switch_open($dev)->session(fn(SwitchDriver $d) => $d->pages())
            : switch_public_pages($dev['ip']);
    } catch (RuntimeException $e) {
        $note = 'Anmeldung nicht möglich (' . $e->getMessage() . ') – nur öffentliche Seiten';
        $pages = switch_public_pages($dev['ip']);
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="netmon-analyse-' . str_replace('.', '-', $dev['ip']) . '.txt"');
    echo "netmon Analyse-Paket · {$dev['ip']} · " . date('Y-m-d H:i') . ' · Treiber: ' . ($dev['sw_driver'] ?: 'keiner') . "\n";
    if ($note) {
        echo "$note\n";
    }
    foreach ($pages as $p => $html) {
        echo "\n\n===== $p (" . strlen($html) . " Bytes) =====\n", $html;
    }
}

function deleteDevice(array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    if ($id <= 0) {
        throw new InvalidArgumentException('Gerät fehlt');
    }
    $db = db();
    $db->beginTransaction();
    // Platten bleiben mit ihrem Verlauf als ausgemustert stehen („ohne Gerät“); taucht eine an einem anderen
    // Gerät wieder auf (gleiches Modell + Seriennummer), holt netmon sie dort mitsamt Verlauf zurück
    $st = $db->prepare('UPDATE smart_disks SET retired = 1 WHERE device_id = ?');
    $st->execute([$id]);
    $kept = $st->rowCount();
    $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$id]);
    $db->commit();
    deviceSettingsRemap($id, null);
    return ['ok' => true, 'disksKept' => $kept];
}

// Was hängt an einem Gerät? Für die Warnung vor dem Löschen und für „Übertragen auf …“
function deleteInfo(int $id): array
{
    $db = db();
    $st = $db->prepare('SELECT id, name, hostname, vendor, mac, INET_NTOA(ip) AS ip, device_type, location, notes, parent_id, sw_driver,
                               COALESCE(LENGTH(sw_pass), 0) > 0 AS sw_pass, smart_key IS NOT NULL AS agent, smart_ssh_user IS NOT NULL AS ssh
                          FROM devices WHERE id = ?');
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d) {
        throw new InvalidArgumentException('Gerät nicht gefunden');
    }
    $n = function (string $sql) use ($db, $id): int {
        $q = $db->prepare($sql);
        $q->execute([$id]);
        return (int) $q->fetchColumn();
    };
    $lose = [];
    if ($d['ssh']) {
        $lose[] = 'SSH-Abfrage der Platten (Benutzer, Passwort)';
    } elseif ($d['agent']) {
        $lose[] = 'Schlüssel des Platten-Agenten (müsste neu eingerichtet werden)';
    }
    if ($d['sw_pass'] || $d['sw_driver']) {
        $lose[] = 'Zugang zur Weboberfläche (Port-Abfrage)';
    }
    if ($c = $n('SELECT COUNT(DISTINCT mount) FROM smart_volume_days WHERE device_id = ?')) {
        $lose[] = "Belegungsverlauf von $c Dateisystem" . ($c === 1 ? '' : 'en');
    }
    if ($c = $n('SELECT COUNT(*) FROM device_events WHERE device_id = ?')) {
        $lose[] = "$c Ereignis" . ($c === 1 ? '' : 'se');
    }
    if ($c = $n('SELECT COUNT(*) FROM devices WHERE parent_id = ?')) {
        $lose[] = "Zuordnung von $c Gerät" . ($c === 1 ? '' : 'en') . ', die an diesem hängen';
    }
    $disks = $n('SELECT COUNT(*) FROM smart_disks WHERE device_id = ?');

    // Wohin übertragen? Vorschlag: gleicher Hersteller/Hostname, gleiche letzte IP, neuer als das alte Gerät
    $cands = [];
    foreach ($db->query('SELECT id, name, hostname, vendor, mac, INET_NTOA(ip) AS ip, is_online, first_seen,
                                smart_key IS NOT NULL OR smart_ssh_user IS NOT NULL AS has_smart
                           FROM devices WHERE is_virtual = 0 ORDER BY ip') as $r) {
        if ((int) $r['id'] === $id) {
            continue;
        }
        $score = ($r['ip'] && $r['ip'] === $d['ip'] ? 4 : 0)
               + ($r['hostname'] && $r['hostname'] === $d['hostname'] ? 3 : 0)
               + ($r['vendor'] && $r['vendor'] === $d['vendor'] ? 1 : 0)
               + ((int) $r['is_online'] ? 1 : 0);
        $cands[] = ['id' => (int) $r['id'], 'label' => displayName($r) . ' (' . ($r['ip'] ?: 'ohne IP') . ($r['mac'] ? ' · ' . $r['mac'] : '') . ')',
                    'online' => (bool) $r['is_online'], 'score' => $score, 'hasSmart' => (bool) $r['has_smart']];
    }
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score'] ?: strnatcmp($a['label'], $b['label']));
    return [
        'id' => (int) $d['id'], 'label' => displayName($d), 'ip' => $d['ip'], 'mac' => $d['mac'],
        'disks' => $disks, 'lose' => $lose,
        'suggest' => $cands && $cands[0]['score'] >= 4 ? $cands[0]['id'] : null,
        'candidates' => $cands,
    ];
}

// Alles von einem alten Geräteeintrag auf einen neuen übertragen (z. B. neue MAC nach Tausch der Netzwerkkarte
// oder anderem LAN-Anschluss) und den alten danach löschen. Beim neuen Eintrag bereits Gesetztes bleibt.
function transferDevice(array $in): array
{
    $from = (int) ($in['from'] ?? 0);
    $to = (int) ($in['to'] ?? 0);
    if ($from <= 0 || $to <= 0 || $from === $to) {
        throw new InvalidArgumentException('Bitte das Gerät wählen, auf das übertragen werden soll');
    }
    $db = db();
    $st = $db->prepare('SELECT * FROM devices WHERE id = ?');
    $st->execute([$from]);
    $old = $st->fetch();
    $st->execute([$to]);
    $new = $st->fetch();
    if (!$old || !$new) {
        throw new InvalidArgumentException('Gerät nicht gefunden');
    }
    $db->beginTransaction();
    try {
        // Eigenschaften: nur übernehmen, was beim neuen Eintrag noch leer ist
        $set = [];
        foreach (['name', 'location', 'device_type', 'port', 'notes'] as $c) {
            if (($new[$c] === null || $new[$c] === '') && $old[$c] !== null && $old[$c] !== '') {
                $set[$c] = $old[$c];
            }
        }
        if ($new['parent_id'] === null && $old['parent_id'] !== null && (int) $old['parent_id'] !== $to) {
            $set['parent_id'] = $old['parent_id'];
        }
        if ($new['sw_driver'] === null && $new['sw_pass'] === null && ($old['sw_driver'] !== null || $old['sw_pass'] !== null)) {
            foreach (['sw_driver', 'sw_user', 'sw_pass', 'sw_uplink', 'sw_info'] as $c) {
                $set[$c] = $old[$c];
            }
        }
        $smartMoved = false;
        if ($new['smart_key'] === null && $new['smart_ssh_user'] === null && ($old['smart_key'] !== null || $old['smart_ssh_user'] !== null)) {
            foreach (['smart_key', 'smart_push', 'smart_agent', 'smart_ssh_user', 'smart_ssh_pass', 'smart_ssh_port',
                      'smart_ssh_hostkey', 'smart_ssh_try', 'smart_ssh_err'] as $c) {
                $set[$c] = $old[$c];
            }
            // Schlüssel ist eindeutig: erst beim alten Eintrag freigeben
            $db->prepare('UPDATE devices SET smart_key = NULL WHERE id = ?')->execute([$from]);
            $smartMoved = true;
        }
        if ($set) {
            $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
            $db->prepare("UPDATE devices SET $cols WHERE id = ?")->execute([...array_values($set), $to]);
        }

        // Verweise und Verläufe umhängen (IGNORE: was der neue Eintrag schon für denselben Zeitpunkt hat, bleibt)
        $move = fn(string $sql) => $db->prepare($sql)->execute([$to, $from]);
        $move('UPDATE devices SET parent_id = ? WHERE parent_id = ?');
        $db->prepare('UPDATE devices SET parent_id = NULL WHERE id = ? AND parent_id = id')->execute([$to]);
        $move('UPDATE zones SET parent_device_id = ? WHERE parent_device_id = ?');
        $move('UPDATE smart_disks SET device_id = ? WHERE device_id = ?');
        $move('UPDATE IGNORE smart_volumes SET device_id = ? WHERE device_id = ?');
        $move('UPDATE IGNORE smart_volume_days SET device_id = ? WHERE device_id = ?');
        $move('UPDATE device_events SET device_id = ? WHERE device_id = ?');
        $move('UPDATE IGNORE dev_metrics SET device_id = ? WHERE device_id = ?');
        $move('UPDATE IGNORE port_history SET device_id = ? WHERE device_id = ?');
        $move('UPDATE IGNORE ap_history SET device_id = ? WHERE device_id = ?');
        $move('UPDATE IGNORE switch_ports SET device_id = ? WHERE device_id = ?');
        $move('UPDATE wifi_clients SET ap_id = ? WHERE ap_id = ?');
        $db->prepare('DELETE FROM devices WHERE id = ?')->execute([$from]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    deviceSettingsRemap($from, $to);
    $disks = $db->prepare('SELECT COUNT(*) FROM smart_disks WHERE device_id = ?');
    $disks->execute([$to]);
    return ['ok' => true, 'to' => $to, 'disks' => (int) $disks->fetchColumn(), 'smart' => $smartMoved];
}

// Einstellungen, die Geräte-IDs enthalten: auf das neue Gerät umschreiben ($to) oder entfernen ($to = null)
function deviceSettingsRemap(int $from, ?int $to): void
{
    $s = settings(true);
    $rack = json_decode((string) $s['rack_layout'], true);
    if (is_array($rack) && isset($rack[(string) $from])) {
        if ($to !== null && !isset($rack[(string) $to])) {
            $rack[(string) $to] = $rack[(string) $from];
        }
        unset($rack[(string) $from]);
        netmon_set(db(), 'rack_layout', $rack ? json_encode($rack) : '');
    }
    $wan = json_decode((string) $s['wan_blocked'], true);
    if (is_array($wan) && isset($wan[$from])) {
        if ($to !== null) {
            $wan[$to] = $wan[$from];
        }
        unset($wan[$from]);
        netmon_set(db(), 'wan_blocked', json_encode((object) $wan));
    }
    $quick = json_decode((string) $s['quick_ports'], true);
    if (is_array($quick)) {
        $out = [];
        foreach ($quick as $q) {
            if (is_array($q) && count($q) === 2 && (int) $q[0] === $from) {
                if ($to === null) {
                    continue;
                }
                $q[0] = $to;
            }
            if (!in_array($q, $out, false)) {
                $out[] = $q;
            }
        }
        if ($out !== $quick) {
            netmon_set(db(), 'quick_ports', json_encode($out));
        }
    }
}

// ---------------------------------------------------------------
// Festplatten (SMART): Werte kommen vom Agenten netmon-smart über smart_push.php
// ---------------------------------------------------------------

// Übersicht: alle Platten mit letzter Messung, Agenten, Geräte für „Agent einrichten“
function smartList(): array
{
    $db = db();
    $s = settings();
    $rows = $db->query(
        "SELECT sd.id, sd.device_id, sd.serial, sd.model, sd.family, sd.firmware, sd.capacity, sd.protocol, sd.rotation, sd.dev, sd.name, sd.retired,
                (sd.attrs LIKE '%Wear_Leveling%' OR sd.attrs LIKE '%SSD_Life%' OR sd.attrs LIKE '%Media_Wearout%'
                 OR sd.attrs LIKE '%Percent_Lifetime%' OR sd.attrs LIKE '%Total_LBAs_Written%') AS ssd_hint,
                sd.standby, sd.stale, sd.state, sd.state_info, sd.first_seen, sd.last_seen, sd.last_read,
                d.name AS d_name, d.hostname AS d_hostname, d.vendor AS d_vendor, d.mac AS d_mac, INET_NTOA(d.ip) AS d_ip,
                r.health, r.temp, r.poh, r.realloc, r.pending, r.uncorr, r.crc, r.media_err, r.used_pct, r.spare
           FROM smart_disks sd
           LEFT JOIN devices d ON d.id = sd.device_id
           LEFT JOIN smart_readings r ON r.disk_id = sd.id AND r.ts = sd.last_read
          ORDER BY sd.retired, d.ip, sd.dev"
    )->fetchAll();
    // kleiner Temperaturverlauf (7 Tage, Tageshöchstwert) für die Karten
    $spark = [];
    foreach ($db->query('SELECT disk_id, DATE(ts) AS day, MAX(temp) AS t FROM smart_readings
                          WHERE ts >= CURDATE() - INTERVAL 6 DAY GROUP BY disk_id, day ORDER BY disk_id, day') as $r) {
        $spark[(int) $r['disk_id']][] = $r['t'] === null ? null : (int) $r['t'];
    }
    $int = fn($v) => $v === null ? null : (int) $v;
    $disks = array_map(fn($r) => [
        'id' => (int) $r['id'], 'deviceId' => (int) $r['device_id'],   // 0: Gerät wurde gelöscht
        'host' => $r['device_id'] === null ? 'ohne Gerät (gelöscht)'
            : displayName(['name' => $r['d_name'], 'hostname' => $r['d_hostname'], 'vendor' => $r['d_vendor'], 'mac' => $r['d_mac']]),
        'hostIp' => $r['d_ip'],
        'serial' => $r['serial'], 'model' => $r['model'], 'family' => $r['family'], 'firmware' => $r['firmware'],
        'capacity' => $r['capacity'] !== null ? (int) $r['capacity'] : null, 'protocol' => $r['protocol'], 'dev' => $r['dev'],
        'kind' => smartKind($r),
        'name' => $r['name'], 'retired' => (bool) $r['retired'], 'standby' => (bool) $r['standby'], 'stale' => (bool) $r['stale'],
        'state' => $r['state'], 'info' => $r['state_info'], 'firstSeen' => $r['first_seen'], 'lastSeen' => $r['last_seen'],
        'lastRead' => $r['last_read'],
        'v' => ['health' => $int($r['health']), 'temp' => $int($r['temp']), 'poh' => $int($r['poh']), 'realloc' => $int($r['realloc']),
                'pending' => $int($r['pending']), 'uncorr' => $int($r['uncorr']), 'crc' => $int($r['crc']),
                'mediaErr' => $int($r['media_err']), 'usedPct' => $int($r['used_pct']), 'spare' => $int($r['spare'])],
        'spark' => $spark[(int) $r['id']] ?? [],
        'volumes' => [],
    ], $rows);

    // Belegung: Dateisysteme, die eindeutig auf einer Platte liegen, an die Platte; der Rest (RAID, LVM, ohne SMART) an den Agenten
    $vols = smartVolumes($db);
    $diskIdx = array_flip(array_column($disks, 'id'));
    $hostVols = [];
    require_once NETMON_DIR . '/collector/smart_lib.php';
    foreach ($vols as $v) {
        if ($v['diskId'] !== null && isset($diskIdx[$v['diskId']])) {
            $disks[$diskIdx[$v['diskId']]]['volumes'][] = $v;
            continue;
        }
        // über mehrere Platten (RAID, LVM): bei jeder beteiligten Platte zeigen
        $names = $v['disks'] ? array_map('smart_blk_norm', explode(' ', $v['disks'])) : [];
        $members = [];
        foreach ($disks as $i => $d) {
            if ($d['deviceId'] === $v['deviceId'] && !$d['retired'] && $d['dev'] && in_array(smart_blk_norm($d['dev']), $names, true)) {
                $members[] = $i;
            }
        }
        if ($members) {
            $v['members'] = count($names);
            foreach ($members as $i) {
                $disks[$i]['volumes'][] = $v;
            }
        } else {
            $hostVols[$v['deviceId']][] = $v;
        }
    }
    $latest = smartAgentLatest();

    $agents = [];
    foreach ($db->query("SELECT d.id, d.name, d.hostname, d.vendor, d.mac, INET_NTOA(d.ip) AS ip, d.smart_push, d.smart_agent,
                                d.smart_key IS NOT NULL AS has_key, d.smart_ssh_user, d.smart_ssh_port, d.smart_ssh_try, d.smart_ssh_err,
                                d.smart_ssh_hostkey, COALESCE(LENGTH(d.smart_ssh_pass), 0) > 0 AS has_pass,
                                (SELECT COUNT(*) FROM smart_disks sd WHERE sd.device_id = d.id AND sd.retired = 0) AS disks
                           FROM devices d WHERE d.smart_key IS NOT NULL OR d.smart_ssh_user IS NOT NULL
                              OR EXISTS (SELECT 1 FROM smart_disks sd WHERE sd.device_id = d.id)
                          ORDER BY d.ip") as $r) {
        $ssh = $r['smart_ssh_user'] !== null;
        $a = ['id' => (int) $r['id'], 'label' => displayName($r), 'ip' => $r['ip'], 'lastPush' => $r['smart_push'], 'disks' => (int) $r['disks'],
              'mode' => $ssh ? 'ssh' : ($r['has_key'] ? 'push' : 'none'),
              'agentVer' => $r['smart_agent'] !== null ? (int) $r['smart_agent'] : null, 'volumes' => $hostVols[(int) $r['id']] ?? []];
        if ($ssh) {
            $a['sshTry'] = $r['smart_ssh_try'];
            $a['sshErr'] = $r['smart_ssh_err'];
            if (is_admin()) {
                $a += ['sshUser' => $r['smart_ssh_user'], 'sshPort' => (int) ($r['smart_ssh_port'] ?: 22),
                       'sshPass' => (bool) $r['has_pass'], 'sshKey' => $r['smart_ssh_hostkey']];
            }
        }
        $agents[] = $a;
    }
    $out = ['disks' => $disks, 'agents' => $agents, 'tempMax' => (int) $s['smart_temp_max'], 'staleHours' => (int) $s['smart_stale_hours'],
            'volWarn' => (int) $s['vol_warn_pct'], 'agentLatest' => $latest, 'agentUrl' => smartBaseUrl() . '/agent/netmon-smart.sh'];
    if (is_admin()) {
        $cand = [];
        foreach ($db->query("SELECT id, name, hostname, vendor, mac, INET_NTOA(ip) AS ip, device_type FROM devices
                              WHERE is_virtual = 0 AND smart_key IS NULL AND ip IS NOT NULL
                              ORDER BY device_type IN ('" . implode("','", SMART_HOST_TYPES) . "') DESC, ip") as $r) {
            $cand[] = ['id' => (int) $r['id'], 'label' => displayName($r) . ' (' . $r['ip'] . ')',
                       'likely' => in_array($r['device_type'], SMART_HOST_TYPES, true)];
        }
        $out['candidates'] = $cand;
        $out['pushUrl'] = smartBaseUrl();
    }
    return $out;
}

// HDD, SSD oder NVMe – aus Protokoll, Drehzahl (0 = SSD) und typischen SSD-Attributen
function smartKind(array $r): string
{
    if (strcasecmp((string) $r['protocol'], 'NVMe') === 0) {
        return 'nvme';
    }
    if ($r['rotation'] !== null) {
        return (int) $r['rotation'] === 0 ? 'ssd' : 'hdd';
    }
    return $r['ssd_hint'] || preg_match('/\bSSD|Solid State|mSATA|SDSSD/i', (string) $r['model'] . ' ' . (string) $r['family']) ? 'ssd' : 'hdd';
}

// Belegung aller Dateisysteme mit Zuwachs der letzten 30 Tage (aus den Tageswerten)
function smartVolumes(PDO $db): array
{
    $trend = [];
    foreach ($db->query('SELECT device_id, mount, day, used FROM smart_volume_days
                          WHERE day >= CURDATE() - INTERVAL 30 DAY ORDER BY device_id, mount, day') as $r) {
        $k = $r['device_id'] . '|' . $r['mount'];
        $trend[$k]['first'] ??= $r;
        $trend[$k]['last'] = $r;
    }
    $out = [];
    foreach ($db->query('SELECT device_id, mount, src, fstype, size, used, avail, disks, disk_id, updated FROM smart_volumes
                          ORDER BY device_id, mount') as $r) {
        $used = (int) $r['used'];
        $avail = (int) $r['avail'];
        $t = $trend[$r['device_id'] . '|' . $r['mount']] ?? null;
        $perDay = null;
        if ($t) {
            $days = (strtotime($t['last']['day']) - strtotime($t['first']['day'])) / 86400;
            if ($days >= 7) {
                $perDay = (int) round(((int) $t['last']['used'] - (int) $t['first']['used']) / $days);
            }
        }
        $out[] = [
            'deviceId' => (int) $r['device_id'], 'diskId' => $r['disk_id'] !== null ? (int) $r['disk_id'] : null,
            'mount' => $r['mount'], 'src' => $r['src'], 'type' => $r['fstype'], 'disks' => $r['disks'],
            'size' => (int) $r['size'], 'used' => $used, 'avail' => $avail,
            'pct' => $used + $avail > 0 ? round($used / ($used + $avail) * 100, 1) : 0,
            'perDay' => $perDay,                                         // Zuwachs in Byte je Tag (30 Tage), null = zu wenig Daten
            'fullDays' => $perDay > 0 ? (int) floor($avail / $perDay) : null,
            'updated' => $r['updated'],
        ];
    }
    return $out;
}

// neueste Version des Agenten, wie sie netmon zum Herunterladen anbietet
function smartAgentLatest(): int
{
    $head = (string) @file_get_contents(__DIR__ . '/agent/netmon-smart.sh', false, null, 0, 4096);
    return preg_match('/^VERSION=(\d+)/m', $head, $m) ? (int) $m[1] : 1;
}

// Adresse, unter der Agenten im Heimnetz netmon erreichen: eigene IP + Pfad (auch hinter einem Reverse-Proxy richtig)
function smartBaseUrl(): string
{
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/netmon/api.php')), '/');
    $ip = (string) ($_SERVER['SERVER_ADDR'] ?? '');
    if ($ip === '' || $ip === '::1' || str_starts_with($ip, '127.') || str_contains($ip, ':')) {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . $host . $path;
    }
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 80);
    return 'http://' . $ip . (!in_array($port, [80, 443], true) ? ":$port" : '') . $path;
}

// Verlauf einer Platte; ab 90 Tagen als Tageswerte
function smartDisk(int $id, string $range): array
{
    $db = db();
    $st = $db->prepare('SELECT sd.*, d.name AS d_name, d.hostname AS d_hostname, d.vendor AS d_vendor, d.mac AS d_mac
                          FROM smart_disks sd LEFT JOIN devices d ON d.id = sd.device_id WHERE sd.id = ?');
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d) {
        throw new InvalidArgumentException('Platte nicht gefunden');
    }
    $days = match ($range) { '7d' => 7, '365d' => 365, 'all' => 36500, default => 30 };
    $daily = $days > 90;
    $from = date('Y-m-d H:i:s', time() - $days * 86400);
    $sql = $daily
        ? 'SELECT DATE(ts) AS t, MIN(health) AS health, MAX(temp) AS temp, MAX(poh) AS poh, MAX(realloc) AS realloc, MAX(pending) AS pending,
                  MAX(uncorr) AS uncorr, MAX(crc) AS crc, MAX(media_err) AS media_err, MAX(used_pct) AS used_pct, MIN(spare) AS spare
             FROM smart_readings WHERE disk_id = ? AND ts >= ? GROUP BY DATE(ts) ORDER BY t'
        : 'SELECT ts AS t, health, temp, poh, realloc, pending, uncorr, crc, media_err, used_pct, spare
             FROM smart_readings WHERE disk_id = ? AND ts >= ? ORDER BY ts';
    $st = $db->prepare($sql);
    $st->execute([$id, $from]);
    $points = [];
    foreach ($st as $r) {
        $points[] = array_map(fn($v) => $v === null ? null : (is_numeric($v) ? (int) $v : $v), $r);
    }
    return [
        'id' => (int) $d['id'], 'host' => $d['device_id'] === null ? 'ohne Gerät (gelöscht)' : displayName(['name' => $d['d_name'], 'hostname' => $d['d_hostname'], 'vendor' => $d['d_vendor'], 'mac' => $d['d_mac']]),
        'range' => $range, 'daily' => $daily, 'points' => $points,
        'attrs' => json_decode((string) ($d['attrs'] ?? '[]'), true) ?: [],
        'baseline' => json_decode((string) ($d['baseline'] ?? 'null'), true),
    ];
}

// Belegung eines Dateisystems über die Zeit (ein Wert je Tag)
function smartVolume(int $deviceId, string $mount, string $range): array
{
    $days = match ($range) { '7d' => 7, '365d' => 365, 'all' => 36500, default => 30 };
    $st = db()->prepare('SELECT day, size, used, avail FROM smart_volume_days WHERE device_id = ? AND mount = ? AND day >= CURDATE() - INTERVAL ? DAY ORDER BY day');
    $st->execute([$deviceId, $mount, $days - 1]);
    // [Tag, belegt, nutzbar gesamt (belegt + frei; ältere Tage ohne „frei“: Größe)]
    $points = array_map(fn($r) => [$r['day'], (int) $r['used'], $r['avail'] !== null ? (int) $r['used'] + (int) $r['avail'] : (int) $r['size']], $st->fetchAll());
    return ['device' => $deviceId, 'mount' => $mount, 'range' => $range, 'points' => $points];
}

// Schlüssel für den Agenten erzeugen (oder erneuern – der alte gilt dann nicht mehr)
function smartAgent(array $in): array
{
    $id = (int) ($in['deviceId'] ?? 0);
    $st = db()->prepare('SELECT id, name, hostname, vendor, mac FROM devices WHERE id = ? AND is_virtual = 0');
    $st->execute([$id]);
    $dev = $st->fetch();
    if (!$dev) {
        throw new InvalidArgumentException('Gerät nicht gefunden');
    }
    $key = bin2hex(random_bytes(20));
    // ein Gerät meldet entweder per Agent oder wird per SSH gefragt
    db()->prepare('UPDATE devices SET smart_key = ?, smart_ssh_user = NULL, smart_ssh_pass = NULL, smart_ssh_port = NULL, smart_ssh_hostkey = NULL,
                     smart_ssh_try = NULL, smart_ssh_err = NULL WHERE id = ?')->execute([hash('sha256', $key), $id]);
    return ['ok' => true, 'key' => $key, 'device' => displayName($dev), 'url' => smartBaseUrl()];
}

function smartAgentRemove(array $in): array
{
    db()->prepare('UPDATE devices SET smart_key = NULL, smart_push = NULL, smart_ssh_user = NULL, smart_ssh_pass = NULL, smart_ssh_port = NULL,
                     smart_ssh_hostkey = NULL, smart_ssh_try = NULL, smart_ssh_err = NULL WHERE id = ?')->execute([(int) ($in['deviceId'] ?? 0)]);
    return ['ok' => true];
}

// SSH-Abfrage einrichten bzw. „Jetzt testen“: Zugang speichern und sofort abfragen (übernimmt dabei einen neuen Host-Schlüssel)
function smartSshSave(array $in): array
{
    $id = (int) ($in['deviceId'] ?? 0);
    $st = db()->prepare('SELECT id, name, hostname, vendor, mac, INET_NTOA(ip) AS ip, smart_ssh_user, smart_ssh_pass, smart_ssh_port FROM devices WHERE id = ? AND is_virtual = 0');
    $st->execute([$id]);
    $dev = $st->fetch();
    if (!$dev) {
        throw new InvalidArgumentException('Gerät nicht gefunden');
    }
    if ($dev['ip'] === null) {
        throw new InvalidArgumentException('Das Gerät hat keine IP-Adresse');
    }
    $user = trim((string) ($in['user'] ?? $dev['smart_ssh_user'] ?? ''));
    $pass = (string) ($in['pass'] ?? '');
    $port = (int) ($in['port'] ?? $dev['smart_ssh_port'] ?? 22);
    if (!preg_match('/^[A-Za-z0-9._@-]{1,64}$/', $user)) {
        throw new InvalidArgumentException('Bitte einen Benutzer angeben (WD My Cloud: sshd)');
    }
    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Port 1–65535');
    }
    if ($pass === '' && !$dev['smart_ssh_pass']) {
        throw new InvalidArgumentException('Bitte das Passwort angeben');
    }
    if (strlen($pass) > 128) {
        throw new InvalidArgumentException('Passwort zu lang');
    }
    // ein Gerät meldet entweder per Agent oder wird per SSH gefragt
    db()->prepare('UPDATE devices SET smart_ssh_user = ?, smart_ssh_pass = IF(? = \'\', smart_ssh_pass, ?), smart_ssh_port = ?,
                     smart_key = NULL WHERE id = ?')->execute([$user, $pass, $pass, $port === 22 ? null : $port, $id]);
    require_once NETMON_DIR . '/collector/smart_ssh.php';
    $r = smart_ssh_poll(db(), $id, settings(), true);
    $r['device'] = displayName($dev);
    return $r;
}

// Name vergeben oder Platte ausmustern (ausgeblendet, keine Warnungen mehr – z. B. nach dem Ausbau)
function smartDiskSave(array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    $name = trim((string) ($in['name'] ?? ''));
    if (mb_strlen($name) > 64) {
        throw new InvalidArgumentException('Name zu lang (höchstens 64 Zeichen)');
    }
    $st = db()->prepare('UPDATE smart_disks SET name = ?, retired = ?, stale = IF(? = 1, stale, 0) WHERE id = ?');
    $retired = !empty($in['retired']) ? 1 : 0;
    $st->execute([$name !== '' ? $name : null, $retired, $retired, $id]);
    return ['ok' => true];
}

function smartDiskDelete(array $in): array
{
    db()->prepare('DELETE FROM smart_disks WHERE id = ?')->execute([(int) ($in['id'] ?? 0)]);
    return ['ok' => true];
}

// ---------------------------------------------------------------
// Einstellungen
// ---------------------------------------------------------------

function settingsGet(): array
{
    $s = settings(true);
    $zones = db()->query(
        'SELECT z.id, z.name, INET_NTOA(z.ip_from) AS ip_from, INET_NTOA(z.ip_to) AS ip_to, z.zone_type, z.parent_device_id, z.sort,
                (SELECT COUNT(*) FROM devices d WHERE d.ip BETWEEN z.ip_from AND z.ip_to) AS devices
           FROM zones z ORDER BY z.sort, z.ip_from'
    )->fetchAll();
    $parents = [];
    foreach (db()->query("SELECT id, name, hostname, vendor, mac, INET_NTOA(ip) AS ip FROM devices
                           WHERE device_type IN ('router','switch','ap') ORDER BY ip") as $r) {
        $parents[] = ['id' => (int) $r['id'], 'label' => displayName($r) . ' (' . ($r['ip'] ?? 'ohne IP') . ')'];
    }
    unset($s['scan_request'], $s['speedtest_request']);
    return [
        'settings' => $s,
        'zones'    => array_map(fn($z) => [
            'id' => (int) $z['id'], 'name' => $z['name'], 'from' => $z['ip_from'], 'to' => $z['ip_to'],
            'type' => $z['zone_type'], 'parentId' => $z['parent_device_id'] !== null ? (int) $z['parent_device_id'] : null,
            'sort' => (int) $z['sort'], 'devices' => (int) $z['devices'],
        ], $zones),
        'parents'  => $parents,
    ];
}

function settingsSave(array $in): array
{
    $rules = [
        'subnet'              => fn($v) => preg_match('#^(\d{1,3}\.){3}\d{1,3}/(1[6-9]|2\d|3[0-2])$#', $v) && ip2long(explode('/', $v)[0]) !== false,
        'strip_domain'        => fn($v) => mb_strlen($v) <= 64 && !preg_match('/\s/', $v),
        'scan_interval'       => fn($v) => in_array((int) $v, [1, 2, 5, 10, 15, 30], true),
        'offline_after'       => fn($v) => (int) $v >= 1 && (int) $v <= 20,
        'hide_offline_days'   => fn($v) => in_array((int) $v, [0, 1, 2, 3, 7, 14, 30], true),
        'speedtest_enabled'   => fn($v) => in_array((string) $v, ['0', '1'], true),
        'speedtest_interval'  => fn($v) => in_array((int) $v, [10, 15, 20, 30, 60, 120, 180, 360, 720, 1440], true),
        'speedtest_tool'      => fn($v) => in_array((string) $v, ['librespeed', 'ookla'], true),
        'librespeed_server'   => fn($v) => preg_match('/^\d{1,5}$/', (string) $v) === 1,
        'animations'          => fn($v) => in_array((string) $v, ['0', '1'], true),
        'keep_speedtest_days' => fn($v) => (int) $v >= 1 && (int) $v <= 365,
        'keep_event_days'     => fn($v) => (int) $v >= 7 && (int) $v <= 3650,
        'keep_scan_days'      => fn($v) => (int) $v >= 1 && (int) $v <= 365,
        'keep_history_days'   => fn($v) => (int) $v >= 1 && (int) $v <= 90,
        'keep_smart_days'     => fn($v) => (int) $v >= 30 && (int) $v <= 3650,
        'smart_temp_max'      => fn($v) => (int) $v >= 35 && (int) $v <= 80,
        'smart_stale_hours'   => fn($v) => in_array((int) $v, [2, 3, 6, 12, 24, 48], true),
        'vol_warn_pct'        => fn($v) => (int) $v >= 50 && (int) $v <= 99,
        'led_off'             => fn($v) => $v === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v),
        'led_on'              => fn($v) => $v === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v),
    ];
    $labels = [
        'subnet' => 'Subnetz (z. B. 192.168.5.0/24)', 'strip_domain' => 'Domain-Endung', 'scan_interval' => 'Scan-Intervall',
        'offline_after' => 'Offline nach (1–20 Scans)', 'hide_offline_days' => 'Offline-Geräte ausblenden', 'speedtest_interval' => 'Speedtest-Intervall', 'speedtest_tool' => 'Speedtest-Programm', 'librespeed_server' => 'LibreSpeed-Server (Nummer, 0 = automatisch)',
        'keep_speedtest_days' => 'Speedtest-Rohdaten (1–365 Tage)', 'keep_event_days' => 'Ereignisse (7–3650 Tage)',
        'keep_scan_days' => 'Scan-Protokoll (1–365 Tage)', 'keep_history_days' => 'Verlauf (1–90 Tage)',
        'keep_smart_days' => 'Festplatten-Verlauf (30–3650 Tage)', 'smart_temp_max' => 'Festplatte zu warm ab (35–80 °C)',
        'smart_stale_hours' => 'Festplatte: Agent meldet nicht mehr nach',
        'vol_warn_pct' => 'Speicher fast voll ab (50–99 %)',
        'led_off' => 'LEDs aus (Uhrzeit)', 'led_on' => 'LEDs an (Uhrzeit)',
    ];
    $save = [];
    foreach ($in as $k => $v) {
        if (!isset($rules[$k])) {
            continue;
        }
        $v = is_bool($v) ? (int) $v : trim((string) $v);
        if (!$rules[$k]($v)) {
            throw new InvalidArgumentException('Ungültiger Wert: ' . ($labels[$k] ?? $k));
        }
        $save[$k] = $v;
    }
    foreach ($save as $k => $v) {
        netmon_set(db(), $k, $v);
    }
    return ['ok' => true, 'settings' => settings(true)];
}

function runNow(array $in): array
{
    $what = $in['what'] ?? '';
    if (!in_array($what, ['scan', 'speedtest'], true)) {
        throw new InvalidArgumentException('Unbekannter Auftrag');
    }
    netmon_set(db(), $what . '_request', 1);
    return ['ok' => true];
}

// Bereiche
function zoneSave(array $in): array
{
    $name = trim((string) ($in['name'] ?? ''));
    $from = ip2long((string) ($in['from'] ?? ''));
    $to   = ip2long((string) ($in['to'] ?? ''));
    $type = (string) ($in['type'] ?? 'kabel');
    $parent = ($in['parentId'] ?? '') === '' || $in['parentId'] === null ? null : (int) $in['parentId'];
    if ($name === '' || mb_strlen($name) > 64) {
        throw new InvalidArgumentException('Bitte einen Namen (bis 64 Zeichen) angeben');
    }
    if ($from === false || $to === false || $from > $to) {
        throw new InvalidArgumentException('Bitte gültige IP-Adressen angeben, „von“ nicht größer als „bis“');
    }
    if (!in_array($type, ['kabel', 'wlan', 'labor', 'dhcp'], true)) {
        throw new InvalidArgumentException('Ungültiger Bereichstyp');
    }
    $id = (int) ($in['id'] ?? 0);
    if ($id > 0) {
        db()->prepare('UPDATE zones SET name = ?, ip_from = ?, ip_to = ?, zone_type = ?, parent_device_id = ? WHERE id = ?')
            ->execute([$name, $from, $to, $type, $parent, $id]);
    } else {
        $sort = (int) db()->query('SELECT COALESCE(MAX(sort), 0) + 10 FROM zones')->fetchColumn();
        db()->prepare('INSERT INTO zones (name, ip_from, ip_to, zone_type, parent_device_id, sort) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$name, $from, $to, $type, $parent, $sort]);
    }
    return ['ok' => true];
}

function zoneDelete(array $in): array
{
    db()->prepare('DELETE FROM zones WHERE id = ?')->execute([(int) ($in['id'] ?? 0)]);
    return ['ok' => true];
}

// Benutzer
function usersGet(): array
{
    $rows = db()->query('SELECT id, username, role, ui_mode, created_at, last_login FROM users ORDER BY username')->fetchAll();
    return array_map(fn($u) => [
        'id' => (int) $u['id'], 'username' => $u['username'], 'role' => $u['role'], 'mode' => $u['ui_mode'],
        'created' => $u['created_at'], 'lastLogin' => $u['last_login'],
        'self' => (int) $u['id'] === (int) current_user()['id'],
    ], $rows);
}

function adminCount(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
}

function userSave(array $in): array
{
    $id   = (int) ($in['id'] ?? 0);
    $role = in_array($in['role'] ?? '', ['admin', 'family', 'viewer'], true) ? $in['role'] : 'viewer';
    $mode = in_array($in['mode'] ?? '', ['einfach', 'profi'], true) ? $in['mode'] : ($role === 'admin' ? 'profi' : 'einfach');
    $pass = (string) ($in['password'] ?? '');
    if ($pass !== '' && mb_strlen($pass) < 8) {
        throw new InvalidArgumentException('Das Passwort braucht mindestens 8 Zeichen');
    }
    if ($id > 0) {
        $st = db()->prepare('SELECT role FROM users WHERE id = ?');
        $st->execute([$id]);
        $old = $st->fetchColumn();
        if ($old === false) {
            throw new InvalidArgumentException('Benutzer nicht gefunden');
        }
        if ($old === 'admin' && $role !== 'admin' && adminCount() <= 1) {
            throw new InvalidArgumentException('Es muss mindestens ein Admin bleiben');
        }
        db()->prepare('UPDATE users SET role = ?, ui_mode = ? WHERE id = ?')->execute([$role, $mode, $id]);
        if ($pass !== '') {
            db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
        }
    } else {
        $name = trim((string) ($in['username'] ?? ''));
        if (!preg_match('/^[\w.\-@]{3,64}$/u', $name)) {
            throw new InvalidArgumentException('Benutzername: 3 bis 64 Zeichen, Buchstaben, Ziffern, Punkt, Bindestrich');
        }
        if ($pass === '') {
            throw new InvalidArgumentException('Für neue Benutzer bitte ein Passwort vergeben');
        }
        $st = db()->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
        $st->execute([$name]);
        if ((int) $st->fetchColumn() > 0) {
            throw new InvalidArgumentException('Diesen Benutzernamen gibt es schon');
        }
        db()->prepare('INSERT INTO users (username, pass_hash, role, ui_mode, created_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$name, password_hash($pass, PASSWORD_DEFAULT), $role, $mode]);
    }
    return ['ok' => true];
}

function userDelete(array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    if ($id === (int) current_user()['id']) {
        throw new InvalidArgumentException('Du kannst dich nicht selbst löschen');
    }
    $st = db()->prepare('SELECT role FROM users WHERE id = ?');
    $st->execute([$id]);
    if ($st->fetchColumn() === 'admin' && adminCount() <= 1) {
        throw new InvalidArgumentException('Es muss mindestens ein Admin bleiben');
    }
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    return ['ok' => true];
}

function changePassword(array $in): array
{
    $st = db()->prepare('SELECT pass_hash FROM users WHERE id = ?');
    $st->execute([current_user()['id']]);
    if (!password_verify((string) ($in['old'] ?? ''), (string) $st->fetchColumn())) {
        throw new InvalidArgumentException('Das bisherige Passwort stimmt nicht');
    }
    $new = (string) ($in['new'] ?? '');
    if (mb_strlen($new) < 8) {
        throw new InvalidArgumentException('Das neue Passwort braucht mindestens 8 Zeichen');
    }
    db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), current_user()['id']]);
    return ['ok' => true];
}
