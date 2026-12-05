#!/bin/bash
# LoxBerry postinstall: Ordner anlegen. Argumente: $1 Temp-Datei, $2 Plugin-Name, $3 Plugin-Ordner
PFOLDER="$3"
mkdir -p "/opt/loxberry/config/plugins/${PFOLDER}" "/opt/loxberry/data/plugins/${PFOLDER}"
echo "<OK> Ordner angelegt."
exit 0
