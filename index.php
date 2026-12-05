<?php
/**
 * SDRLox2 (LoxBerry 3.x)
 * Funksensoren per RTL-SDR-Stick empfangen (rtl_433) und per MQTT bereitstellen.
 * Eigener Dienst, Sensor-Freigabe per Klick, Start/Stop in der Oberfläche.
 */

require_once __DIR__ . "/lib.php";
require_once "loxberry_web.php";

session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];
session_write_close();

$cfg = rs_load_config();
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

LBWeb::lbheader("SDRLox2", "", "");
?>

<style>
    .rs-box     { max-width: 960px; margin: 0 auto; }
    .rs-msg     { padding:10px; border-radius:4px; margin:10px 0; white-space:pre-wrap; display:none; }
    .rs-msg.ok  { background:#dff0d8; color:#2d5a1e; }
    .rs-msg.err { background:#f8d7da; color:#842029; }
    .rs-hint    { color:#666; font-size:0.85em; margin:2px 0 10px; }
    .rs-status  { padding:8px 10px; border-radius:4px; background:#eee; margin:10px 0; }
    .rs-status.run { background:#dff0d8; }
    .rs-status.warn { background:#fff3cd; }
    .rs-grid    { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:0 12px; }
    .rs-btns    { display:flex; gap:8px; flex-wrap:wrap; margin:10px 0; }
    .rs-btns button { flex:1 1 150px; }
    table.rs-t  { width:100%; border-collapse:collapse; font-size:0.9em; }
    table.rs-t th, table.rs-t td { border-bottom:1px solid #ccc; padding:4px 6px; text-align:left; vertical-align:top; }
    .rs-wrap    { overflow-x:auto; }
    pre.rs-log  { background:#222; color:#ddd; padding:8px; max-height:180px; overflow:auto; font-size:0.8em; }
    .rs-dim     { color:#888; }
</style>

<div class="rs-box">
    <h2>SDRLox2</h2>
    <p class="rs-hint">Empfängt Funksensoren (433/868 MHz u. a.) mit einem RTL-SDR-Stick über <code>rtl_433</code>
        und sendet die freigegebenen Sensoren per MQTT an den LoxBerry. Der Dienst läuft im Hintergrund
        und braucht keine SSH-/PuTTY-Verbindung.</p>

    <div id="msg" class="rs-msg"></div>
    <div id="status" class="rs-status">Status wird geladen …</div>

    <div class="rs-btns">
        <button type="button" id="bStart" data-theme="b" data-icon="arrow-r">Dienst starten</button>
        <button type="button" id="bStop" data-icon="delete">Dienst stoppen</button>
    </div>

    <h3>Empfangene Sensoren <span id="cnt" class="rs-hint"></span></h3>
    <p class="rs-hint">Haken setzen = dieser Sensor wird per MQTT gesendet (bei Filter „nur freigegebene“).
        Neue Sensoren erscheinen hier automatisch, sobald sie empfangen werden.</p>
    <div class="rs-wrap">
        <table class="rs-t">
            <thead><tr>
                <th>MQTT</th><th>Modell</th><th>ID</th><th>Kanal</th><th>Werte</th>
                <th>MHz</th><th>RSSI</th><th>Anz.</th><th>Zuletzt</th>
            </tr></thead>
            <tbody id="tbody"><tr><td colspan="9">Noch nichts empfangen.</td></tr></tbody>
        </table>
    </div>

    <h3>Einstellungen</h3>
    <form id="f" data-ajax="false" onsubmit="return false;">
        <div class="rs-grid">
        <?php for ($i = 0; $i < RS_MAX_FREQ; $i++): ?>
            <div>
                <label for="freq<?= $i ?>">Frequenz <?= $i + 1 ?> (MHz)</label>
                <input type="text" inputmode="decimal" id="freq<?= $i ?>" name="freq[<?= $i ?>]"
                       value="<?= $h($cfg['frequencies'][$i] ?? '') ?>"
                       placeholder="<?= $i === 0 ? '433.92' : ($i === 1 ? '868.3' : 'leer') ?>">
            </div>
        <?php endfor; ?>
        </div>
        <div class="rs-hint">Erlaubt: <?= RS_FREQ_MIN ?>–<?= RS_FREQ_MAX ?> MHz. Leere Felder werden ignoriert.</div>

        <label for="hop">Hopping-Intervall (Sekunden)</label>
        <input type="number" id="hop" name="hop" min="<?= RS_HOP_MIN ?>" max="<?= RS_HOP_MAX ?>"
               step="1" value="<?= $h($cfg['hop_interval']) ?>">
        <div class="rs-hint">Zeit, die der Stick auf einer Frequenz bleibt, bevor er zur nächsten wechselt
            (<code>-H</code>, nur bei mehr als einer Frequenz). Viele Sensoren senden nur alle 30–60 s,
            daher nicht zu kurz wählen (typisch 60–120 s).</div>

        <label><input type="checkbox" id="mqtt" name="mqtt" value="1" <?= $cfg['mqtt'] ? 'checked' : '' ?>>
            Daten an MQTT senden</label>
        <div id="mqttHint" class="rs-hint"></div>

        <label for="filter_mode">Welche Sensoren werden gesendet?</label>
        <select id="filter_mode" name="filter_mode">
            <option value="allow" <?= $cfg['filter_mode'] === 'allow' ? 'selected' : '' ?>>Nur freigegebene (Haken in der Liste) – empfohlen</option>
            <option value="all" <?= $cfg['filter_mode'] === 'all' ? 'selected' : '' ?>>Alle empfangenen Sensoren</option>
        </select>
        <div class="rs-hint">Mit „nur freigegebene“ werden fremde Geräte (z. B. vom Nachbarn) nicht weitergegeben.
            Sie bleiben nur in der Liste oben sichtbar.</div>

        <label for="topic">MQTT-Topic (Basis)</label>
        <input type="text" id="topic" name="topic" value="<?= $h($cfg['topic']) ?>">
        <div class="rs-hint">Ergebnis: <code>&lt;Basis&gt;/&lt;Modell&gt;/&lt;ID&gt;/&lt;Wert&gt;</code>,
            z. B. <code>radioscanner/Bresser-7in1/1234/temperature_C</code>.</div>

        <label><input type="checkbox" id="autostart" name="autostart" value="1" <?= $cfg['autostart'] ? 'checked' : '' ?>>
            Dienst beim Systemstart automatisch starten</label>
        <label><input type="checkbox" id="allp" name="all_protocols" value="1" <?= $cfg['all_protocols'] ? 'checked' : '' ?>>
            Alle Protokolle aktivieren (<code>-G</code>, auch standardmäßig deaktivierte – mehr Treffer, mehr Fehlerkennungen)</label>
        <label><input type="checkbox" id="auto_stop" name="auto_stop" value="1" <?= $cfg['auto_stop'] ? 'checked' : '' ?>>
            Fremde rtl_433-Prozesse vor dem Start automatisch beenden</label>

        <details style="margin:10px 0;">
            <summary>Erweitert</summary>
            <label for="rtl_path">Pfad zu rtl_433 (leer = automatisch suchen)</label>
            <input type="text" id="rtl_path" name="rtl_path" value="<?= $h($cfg['rtl_path']) ?>" placeholder="/usr/bin/rtl_433">
            <div id="binInfo" class="rs-hint"></div>
            <label for="stop_cmd">Befehl zum Stoppen eines anderen Radioscanner-Dienstes (optional)</label>
            <input type="text" id="stop_cmd" name="stop_cmd" value="<?= $h($cfg['stop_cmd']) ?>"
                   placeholder="z.B. sudo systemctl stop radioscanner">
            <div class="rs-hint">Nur nötig, wenn ein anderes Plugin <code>rtl_433</code> automatisch neu startet.
                Ohne Befehl werden laufende fremde <code>rtl_433</code>-Prozesse direkt beendet.
                Der Befehl läuft mit den Rechten des LoxBerry-Webservers (<code>sudo</code> ist erlaubt).</div>
            <button type="button" id="bStopForeign" data-icon="forbidden">Fremden rtl_433 jetzt beenden</button>
        </details>

        <div class="rs-btns">
            <button type="button" id="bApply" data-theme="b" data-icon="check">Speichern &amp; Dienst neu starten</button>
            <button type="button" id="bSave" data-icon="check">Nur speichern</button>
        </div>
    </form>

    <h3>Dienst-Protokoll</h3>
    <pre id="log" class="rs-log"></pre>
</div>

<script>
(function () {
    var CSRF = <?= json_encode($csrf) ?>;
    var form = document.getElementById('f');
    var msg = document.getElementById('msg');
    var busy = false;

    function $(id) { return document.getElementById(id); }

    function showMsg(ok, text) {
        msg.className = 'rs-msg ' + (ok ? 'ok' : 'err');
        msg.textContent = text;
        msg.style.display = 'block';
        if (ok) { setTimeout(function () { msg.style.display = 'none'; }, 7000); }
    }

    function post(action, extra) {
        var fd = new FormData(form);
        fd.append('action', action);
        fd.append('csrf', CSRF);
        Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
        return fetch('api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    function act(action, extra) {
        if (busy) { return Promise.resolve(); }
        busy = true;
        return post(action, extra).then(function (r) {
            if (r.ok) { showMsg(true, r.message || 'OK'); }
            else { showMsg(false, (r.errors || ['Fehler']).join('\n')); }
            return refresh();
        }).catch(function (e) {
            showMsg(false, 'Anfrage fehlgeschlagen: ' + e);
        }).then(function () { busy = false; });
    }

    function fmtVals(v) {
        var out = [];
        Object.keys(v || {}).forEach(function (k) { out.push(k + ': ' + v[k]); });
        return out.join(', ');
    }

    function cell(tr, text, cls) {
        var td = document.createElement('td');
        td.textContent = text;   // textContent: Funkdaten sind nicht vertrauenswürdig
        if (cls) { td.className = cls; }
        tr.appendChild(td);
        return td;
    }

    function render(s) {
        var st = $('status'), sv = s.service || {};
        var warn = [];
        if (!sv.installed) {
            st.textContent = 'Dienst nicht eingerichtet – Plugin bitte neu installieren.';
            st.className = 'rs-status warn';
        } else if (sv.active) {
            st.textContent = 'Dienst läuft (PID ' + sv.pid + ')' + (sv.enabled ? ', startet beim Systemstart.' : '.');
            st.className = 'rs-status run';
        } else {
            st.textContent = 'Dienst gestoppt (' + sv.state + ').';
            st.className = 'rs-status';
        }
        if (!s.rtl433) { warn.push('rtl_433 nicht gefunden (sudo apt-get install rtl-433).'); }
        if (s.foreign_pids && s.foreign_pids.length) {
            warn.push('Fremder rtl_433 aktiv (PID ' + s.foreign_pids.join(', ') + ') – belegt den Stick.');
        }
        if (warn.length) { st.textContent += ' ' + warn.join(' '); st.className = 'rs-status warn'; }

        $('bStart').disabled = !sv.installed || sv.active;
        $('bStop').disabled = !sv.installed || !sv.active;
        $('bStopForeign').disabled = !(s.foreign_pids && s.foreign_pids.length);

        $('binInfo').textContent = s.rtl433 ? 'Gefunden: ' + s.rtl433 : 'Nicht gefunden.';
        $('mqttHint').textContent = s.mqtt_available
            ? 'MQTT-Broker des LoxBerry gefunden.'
            : 'MQTT-Zugangsdaten nicht verfügbar (MQTT-Gateway installiert?).';

        var tb = $('tbody');
        tb.textContent = '';
        var list = s.sensors || [];
        $('cnt').textContent = list.length ? '(' + list.length + ', freigegeben: ' + s.allowed_count + ')' : '';
        if (!list.length) {
            var tr0 = document.createElement('tr');
            var td0 = document.createElement('td');
            td0.colSpan = 9; td0.textContent = 'Noch nichts empfangen.';
            tr0.appendChild(td0); tb.appendChild(tr0);
        }
        list.forEach(function (x) {
            var tr = document.createElement('tr');
            var td = document.createElement('td');
            var cb = document.createElement('input');
            cb.type = 'checkbox'; cb.checked = !!x.allowed;
            cb.addEventListener('change', function () {
                act('allow', { key: x.key, checked: cb.checked ? '1' : '' });
            });
            td.appendChild(cb); tr.appendChild(td);
            cell(tr, x.model); cell(tr, x.id); cell(tr, x.channel);
            cell(tr, x.count ? fmtVals(x.values) : 'noch nicht empfangen', x.count ? '' : 'rs-dim');
            cell(tr, x.freq); cell(tr, x.rssi); cell(tr, x.count);
            cell(tr, (x.last || '').replace('T', ' '));
            tb.appendChild(tr);
        });

        var log = $('log');
        var atEnd = log.scrollTop + log.clientHeight >= log.scrollHeight - 5;
        log.textContent = s.log || '';
        if (atEnd) { log.scrollTop = log.scrollHeight; }
    }

    function refresh() {
        return fetch('api.php?action=status', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(render)
            .catch(function () { $('status').textContent = 'Status nicht abrufbar.'; });
    }

    $('bStart').addEventListener('click', function () { act('start'); });
    $('bStop').addEventListener('click', function () { act('stop'); });
    $('bApply').addEventListener('click', function () { act('apply'); });
    $('bSave').addEventListener('click', function () { act('save'); });
    $('bStopForeign').addEventListener('click', function () { act('stopforeign'); });

    refresh();
    setInterval(function () { if (!busy) { refresh(); } }, 3000);
})();
</script>

<?php LBWeb::lbfooter(); ?>
