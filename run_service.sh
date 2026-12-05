#!/bin/bash
# Wird von systemd gestartet: rtl_433 -> forward.py (live.json + MQTT)
PLUGIN="sdrlox2"
CFG="${RS_CFG:-/opt/loxberry/config/plugins/$PLUGIN}"
DATA="${RS_DATA:-/opt/loxberry/data/plugins/$PLUGIN}"
BIN="${RS_BIN:-/opt/loxberry/bin/plugins/$PLUGIN}"
LOG="$DATA/service.log"

mkdir -p "$DATA"
# Log klein halten
if [ -f "$LOG" ] && [ "$(stat -c %s "$LOG")" -gt 500000 ]; then
    tail -c 100000 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"
fi

say() { echo "$(date '+%F %T') [service] $*" >> "$LOG"; }

RTL=""
if [ -s "$CFG/rtl_bin" ]; then RTL="$(head -n1 "$CFG/rtl_bin")"; fi
if [ ! -x "$RTL" ]; then RTL="$(command -v rtl_433)"; fi
if [ -z "$RTL" ]; then say "rtl_433 nicht gefunden (Paket rtl-433 installieren)"; exit 1; fi
if [ ! -s "$CFG/service.args" ]; then say "service.args fehlt - bitte in der Oberflaeche speichern"; exit 1; fi

mapfile -t ARGS < "$CFG/service.args"
say "Starte: $RTL ${ARGS[*]}"

set -o pipefail
"$RTL" "${ARGS[@]}" 2>> "$LOG" | RS_CFG="$CFG" RS_DATA="$DATA" python3 "$BIN/forward.py" 2>> "$LOG"
rc=$?
say "beendet (Code $rc)"
exit $rc
