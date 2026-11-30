#!/bin/sh
# netmon-smart – Festplatten-Agent für netmon
# Liest alle Platten mit smartctl aus und schickt die Werte an netmon (Reiter „Platten“).
# Läuft auf dem Rechner, in dem die Platten stecken (Linux-Server, Raspberry Pi, NAS mit SSH), per Cron.
#
#   sudo netmon-smart --install http://192.168.5.20/netmon SCHLÜSSEL   einrichten (Konfiguration, Cron, erste Meldung)
#   sudo netmon-smart                                                   jetzt melden (macht der Cron stündlich)
#   sudo netmon-smart --test                                            nur anzeigen, was gemeldet würde
#   sudo netmon-smart --uninstall                                       Cron und Konfiguration entfernen
#
# Schlafende Platten werden nicht geweckt (smartctl -n standby).
# Braucht: smartctl (Paket smartmontools) und curl oder wget. Läuft mit sh/bash/busybox.
# Eigene Geräteliste (z. B. für USB-Gehäuse, die --scan nicht erkennt) in /etc/netmon-smart.conf:
#   DEVICES="/dev/sda -d sat;/dev/sdb -d sat"

VERSION=1
CONF=/etc/netmon-smart.conf
CRON=/etc/cron.d/netmon-smart
SELF=/usr/local/bin/netmon-smart

say()  { printf '%s\n' "$*"; }
die()  { printf 'netmon-smart: %s\n' "$*" >&2; exit 1; }

SMARTCTL=$(command -v smartctl 2>/dev/null || true)
for p in /usr/sbin/smartctl /sbin/smartctl /usr/local/sbin/smartctl /opt/bin/smartctl; do
  [ -z "$SMARTCTL" ] && [ -x "$p" ] && SMARTCTL=$p
done

# ---------------------------------------------------------------
# Einrichten / Entfernen
# ---------------------------------------------------------------
if [ "${1:-}" = "--uninstall" ]; then
  rm -f "$CRON" "$CONF"
  say "Cron und Konfiguration entfernt. Das Skript selbst: rm $SELF"
  exit 0
fi

if [ "${1:-}" = "--install" ]; then
  URL=${2:-}; KEY=${3:-}; EVERY=${4:-60}
  [ -n "$URL" ] && [ -n "$KEY" ] || die "Aufruf: netmon-smart --install http://SERVER/netmon SCHLÜSSEL [Minuten: 15|30|60]"
  [ "$(id -u)" = "0" ] || die "Bitte mit sudo bzw. als root starten (smartctl braucht root)."
  if [ -z "$SMARTCTL" ] && command -v apt-get >/dev/null 2>&1; then
    say "smartmontools fehlt – wird installiert …"
    # ohne Empfehlungen: sonst zieht apt einen Mailserver für smartd mit
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends smartmontools >/dev/null || true
    SMARTCTL=$(command -v smartctl 2>/dev/null || true)
  fi
  [ -n "$SMARTCTL" ] || die "smartctl fehlt – bitte installieren (Paket smartmontools)"
  URL=${URL%/}; URL=${URL%/smart_push.php}
  umask 077
  cat > "$CONF" <<EOF
# netmon-smart – Konfiguration (nur root lesbar, enthält den Schlüssel)
URL="$URL"
KEY="$KEY"
# DEVICES="/dev/sda -d sat;/dev/sdb"
EOF
  umask 022
  # sich selbst nach /usr/local/bin kopieren, falls von woanders gestartet
  if [ "$(readlink -f "$0" 2>/dev/null || echo "$0")" != "$SELF" ] && [ -d /usr/local/bin ]; then
    cp "$0" "$SELF" && chmod 755 "$SELF"
  fi
  RUN=$SELF; [ -x "$SELF" ] || RUN=$(readlink -f "$0" 2>/dev/null || echo "$0")
  # zufällige Minute, damit nicht alle Agenten gleichzeitig melden
  M=$(awk 'BEGIN { srand(); print 1 + int(rand() * 58) }')
  case "$EVERY" in
    15) SPEC="*/15 * * * *" ;;
    30) SPEC="$((M % 30)),$((M % 30 + 30)) * * * *" ;;
    *)  SPEC="$M * * * *" ;;
  esac
  if [ -d /etc/cron.d ]; then
    cat > "$CRON" <<EOF
# netmon-smart – Festplatten-Werte an netmon melden
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
$SPEC  root  $RUN >> /var/log/netmon-smart.log 2>&1
EOF
    chmod 644 "$CRON"
    say "Cron eingerichtet: $CRON ($SPEC)"
  else
    say "Kein /etc/cron.d gefunden. Bitte von Hand in den Cron von root eintragen (crontab -e):"
    say "  $SPEC $RUN >> /var/log/netmon-smart.log 2>&1"
  fi
  say "Erste Meldung …"
  exec "$RUN"
fi

# ---------------------------------------------------------------
# Melden
# ---------------------------------------------------------------
TEST=0
[ "${1:-}" = "--test" ] && TEST=1
[ -n "$SMARTCTL" ] || die "smartctl fehlt – bitte installieren: sudo apt install smartmontools"
[ "$(id -u)" = "0" ] || die "Bitte mit sudo bzw. als root starten (smartctl braucht root)."
URL=""; KEY=""; DEVICES=""
[ -r "$CONF" ] && . "$CONF"
[ "$TEST" = 1 ] || { [ -n "$URL" ] && [ -n "$KEY" ]; } || die "Nicht eingerichtet – zuerst: netmon-smart --install URL SCHLÜSSEL"

# smartctl ab 7.0 kann JSON (-j), ältere (z. B. auf NAS) nur Text – netmon versteht beides
JSON=0
case "$("$SMARTCTL" -j --version 2>/dev/null | head -c 1)" in "{") JSON=1 ;; esac

# Geräteliste: eigene aus der Konfiguration oder smartctl --scan-open (erkennt auch die meisten USB-Gehäuse)
if [ -z "$DEVICES" ]; then
  DEVICES=$("$SMARTCTL" --scan-open 2>/dev/null | grep '^/dev/' | sed 's/ *#.*$//' | tr '\n' ';')
  [ -n "$DEVICES" ] || DEVICES=$("$SMARTCTL" --scan 2>/dev/null | grep '^/dev/' | sed 's/ *#.*$//' | tr '\n' ';')
fi
[ -n "$DEVICES" ] || die "smartctl findet keine Platten (smartctl --scan-open ist leer)"

# Text als JSON-Zeichenkette
jstr() { awk 'BEGIN { ORS = ""; print "\"" } { gsub(/\\/, "\\\\"); gsub(/"/, "\\\""); gsub(/\t/, "\\t"); gsub(/\r/, ""); gsub(/[\001-\037]/, ""); if (NR > 1) print "\\n"; print $0 } END { print "\"" }'; }

TMP=$(mktemp 2>/dev/null || echo /tmp/netmon-smart.$$)
OUT=$(mktemp 2>/dev/null || echo /tmp/netmon-smart-out.$$)
trap 'rm -f "$TMP" "$OUT"' EXIT INT TERM

HOST=$(hostname 2>/dev/null || cat /proc/sys/kernel/hostname 2>/dev/null || echo unbekannt)
SV=$("$SMARTCTL" --version 2>/dev/null | head -1 | awk '{ print $2 }')
printf '{"agent":%s,"host":%s,"smartctl":%s,"disks":[' "$VERSION" "$(printf '%s' "$HOST" | jstr)" "$(printf '%s' "$SV" | jstr)" > "$TMP"

N=0
OLDIFS=$IFS; IFS=';'
for LINE in $DEVICES; do
  IFS=$OLDIFS
  LINE=$(printf '%s' "$LINE" | sed 's/^ *//; s/ *$//')
  [ -n "$LINE" ] || continue
  DEV=${LINE%% *}
  OPTS=""; [ "$DEV" != "$LINE" ] && OPTS=${LINE#* }
  # schlafende Platten nicht wecken (gilt nur für ATA, bei NVMe wirkungslos)
  case "$LINE" in *nvme*) NOWAKE="" ;; *) NOWAKE="-n standby" ;; esac
  [ $N -gt 0 ] && printf ',' >> "$TMP"
  printf '{"dev":%s,"opts":%s,' "$(printf '%s' "$DEV" | jstr)" "$(printf '%s' "$OPTS" | jstr)" >> "$TMP"
  # Rückgabewert von smartctl ist eine Bitmaske (auch bei Warnungen ≠ 0) – ausgewertet wird die Ausgabe
  FMT=text
  if [ $JSON = 1 ]; then
    # shellcheck disable=SC2086
    "$SMARTCTL" $NOWAKE -a -j $OPTS "$DEV" > "$OUT" 2>/dev/null
    [ "$(head -c 1 "$OUT")" = "{" ] && FMT=json
  fi
  if [ $FMT = json ]; then
    printf '"json":' >> "$TMP"; cat "$OUT" >> "$TMP"; printf '}' >> "$TMP"
  else
    # shellcheck disable=SC2086
    "$SMARTCTL" $NOWAKE -a $OPTS "$DEV" > "$OUT" 2>&1
    printf '"text":%s}' "$(jstr < "$OUT")" >> "$TMP"
  fi
  N=$((N + 1))
  IFS=';'
done
IFS=$OLDIFS
printf ']}\n' >> "$TMP"

if [ "$TEST" = 1 ]; then
  cat "$TMP"
  say ""
  say "($N Platten, smartctl $SV, $( [ $JSON = 1 ] && echo JSON || echo Text ) – nichts gesendet)"
  exit 0
fi

TARGET="$URL/smart_push.php"
if command -v curl >/dev/null 2>&1; then
  RESP=$(curl -sS -m 60 -H "X-Netmon-Key: $KEY" -H 'Content-Type: application/json' --data-binary @"$TMP" "$TARGET" 2>&1)
elif command -v wget >/dev/null 2>&1; then
  RESP=$(wget -q -O - -T 60 --header="X-Netmon-Key: $KEY" --header='Content-Type: application/json' --post-file="$TMP" "$TARGET" 2>&1)
else
  die "weder curl noch wget gefunden"
fi

STAMP=$(date '+%Y-%m-%d %H:%M')
case "$RESP" in
  *'"ok":true'*)
    # kurze Zusammenfassung je Platte: dev Zustand Info
    SUM=$(printf '%s' "$RESP" | sed 's/},{/}\n{/g' | sed -n 's/.*"dev":"\([^"]*\)".*"state":"\([a-z]*\)".*"info":"\([^"]*\)".*/\1 \2 (\3)/p; s/.*"dev":"\([^"]*\)".*"skipped":"\([^"]*\)".*/\1 übersprungen (\2)/p' | sed 's#\\/#/#g' | tr '\n' ';' | sed 's/;$//; s/;/; /g')
    say "$STAMP ok – $N Platten gemeldet: $SUM" ;;
  *)
    say "$STAMP FEHLER beim Senden an $TARGET: $RESP"
    exit 1 ;;
esac
