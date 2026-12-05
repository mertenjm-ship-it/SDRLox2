<?php
/**
 * Radioscanner – gemeinsame Funktionen (LoxBerry 3.x)
 * Wird von index.php (Oberfläche) und api.php (Ajax-Schnittstelle) genutzt.
 *
 * Aufbau: systemd-Dienst "sdrlox2" startet bin/run_service.sh
 *   rtl_433 -> bin/forward.py -> live.json (Oberfläche) + MQTT (gefiltert)
 */

require_once "loxberry_system.php";
@include_once "loxberry_io.php";   // mqtt_connectiondetails()

const RS_SERVICE  = "sdrlox2";   // Name des systemd-Dienstes (= Plugin-Ordner)
const RS_MAX_FREQ = 4;
const RS_FREQ_MIN = 24.0;     // MHz
const RS_FREQ_MAX = 1766.0;   // MHz
const RS_HOP_MIN  = 1;
const RS_HOP_MAX  = 86400;

function rs_paths(): array
{
    return [
        'cfg'    => LBPCONFIGDIR . "/config.json",
        'legacy' => LBPCONFIGDIR . "/frequencies.json",   // Format bis Version 1.0.x
        'args'   => LBPCONFIGDIR . "/service.args",       // rtl_433-Argumente, eines pro Zeile
        'mqtt'   => LBPCONFIGDIR . "/mqtt.json",          // Broker-Zugangsdaten für forward.py
        'rtlbin' => LBPCONFIGDIR . "/rtl_bin",
        'live'   => LBPDATADIR   . "/live.json",
        'log'    => LBPDATADIR   . "/service.log",
    ];
}

function rs_defaults(): array
{
    return [
        "frequencies"   => [433.92, 868.3],
        "hop_interval"  => 60,
        "all_protocols" => false,
        "rtl_path"      => "",
        "autostart"     => true,        // Dienst beim Systemstart starten
        "mqtt"          => true,        // Daten an MQTT senden
        "filter_mode"   => "allow",     // "allow" = nur freigegebene Sensoren, "all" = alle
        "allowed"       => [],          // freigegebene Sensoren ("Modell|ID")
        "topic"         => "radioscanner",
        "auto_stop"     => true,        // fremde rtl_433-Prozesse vor dem Start beenden
        "stop_cmd"      => "",          // optional: Stop-Befehl für ein anderes Radioscanner-Plugin
    ];
}

function rs_load_config(): array
{
    $d = rs_defaults();
    $p = rs_paths();
    $file = is_readable($p['cfg']) ? $p['cfg'] : (is_readable($p['legacy']) ? $p['legacy'] : null);
    if ($file) {
        $c = json_decode((string)file_get_contents($file), true);
        if (is_array($c)) {
            $d = array_merge($d, array_intersect_key($c, $d));
        }
    }
    if (!is_array($d['allowed'])) {
        $d['allowed'] = [];
    }
    return $d;
}

/** Stop-Befehl aus Formulardaten prüfen. */
function rs_stopcmd_from_input(array $in, array &$errors): string
{
    $v = trim((string)($in['stop_cmd'] ?? ''));
    if ($v !== '' && (strlen($v) > 300 || preg_match('/[\x00-\x1f]/', $v))) {
        $errors[] = "Stop-Befehl: höchstens 300 Zeichen, keine Zeilenumbrüche.";
        return '';
    }
    return $v;
}

/** Eingaben prüfen. Rückgabe: [config, fehlerliste]. "allowed" bleibt aus $current erhalten. */
function rs_validate(array $in, array $current): array
{
    $errors = [];
    $freqs  = [];
    $rawList = (isset($in['freq']) && is_array($in['freq'])) ? $in['freq'] : [];

    for ($i = 0; $i < RS_MAX_FREQ; $i++) {
        $raw = trim((string)($rawList[$i] ?? ''));
        if ($raw === '') {
            continue;
        }
        $raw = str_replace(',', '.', $raw);
        if (!is_numeric($raw)) {
            $errors[] = "Frequenz " . ($i + 1) . ": keine gültige Zahl.";
            continue;
        }
        $f = round((float)$raw, 3);
        if ($f < RS_FREQ_MIN || $f > RS_FREQ_MAX) {
            $errors[] = "Frequenz " . ($i + 1) . ": $f MHz liegt außerhalb von "
                      . RS_FREQ_MIN . "–" . RS_FREQ_MAX . " MHz.";
            continue;
        }
        if (!in_array($f, $freqs, true)) {
            $freqs[] = $f;
        }
    }
    if (!$freqs && !$errors) {
        $errors[] = "Mindestens eine Frequenz muss angegeben werden.";
    }

    $hop = filter_var($in['hop'] ?? '', FILTER_VALIDATE_INT);
    if ($hop === false || $hop < RS_HOP_MIN || $hop > RS_HOP_MAX) {
        $errors[] = "Hopping-Intervall: ganze Zahl von " . RS_HOP_MIN . " bis " . RS_HOP_MAX . " Sekunden.";
        $hop = 60;
    }

    $path = trim((string)($in['rtl_path'] ?? ''));
    if ($path !== '' && (substr($path, 0, 1) !== '/' || !is_file($path) || !is_executable($path))) {
        $errors[] = "rtl_433-Pfad: Datei existiert nicht oder ist nicht ausführbar.";
        $path = '';
    }

    $topic = trim((string)($in['topic'] ?? ''), " /");
    if (!preg_match('#^[A-Za-z0-9_-]{1,40}(/[A-Za-z0-9_-]{1,40}){0,3}$#', $topic)) {
        $errors[] = "MQTT-Topic: nur Buchstaben, Zahlen, _ und - (bis zu 4 Ebenen mit /).";
        $topic = "radioscanner";
    }

    $mode = (string)($in['filter_mode'] ?? 'allow');
    if (!in_array($mode, ['all', 'allow'], true)) {
        $mode = 'allow';
    }

    $cfg = [
        "frequencies"   => $freqs,
        "hop_interval"  => $hop,
        "all_protocols" => !empty($in['all_protocols']),
        "rtl_path"      => $path,
        "autostart"     => !empty($in['autostart']),
        "mqtt"          => !empty($in['mqtt']),
        "filter_mode"   => $mode,
        "allowed"       => array_values($current['allowed'] ?? []),
        "topic"         => $topic,
        "auto_stop"     => !empty($in['auto_stop']),
        "stop_cmd"      => rs_stopcmd_from_input($in, $errors),
    ];
    return [$cfg, $errors];
}

/** rtl_433-Argumente, ein Eintrag pro Zeile in service.args. */
function rs_args(array $cfg): array
{
    $a = [];
    foreach ($cfg['frequencies'] as $f) {
        array_push($a, "-f", number_format($f, 3, '.', '') . "M");
    }
    if (count($cfg['frequencies']) > 1) {
        array_push($a, "-H", (string)(int)$cfg['hop_interval']);
    }
    if (!empty($cfg['all_protocols'])) {
        $a[] = "-G";
    }
    array_push($a, "-M", "time:iso", "-M", "level", "-M", "protocol", "-M", "freq", "-F", "json");
    return $a;
}

function rs_write(string $file, string $content): bool
{
    return file_put_contents($file, $content, LOCK_EX) !== false;
}

/** Nur config.json schreiben (z.B. Sensor-Freigabe; der Dienst lädt sie selbst neu). */
function rs_save_config_only(array $cfg): bool
{
    return rs_write(rs_paths()['cfg'], json_encode($cfg, JSON_PRETTY_PRINT));
}

/** Alle Dateien schreiben, die der Dienst braucht. */
function rs_save_all(array $cfg): bool
{
    $p = rs_paths();
    $ok = rs_write($p['cfg'], json_encode($cfg, JSON_PRETTY_PRINT));
    $ok = $ok && rs_write($p['args'], implode("\n", rs_args($cfg)) . "\n");
    $ok = $ok && rs_write($p['rtlbin'], (rs_find_rtl433($cfg['rtl_path']) ?? '') . "\n");
    $m  = rs_mqtt();
    $ok = $ok && rs_write($p['mqtt'], json_encode($m ?? new stdClass()));
    @chmod($p['mqtt'], 0640);
    return $ok;
}

/** rtl_433-Programm suchen. */
function rs_find_rtl433(string $custom = ''): ?string
{
    $c = [];
    if ($custom !== '') {
        $c[] = $custom;
    }
    $which = trim((string)@shell_exec('command -v rtl_433 2>/dev/null'));
    if ($which !== '') {
        $c[] = $which;
    }
    array_push($c, '/usr/local/bin/rtl_433', '/usr/bin/rtl_433');
    foreach ((array)glob('/opt/loxberry/bin/plugins/*/rtl_433') as $g) {
        $c[] = $g;
    }
    foreach ((array)glob('/opt/loxberry/bin/plugins/*/*/rtl_433') as $g) {
        $c[] = $g;
    }
    foreach ($c as $path) {
        if ($path && is_file($path) && is_executable($path)) {
            return $path;
        }
    }
    return null;
}

/** MQTT-Zugangsdaten des LoxBerry-Brokers, falls verfügbar. */
function rs_mqtt(): ?array
{
    if (!function_exists('mqtt_connectiondetails')) {
        return null;
    }
    $c = @mqtt_connectiondetails();
    if (!is_array($c) || empty($c['brokerhost'])) {
        return null;
    }
    $host = (string)$c['brokerhost'];
    $user = (string)($c['brokeruser'] ?? '');
    $pass = (string)($c['brokerpass'] ?? '');
    $port = (int)($c['brokerport'] ?? 1883);
    if ($port <= 0) {
        $port = 1883;
    }
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $host)) {
        return null;
    }
    return ['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $pass];
}

// ------------------------------------------------------------------ Dienststeuerung

function rs_sh(string $cmd): string
{
    return trim((string)@shell_exec($cmd . ' 2>/dev/null'));
}

/** Zustand des systemd-Dienstes. */
function rs_svc_state(): array
{
    $load   = rs_sh('systemctl show -p LoadState --value ' . RS_SERVICE);
    $active = rs_sh('systemctl is-active ' . RS_SERVICE);
    $enab   = rs_sh('systemctl is-enabled ' . RS_SERVICE);
    $pid    = (int)rs_sh('systemctl show -p MainPID --value ' . RS_SERVICE);
    return [
        'installed' => $load === 'loaded',
        'active'    => $active === 'active',
        'state'     => $active !== '' ? $active : 'unbekannt',
        'enabled'   => $enab === 'enabled',
        'pid'       => $pid > 0 ? $pid : null,
    ];
}

/** systemctl start|stop|restart|enable|disable per sudo. Rückgabe: [erfolg, ausgabe] */
function rs_svc_do(string $action): array
{
    if (!in_array($action, ['start', 'stop', 'restart', 'enable', 'disable'], true)) {
        return [false, 'Ungültige Aktion.'];
    }
    $out = [];
    $rc = 0;
    exec('sudo -n systemctl ' . $action . ' ' . RS_SERVICE . ' 2>&1', $out, $rc);
    return [$rc === 0, trim(implode("\n", $out))];
}

/** Fremde rtl_433-Prozesse (alle außer denen unseres Dienstes). */
function rs_foreign_pids(?int $mainPid): array
{
    $all = rs_sh('pgrep -x rtl_433');
    if ($all === '') {
        return [];
    }
    $own = [];
    if ($mainPid) {
        $o = rs_sh('pgrep -x rtl_433 -P ' . (int)$mainPid);
        $own = $o === '' ? [] : array_map('intval', preg_split('/\s+/', $o));
    }
    $res = [];
    foreach (preg_split('/\s+/', $all) as $x) {
        if ($x !== '' && !in_array((int)$x, $own, true)) {
            $res[] = (int)$x;
        }
    }
    return $res;
}

/** Signal an Prozess senden; bei fehlenden Rechten per sudo. */
function rs_kill(int $pid, string $sig = 'TERM'): void
{
    if (!in_array($sig, ['TERM', 'KILL'], true) || $pid <= 1) {
        return;
    }
    @shell_exec("kill -$sig $pid 2>/dev/null");
    if (is_dir("/proc/$pid")) {
        @shell_exec("sudo -n kill -$sig $pid 2>/dev/null");
    }
}

/** Shell-Befehl mit Zeitlimit ausführen, Ausgabe zurückgeben. */
function rs_run_cmd(string $cmd): string
{
    return trim((string)@shell_exec('timeout 20 sh -c ' . escapeshellarg($cmd) . ' 2>&1 < /dev/null'));
}

/**
 * Fremde rtl_433-Prozesse (z.B. das alte Radioscanner-Plugin) beenden:
 * optionaler Stop-Befehl, danach übrig gebliebene Prozesse. Rückgabe: [erfolg, text]
 */
function rs_stop_foreign(array $cfg, ?int $mainPid): array
{
    $info = [];
    if (($cfg['stop_cmd'] ?? '') !== '') {
        $o = rs_run_cmd($cfg['stop_cmd']);
        $info[] = 'Stop-Befehl ausgeführt' . ($o !== '' ? ': ' . substr($o, 0, 300) : '.');
        usleep(800000);
    }
    foreach (['TERM', 'KILL'] as $sig) {
        $pids = rs_foreign_pids($mainPid);
        if (!$pids) {
            break;
        }
        foreach ($pids as $p) {
            rs_kill($p, $sig);
        }
        for ($i = 0; $i < 10 && rs_foreign_pids($mainPid); $i++) {
            usleep(300000);
        }
    }
    usleep(1200000);              // kurz warten: startet ein Watchdog den Prozess neu?
    $left = rs_foreign_pids($mainPid);
    if ($left) {
        $info[] = 'Ein fremder rtl_433 läuft weiterhin (PID ' . implode(', ', $left) . '). Entweder startet ein '
                . 'Watchdog ihn neu oder die Rechte reichen nicht. Am besten das alte Radioscanner-Plugin '
                . 'deinstallieren oder unter „Erweitert“ einen passenden Stop-Befehl eintragen.';
        return [false, implode(' ', $info)];
    }
    $info[] = 'Fremder rtl_433 gestoppt.';
    return [true, implode(' ', $info)];
}

function rs_log_tail(int $lines = 12): string
{
    $p = rs_paths();
    if (!is_readable($p['log'])) {
        return "";
    }
    $all = file($p['log'], FILE_IGNORE_NEW_LINES) ?: [];
    $tail = implode("\n", array_slice($all, -$lines));
    return preg_replace('/[^\P{C}\n\t]/u', '', $tail) ?? '';
}

// ------------------------------------------------------------------ Sensoren

function rs_sensor_key(string $model, string $id): string
{
    return $model . '|' . $id;
}

/** Empfangene Telegramme (live.json) zu einer Sensorliste zusammenfassen. */
function rs_read_sensors(): array
{
    $file = rs_paths()['live'];
    if (!is_readable($file)) {
        return [];
    }
    $max = 2 * 1024 * 1024;
    $fh = fopen($file, 'r');
    if (!$fh) {
        return [];
    }
    if (filesize($file) > $max) {
        fseek($fh, -$max, SEEK_END);
        fgets($fh);               // angeschnittene Zeile verwerfen
    }
    $meta = ['time', 'model', 'id', 'channel', 'protocol', 'freq', 'freq1', 'freq2',
             'rssi', 'snr', 'noise', 'mic', 'subtype'];
    $sens = [];
    while (($line = fgets($fh)) !== false) {
        $j = json_decode($line, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_array($j) || !isset($j['model'])) {
            continue;
        }
        $model = (string)$j['model'];
        $id    = isset($j['id']) ? (string)$j['id'] : '';
        $key   = rs_sensor_key($model, $id);
        $time  = (string)($j['time'] ?? '');
        if (!isset($sens[$key])) {
            $sens[$key] = [
                'key'      => $key,
                'model'    => $model,
                'id'       => $id,
                'channel'  => isset($j['channel']) ? (string)$j['channel'] : '',
                'protocol' => isset($j['protocol']) ? (string)$j['protocol'] : '',
                'count'    => 0,
                'last'     => '',
                'freq'     => '',
                'rssi'     => '',
                'values'   => [],
            ];
        }
        $s = &$sens[$key];
        $s['count']++;
        $s['last'] = $time;
        if (isset($j['freq'])) {
            $s['freq'] = (string)$j['freq'];
        }
        if (isset($j['rssi'])) {
            $s['rssi'] = (string)$j['rssi'];
        }
        $vals = [];
        foreach ($j as $k => $v) {
            if (!in_array($k, $meta, true) && is_scalar($v)) {
                $vals[$k] = $v;
            }
        }
        $s['values'] = $vals;
        unset($s);
    }
    fclose($fh);
    $list = array_values($sens);
    usort($list, fn($a, $b) => strcmp($b['last'], $a['last']));
    return $list;
}
