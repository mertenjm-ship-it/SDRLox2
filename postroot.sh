#!/bin/bash
# LoxBerry postroot (läuft als root nach der Installation/dem Update):
#  - benötigte Pakete installieren (rtl_433, mosquitto-clients, python3)
#  - DVB-Kernelmodule für RTL-SDR-Sticks sperren
#  - systemd-Dienst und sudo-Rechte für die Weboberfläche anlegen
PLUGIN="sdrlox2"
SERVICE="$PLUGIN"
BINDIR="/opt/loxberry/bin/plugins/$PLUGIN"
export DEBIAN_FRONTEND=noninteractive

echo "<INFO> Prüfe benötigte Pakete ..."
need=""
command -v rtl_433        >/dev/null 2>&1 || need="$need rtl-433"
command -v mosquitto_pub  >/dev/null 2>&1 || need="$need mosquitto-clients"
command -v python3        >/dev/null 2>&1 || need="$need python3"
if [ -n "$need" ]; then
    echo "<INFO> Installiere:$need"
    apt-get update -qq >/dev/null 2>&1 || echo "<WARNING> apt-get update fehlgeschlagen, versuche trotzdem die Installation."
    # shellcheck disable=SC2086
    if apt-get install -y -qq $need >/dev/null 2>&1; then
        echo "<OK> Pakete installiert."
    else
        echo "<WARNING> Paketinstallation fehlgeschlagen. Bitte manuell ausführen: sudo apt-get install$need"
    fi
else
    echo "<OK> Alle benötigten Programme sind vorhanden."
fi
command -v rtl_433 >/dev/null 2>&1 || echo "<WARNING> rtl_433 ist nicht installiert - der Dienst startet erst, wenn es vorhanden ist."

# Skripte ausführbar machen
chmod 755 "$BINDIR/run_service.sh" "$BINDIR/forward.py" 2>/dev/null

# DVB-Treiber sperren, damit rtl_433 den Stick öffnen kann
BL="/etc/modprobe.d/${PLUGIN}-blacklist.conf"
if [ ! -f "$BL" ]; then
    printf 'blacklist dvb_usb_rtl28xxu\nblacklist rtl2832\nblacklist rtl2830\nblacklist rtl2832_sdr\n' > "$BL"
    modprobe -r dvb_usb_rtl28xxu rtl2832 rtl2830 rtl2832_sdr >/dev/null 2>&1
    echo "<OK> DVB-Treiber für RTL-SDR gesperrt (Stick ggf. einmal abziehen und neu einstecken)."
fi

# systemd-Dienst
cat > "/etc/systemd/system/${SERVICE}.service" <<EOF
[Unit]
Description=Radioscanner: rtl_433 nach MQTT
After=network.target

[Service]
Type=simple
ExecStart=$BINDIR/run_service.sh
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
echo "<OK> Dienst ${SERVICE} angelegt."

# sudo-Rechte, damit die Weboberfläche den Dienst steuern kann
SUDO_TMP="$(mktemp)"
{
    for sc in /usr/bin/systemctl /bin/systemctl; do
        for act in start stop restart enable disable; do
            echo "loxberry ALL=(root) NOPASSWD: $sc $act $SERVICE"
        done
    done
    for k in /usr/bin/kill /bin/kill; do
        echo "loxberry ALL=(root) NOPASSWD: $k -TERM *, $k -KILL *"
    done
} > "$SUDO_TMP"
if visudo -cf "$SUDO_TMP" >/dev/null 2>&1; then
    install -m 440 "$SUDO_TMP" "/etc/sudoers.d/${PLUGIN}"
    echo "<OK> sudo-Rechte für die Oberfläche eingerichtet."
else
    echo "<WARNING> sudo-Regel ungültig, nicht installiert."
fi
rm -f "$SUDO_TMP"

exit 0
