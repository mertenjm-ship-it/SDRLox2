<?php
/**
 * Radioscanner – Ajax-Schnittstelle (JSON)
 *   GET  api.php?action=status
 *   POST api.php  action=save|apply|start|stop|stopforeign|allow  (+ csrf, Formularfelder)
 */

require_once __DIR__ . "/lib.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function rs_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rs_fail(string ...$errors): void
{
    rs_out(['ok' => false, 'errors' => $errors]);
}

/** Fremde rtl_433 beenden, falls nötig und erlaubt. Bricht mit Fehler ab, wenn der Stick blockiert bleibt. */
function rs_free_stick(array $cfg): string
{
    $st = rs_svc_state();
    $foreign = rs_foreign_pids($st['pid']);
    if (!$foreign) {
        return '';
    }
    if (!$cfg['auto_stop']) {
        rs_fail('Ein anderer rtl_433-Prozess (PID ' . implode(', ', $foreign) . ') belegt vermutlich den USB-Stick. '
              . 'Beende ihn zuerst (Button „Fremden rtl_433 beenden“).');
    }
    [$ok, $info] = rs_stop_foreign($cfg, $st['pid']);
    if (!$ok) {
        rs_fail($info);
    }
    return $info . ' ';
}

session_start();
$action = (string)($_REQUEST['action'] ?? 'status');

if ($action !== 'status') {
    $ok = $_SERVER['REQUEST_METHOD'] === 'POST'
        && hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''));
    if (!$ok) {
        rs_out(['ok' => false, 'errors' => ['Ungültiges Formular-Token. Bitte Seite neu laden.']], 403);
    }
}
session_write_close();

switch ($action) {

    case 'status':
        $cfg  = rs_load_config();
        $st   = rs_svc_state();
        $sens = rs_read_sensors();
        $allowed = array_flip($cfg['allowed']);
        $seen = [];
        foreach ($sens as &$s) {
            $s['allowed'] = isset($allowed[$s['key']]) || isset($allowed[$s['model'] . '|*']);
            $seen[$s['key']] = true;
        }
        unset($s);
        foreach ($cfg['allowed'] as $key) {                  // freigegeben, aber noch nicht empfangen
            if (!isset($seen[$key])) {
                [$m, $i] = array_pad(explode('|', $key, 2), 2, '');
                $sens[] = ['key' => $key, 'model' => $m, 'id' => $i, 'channel' => '', 'protocol' => '',
                           'count' => 0, 'last' => '', 'freq' => '', 'rssi' => '', 'values' => [],
                           'allowed' => true];
            }
        }
        rs_out([
            'ok'             => true,
            'service'        => $st,
            'rtl433'         => rs_find_rtl433($cfg['rtl_path']),
            'foreign_pids'   => rs_foreign_pids($st['pid']),
            'mqtt_available' => rs_mqtt() !== null,
            'log'            => rs_log_tail(),
            'sensors'        => $sens,
            'allowed_count'  => count($cfg['allowed']),
        ]);
        break;

    case 'allow':
        $key = (string)($_POST['key'] ?? '');
        if ($key === '' || strlen($key) > 200 || preg_match('/[\x00-\x1f]/', $key) || strpos($key, '|') === false) {
            rs_fail('Ungültiger Sensor.');
        }
        $cfg = rs_load_config();
        $list = array_values(array_diff($cfg['allowed'], [$key]));
        if (!empty($_POST['checked'])) {
            $list[] = $key;
        }
        $cfg['allowed'] = array_values(array_unique($list));
        if (!rs_save_config_only($cfg)) {
            rs_fail('Konfiguration konnte nicht geschrieben werden (Rechte prüfen).');
        }
        rs_out(['ok' => true, 'message' => !empty($_POST['checked']) ? 'Sensor freigegeben.' : 'Sensor gesperrt.']);
        break;

    case 'save':
    case 'apply':
        [$cfg, $errors] = rs_validate($_POST, rs_load_config());
        if ($errors) {
            rs_out(['ok' => false, 'errors' => $errors]);
        }
        if (!rs_save_all($cfg)) {
            rs_fail('Konfiguration konnte nicht geschrieben werden (Rechte auf ' . LBPCONFIGDIR . ' prüfen).');
        }
        $st = rs_svc_state();
        $msg = 'Einstellungen gespeichert. ';
        if (!$st['installed']) {
            rs_out(['ok' => true, 'message' => $msg . 'Der Dienst ist noch nicht eingerichtet (Plugin neu installieren, '
                  . 'damit der Dienst angelegt wird).']);
        }
        [$okE, $outE] = rs_svc_do($cfg['autostart'] ? 'enable' : 'disable');
        if (!$okE) {
            $msg .= 'Autostart konnte nicht gesetzt werden (' . $outE . '). ';
        }
        if ($action === 'apply') {
            $msg .= rs_free_stick($cfg);
            [$okR, $outR] = rs_svc_do($st['active'] ? 'restart' : 'start');
            if (!$okR) {
                rs_fail($msg . 'Dienst konnte nicht gestartet werden: ' . $outR);
            }
            $msg .= 'Dienst läuft mit den neuen Einstellungen.';
        } else {
            $msg .= $st['active'] ? 'Änderungen an Frequenzen/Hopping greifen nach einem Neustart des Dienstes.' : '';
        }
        rs_out(['ok' => true, 'message' => trim($msg)]);
        break;

    case 'start':
        $cfg = rs_load_config();
        $st = rs_svc_state();
        if (!$st['installed']) {
            rs_fail('Der Dienst ist nicht eingerichtet. Bitte das Plugin neu installieren.');
        }
        if (!rs_find_rtl433($cfg['rtl_path'])) {
            rs_fail('rtl_433 wurde nicht gefunden. Installation: sudo apt-get install rtl-433');
        }
        if (!is_readable(rs_paths()['args'])) {
            rs_save_all($cfg);
        }
        $msg = rs_free_stick($cfg);
        [$ok, $out] = rs_svc_do('start');
        rs_out($ok ? ['ok' => true, 'message' => trim($msg . 'Dienst gestartet.')]
                   : ['ok' => false, 'errors' => ['Dienst konnte nicht gestartet werden: ' . $out]]);
        break;

    case 'stop':
        [$ok, $out] = rs_svc_do('stop');
        rs_out($ok ? ['ok' => true, 'message' => 'Dienst gestoppt.']
                   : ['ok' => false, 'errors' => ['Dienst konnte nicht gestoppt werden: ' . $out]]);
        break;

    case 'stopforeign':
        $errors = [];
        $cfg = rs_load_config();
        $cfg['stop_cmd'] = rs_stopcmd_from_input($_POST, $errors);
        if ($errors) {
            rs_out(['ok' => false, 'errors' => $errors]);
        }
        rs_save_config_only($cfg);
        [$ok, $info] = rs_stop_foreign($cfg, rs_svc_state()['pid']);
        rs_out($ok ? ['ok' => true, 'message' => $info] : ['ok' => false, 'errors' => [$info]]);
        break;

    default:
        rs_out(['ok' => false, 'errors' => ['Unbekannte Aktion.']], 400);
}
