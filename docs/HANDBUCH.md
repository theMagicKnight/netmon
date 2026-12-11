# netmon – Handbuch

Stand: Version 1.22 · Dezember 2026

netmon zeigt dir dein Heimnetz auf einen Blick: welche Geräte da sind, wo sie hängen, wie schnell die Leitungen
laufen, was der Internetanschluss leistet – und lässt dich Switches, Router und Access Points direkt abfragen und
steuern. Es läuft auf jedem kleinen Linux-Rechner mit Apache, PHP und MariaDB, z. B. einem Raspberry Pi.

![Netzwerk-Baum](tree.png)

*Alle Bilder zeigen ein Demo-Netz mit erfundenen Geräten.*

---

## Inhalt

1. [Überblick](#1-überblick)
2. [Installation](#2-installation)
3. [Aktualisieren](#3-aktualisieren)
4. [Erste Schritte](#4-erste-schritte)
5. [Die Oberfläche](#5-die-oberfläche)
6. [Geräte abfragen (Treiber)](#6-geräte-abfragen-treiber)
7. [Steuern: LEDs, Ports, Router, einfache Ansicht](#7-steuern-leds-ports-router-einfache-ansicht)
8. [Festplatten überwachen (SMART)](#8-festplatten-überwachen-smart)
9. [Fernzugriff mit Tailscale](#9-fernzugriff-mit-tailscale)
10. [Empfehlung: IP-Plan fürs Heimnetz](#10-empfehlung-ip-plan-fürs-heimnetz)
11. [Einstellungen](#11-einstellungen)
12. [Befehle für die Kommandozeile](#12-befehle-für-die-kommandozeile)
13. [Fehlersuche](#13-fehlersuche)
14. [Technik: Aufbau, Dateien, Datenbank](#14-technik-aufbau-dateien-datenbank)
15. [Neue Geräte anlernen](#15-neue-geräte-anlernen)
16. [Quellen und Danksagung](#16-quellen-und-danksagung)

---

## 1. Überblick

| Bereich | Was netmon macht |
|---|---|
| **Netzwerkscan** | findet alle Geräte im Subnetz (nmap), merkt sich Name, Hersteller, IP, erstmals/zuletzt gesehen; erkennt neue Geräte, offline/online, IP-Wechsel |
| **Ansichten** | Baum (wer hängt wo), Liste, Räume (Grundriss mit Leitungen zwischen Räumen), Kabel (Router und Switches von vorn, Kabel von Port zu Port) |
| **Leitungen** | Tempo jeder Kabelverbindung farbig: 10M rot · 100M gelb · 1G grün · 2,5G+ blau · unbekannt grau |
| **Switches** | Port-Status, Tempo, Beschreibung, Datenrate, Fehlerzähler, Kabeltest, Einstellungs-Check, Verlauf + Live |
| **Router** | FRITZ!Box: DSL-Sync, Störabstand, CRC, Internet-Rate · Speedport: DSL-Sync, LAN-Buchsen, WLAN-Geräte, öffentliche IP |
| **WLAN** | Access Points, Repeater und Router melden ihre Clients mit Signal – netmon hängt die Geräte automatisch an den richtigen AP; Repeater, die Geräte hinter ihrer eigenen MAC verstecken, erkennt es selbst |
| **Speedtest** | regelmäßige Messung (LibreSpeed oder Ookla), Verlauf als Diagramm |
| **Steuern** | Switch-LEDs an/aus (auch nach Zeitplan), Ports sperren/freigeben (mit Schutz für Uplinks), WLAN und Gäste-WLAN von Speedport und TP-Link schalten, Internet neu verbinden |
| **Einfache Ansicht** | für alle ohne Technik-Kenntnisse: Internet-Ampel, große Knöpfe, vor dem Sperren steht da, wer dann kein Netz mehr hat |
| **Benutzer** | Admin, Familie (ansehen + sperren), Betrachter (nur ansehen); jeder startet in seiner Ansicht |
| **Fernzugriff** | über Tailscale ohne Portfreigabe – oder aus dem Internet mit eigener Adresse, HTTPS und Login-Sperre |

---

## 2. Installation

### Voraussetzungen

- Debian, Ubuntu, Linux Mint oder Raspberry Pi OS
- Apache, PHP ≥ 8.0 mit `pdo_mysql`, `curl`, `mbstring`, `xml`, dazu MariaDB/MySQL und `nmap`
- Für TP-Link-Access-Points zusätzlich Python 3 (siehe [6.4](#64-tp-link-archer--deco-access-points))

`install.sh` prüft das alles und installiert nur, was fehlt.

### Mit dem Installationsskript (empfohlen)

```bash
git clone https://github.com/theMagicKnight/netmon.git
cd netmon
sudo bash install.sh
```

Das Skript

1. prüft Apache, PHP (+ Erweiterungen), MariaDB, nmap und installiert Fehlendes,
2. kopiert die Web-App nach `/var/www/html/netmon`,
3. legt Datenbank `netmon`, Benutzer und `config.php` an (zufälliges Passwort),
4. richtet den Zeitplan ein (`/etc/cron.d/netmon`, jede Minute),
5. macht einen ersten Scan und zeigt die Adresse, z. B. `http://192.168.2.203/netmon/`.

Beim ersten Aufruf legst du dort dein Admin-Konto an.

**Optionen**

| Option | Wirkung |
|---|---|
| `--subnet 192.168.2.0/24` | Subnetz vorgeben (sonst automatisch erkannt) |
| `--web /var/www/html/netmon` | anderer Zielordner |
| `--no-speedtest` | Speedtest zunächst aus |
| `--speedtest-every 60` | Speedtest-Intervall in Minuten (10, 15, 20, 30, 60, 120, 180, 360, 720, 1440) |
| `--speedtest-tool ookla` | Speedtest-Programm: `librespeed` (Standard) oder `ookla` |
| `--zones sql/zones-beispiel.sql` | Beispiel-Bereiche einspielen |
| `--with-tailscale` | Fernzugriff einrichten (siehe [Kapitel 9](#9-fernzugriff-mit-tailscale)) |
| `--with-internet` | netmon aus dem Internet erreichbar machen: Strato-DynDNS + HTTPS (siehe [9.4](#94-ohne-tailscale-aus-dem-internet-dyndns--https)) |

### Von Hand (FTP + phpMyAdmin)

1. Ordner `netmon/` nach `/var/www/html/` hochladen.
2. In phpMyAdmin Datenbank `netmon` anlegen, Benutzer berechtigen, `sql/schema.sql` importieren.
3. `config.example.php` als `config.php` kopieren, Datenbank-Zugang eintragen.
4. Programme: `sudo apt install nmap php-cli php-mysql php-xml php-mbstring php-curl`
5. Zeitplan:
   ```bash
   echo '* * * * * root /usr/bin/php /var/www/html/netmon/collector/tick.php >> /var/log/netmon-tick.log 2>&1' | sudo tee /etc/cron.d/netmon
   ```
6. `http://<server>/netmon/` aufrufen. Stimmt etwas nicht (config.php, Datenbank), sagt die Anmeldeseite es direkt.

---

## 3. Aktualisieren

```bash
cd ~/netmon && git pull && sudo bash install.sh
```

- Daten, Einstellungen und `config.php` bleiben erhalten.
- Neue Tabellen/Spalten ergänzt netmon selbst (Datenbank-Version steht in `settings.schema_version`).
- Die Oberfläche holt sich nach einem Update die neuen Dateien von selbst (seit 1.22). Sieht trotzdem etwas alt aus:
  im Browser einmal **Strg + F5**.
- Vorher ein Backup schadet nie:
  ```bash
  sudo mysqldump -u root -p netmon > ~/netmon-backup-$(date +%F).sql
  ```

**Mit dem ZIP-Paket statt git:** Jede Version gibt es als ZIP bei den [Releases](https://github.com/theMagicKnight/netmon/releases) auf GitHub
(unter *Assets*). Das ZIP **komplett** über den bisherigen Ordner entpacken, sodass `install.sh`, `sql/`,
`docs/` und der Ordner `netmon/` wieder nebeneinander liegen. Nicht nur den Ordner `netmon/` kopieren und nicht seinen
Inhalt eine Ebene höher – sonst findet `install.sh` die neuen Dateien nicht. Prüfen: `cat VERSION` zeigt die neue Version.

Wer von Hand installiert hat: Ordner `netmon/` erneut hochladen – im Paket ist nie eine `config.php`.
Für Datenbank-Änderungen von Hand liegen `sql/migrate-vN.sql` bei (sonst macht netmon das selbst).

---

## 4. Erste Schritte

1. **Einstellungen → Netzwerkscan:** Subnetz prüfen (z. B. `192.168.2.0/24`), Scan-Intervall wählen.
2. **Router eintragen:** Router öffnen → Einstellungen → Typ „Router“ → Treiber wählen
   (FRITZ!Box, Speedport – beim Speedport ist das Gerätepasswort freiwillig, nur zum Schalten nötig) → „Verbinden & abfragen“.
3. **Switches eintragen:** je Switch Typ „Switch“, Treiber (oder „automatisch“), Passwort der Weboberfläche,
   **Uplink-Port** (der Port Richtung Router).
4. **Access Points:** Typ „Access Point“, Treiber + Passwort – dann hängen die WLAN-Geräte automatisch darunter.
5. **Baum aufbauen:** bei jedem Gerät „Hängt an“ (Switch/AP) und ggf. Port eintragen.
   Schneller geht's mit **Port-Beschreibungen**: am Switch je Port den Gerätenamen eintragen – netmon schlägt
   die Verbindung im Switch-Dialog vor, ein Klick verbindet.
6. **Räume:** Feld „Raum / Ort“ füllen – die Raumansicht ordnet Geräte und Leitungen danach.
7. **Geräte ohne IP** (unmanaged Switch, Patchfeld, Powerline-Adapter): unter Geräte → „Gerät ohne IP“ anlegen
   und wie einen Switch einhängen.
8. **Für die Familie:** Einstellungen → Benutzer → neuer Benutzer mit Rolle „Familie“ und Ansicht „Einfach“; dazu die
   wichtigsten Anschlüsse anheften (Switch → Port-Liste → ☆ Schnellzugriff), siehe [7.3](#73-einfache-ansicht-schnellzugriff).

---

## 5. Die Oberfläche

### 5.1 Netzwerk – Baum, Liste, Räume

- **Baum:** Router links, alles andere nach rechts verzweigt. Zweige lassen sich zuklappen.
  Fährst du mit der Maus über eine Leitung, steht da Port ↔ Port, Tempo, Datenrate, Kabeltest bzw. WLAN-Signal.
- **Farben der Leitungen** (Legende über dem Baum):

  | Farbe | Tempo |
  |---|---|
  | rot | 10 Mbit/s – meist Gerät im Standby oder Kabelproblem |
  | gelb | 100 Mbit/s – altes Gerät (Pi 3, Fernseher) oder 4-adriges Kabel |
  | grün | 1 Gbit/s |
  | blau | 2,5 Gbit/s und mehr |
  | grau | unbekannt (WLAN, Gerät ohne Port-Abfrage) |
  | gestrichelt | Gerät offline |

- **WLAN des Routers:** Geräte im WLAN von Speedport/FRITZ!Box hängen an einem eigenen Knoten „WLAN“ unter dem
  Router – zuklappbar.
- **Lange offline:** Geräte, die länger als eingestellt offline sind (Standard 3 Tage), werden ausgeblendet.
  Neben „Nur online“ steht dann „N ausgeblendet“ – ein Klick zeigt sie wieder. Sie bleiben gespeichert und erscheinen
  von selbst wieder, sobald sie online sind. Geräte, an denen etwas hängt, bleiben immer sichtbar.
- **Liste:** alle Geräte untereinander, zum Suchen und Durchsehen.
- **Räume:** Raumkarten mit ihren Geräten, Leitungen zwischen den Räumen (Farbe = langsamster Port der Strecke).
  „Anordnen“ verschiebt die Karten.

![Räume](rooms.png)

- **Kabel:** Router und Switches **von vorn**, untereinander wie im Netzwerkschrank. Die Kabel laufen vom Port am
  oberen Gerät zum Uplink-Port des Switches darunter (Farbe = Tempo, gestrichelt = offline); Kabel, die einen Switch
  überspringen, laufen links durch die „Kabelrinne“. Über jeder Buchse steht das Gerät, das dort hängt (Symbol und
  Name), gesperrte Ports sind rot umrandet. Ein Klick öffnet das Gerät. Kabelgeräte ohne Port-Angabe stehen unter „ohne Port“ (Hinweis: Port nachtragen); WLAN-Geräte erscheinen hier nicht – die Ansicht zeigt nur, was im Schrank steckt.
  Am Handy seitlich wischen.
  - **Kabel berühren** (Maus darüber): von wo nach wo, Port ↔ Port, Tempo und Datenrate – wie im Baum.
  - **Kabel-Stil** oben links: „Kabelrinne“ (eckig; liegt ein Gerät im Weg, läuft das Kabel links außen durch die Rinne)
    , „Geschwungen“ (Bögen wie Patchkabel) oder **„Echt“**: Stecker stecken in den Buchsen, die Kabel liegen vorn – wie im
    echten Schrank mal straff (zu kurz), mal locker durchhängend, mal mit Schlaufe (zu lang). Jedes Kabel behält seinen
    Charakter. Hat ein Port Link, aber kein bekanntes Gerät, hängt das Kabel einfach nach unten weg. Die Wahl merkt sich der Browser.
  - **Anordnen** (Admin, am PC): Geräte am Namen unten greifen und frei verschieben – z. B. Haus 1 links, Haus 2 rechts.
    „Fertig“ speichert für alle, „Automatisch anordnen“ stellt wieder untereinander. Die Kabel suchen sich selbst einen
    freien Weg.

![Kabel](rack.png)

### 5.2 Gerätedialog

Klick auf ein Gerät öffnet den Dialog:

- **Übersicht:** IP, MAC, Hersteller, erstmals/zuletzt; bei Switches die Frontansicht mit allen Buchsen, Modell,
  Firmware, Einstellungs-Check und die **Port-Liste**. Je Port: wer dran hängt, Tempo, Datenrate und die Knöpfe
  🔒 Sperren · ☆ Schnellzugriff · ⌁ Kabeltest (am PC rechts in der Zeile, am Handy darunter).
- **Verkehr / Auslastung / Internet & DSL:** Verlauf 1 Std., 24 Std., 7 Tage und **Live**
  (Switch alle 5 s, Access Point alle 10 s; pausiert nach 10 Minuten).
- Bei **Routern und Access Points**, die schalten können (Speedport mit Gerätepasswort, TP-Link Archer/Deco):
  Knöpfe für WLAN, Gäste-WLAN (TP-Link auch IoT-Netz), neu verbinden (Speedport) und neu starten.
- **Einstellungen:** Name, Typ, Raum, Hängt an, Port, Notizen, Treiber, Passwort, Uplink-Port, Analyse-Paket.
- **Löschen** (nur bei Geräten, die offline sind): netmon zeigt vorher, was mit verloren geht – Platten-Abfrage,
  Zugang zur Weboberfläche, Belegungsverlauf, Ereignisse, Geräte, die daran hängen.

**Neue MAC-Adresse – Übertragen statt Löschen.** Netmon erkennt Geräte an der MAC. Steckt das Kabel an einem anderen
LAN-Anschluss (z. B. bei einer NAS mit zwei Buchsen), bekommt ein Gerät eine neue Netzwerkkarte oder nach einem Reset
eine neue MAC, steht es als **neuer Eintrag** in der Liste und der alte ist offline. Dann beim alten Eintrag auf
**Löschen** und im Dialog unter **Übertragen auf** den neuen wählen (netmon schlägt den Eintrag mit derselben IP vor).
netmon zieht Name, Typ, Raum, Notizen, Hängt an, Treiber-Zugang, Platten-Abfrage (Agent oder SSH), die Platten mit
ihrem Verlauf, den Belegungsverlauf, die Ereignisse und die Geräte, die daran hängen, auf den neuen Eintrag um.
Was beim neuen Eintrag schon eingetragen ist, bleibt. Erst dann wird der alte gelöscht.

**Nur löschen:** Platten des Geräts bleiben mit ihrem Verlauf als *ausgemustert* erhalten (Reiter Platten →
Ausgemusterte → „ohne Gerät (gelöscht)“). Meldet sich eine davon später an einem anderen Gerät – gleiches Modell und
gleiche Seriennummer –, hängt netmon sie dort mit ihrem ganzen Verlauf wieder an.

![Löschen oder übertragen](transfer.png)

| Switch mit Port-Liste | Verkehr eines Switches | Access Point |
|---|---|---|
| ![Switch](switch.png) | ![Verkehr](traffic.png) | ![Access Point](ap.png) |

### 5.3 Speedtest, Ereignisse, Geräte

- **Speedtest:** Download, Upload, Ping als Verlauf; fehlgeschlagene Tests erscheinen als Lücke.
  Gemessen wird mit **LibreSpeed** (Standard) oder **Ookla**. Ookla sperrt die kostenlose CLI bei häufigen Tests
  („Limit reached: Too many requests“) für Stunden bis Tage – netmon misst mit Ookla deshalb höchstens stündlich.
  LibreSpeed kennt keine Sperren. Paketverlust misst nur Ookla.
  LibreSpeed sucht sich ohne Vorgabe bei jedem Test den Server mit dem besten Ping – die Werte schwanken dann etwas.
  Gleichmäßiger wird es mit einem festen Server unter *Einstellungen → LibreSpeed-Server*: Nummer aus
  `librespeed-cli --list`, z. B. 50 = Frankfurt (Clouvider); 0 = automatisch.
- **Ereignisse:** neu, offline, wieder online, IP-Wechsel, Port-Änderungen (Link da/weg, Tempo, gesperrt/freigegeben),
  DSL-Neusynchronisation, Festplatten (Fehlerzähler steigt, zu warm, Speicher fast voll, Agent stumm).
- **Platten:** Festplatten aller Rechner (per Agent oder SSH), nach Gerät oder als Liste, mit Ampel und Belegung – siehe [Kapitel 8](#8-festplatten-überwachen-smart).
- **Geräte:** Tabelle aller Geräte, filterbar.

| Internet & DSL (FRITZ!Box) | Speedtest |
|---|---|
| ![DSL](dsl.png) | ![Speedtest](speed.png) |

### 5.4 Hell/Dunkel, Handy

Mond/Sonne oben schaltet das Design um. netmon läuft auch als „App“ auf dem Handy: im Browser
„Zum Startbildschirm hinzufügen“. Langer Druck auf das Symbol bietet „Schnellzugriff“ (die einfache Ansicht) an.

| Hell | Handy |
|---|---|
| ![Liste, hell](list-light.png) | ![Handy](mobile.png) |

> Samsung Internet: Ist dort „Dunkler Modus für Websites“ an, färbt der Browser die Seite selbst um.
> netmon meldet seit 1.6.2, dass es das selbst kann – sollten die Beschriftungen im Baum trotzdem weiße Balken haben,
> den Dunkelmodus des Browsers für netmon ausschalten.

---

## 6. Geräte abfragen (Treiber)

Treiber lesen die Weboberfläche bzw. Schnittstelle eines Geräts. Einrichten: Gerät öffnen → Einstellungen →
Treiber (oder „automatisch erkennen“) → Passwort → **Verbinden & abfragen**. Der Zugang wird erst nach
erfolgreicher Abfrage gespeichert.

### 6.1 Übersicht

| Treiber | Modelle | Liest | Steuert | Stand |
|---|---|---|---|---|
| Netgear Plus | GS105E/v2, GS108E v3, GS305E, GS308E (alte Oberfläche) | Ports, Tempo, Beschreibung, Datenrate, CRC, Check | Ports sperren, Kabeltest | im Einsatz |
| Netgear Plus, neue Oberfläche | GS308E v4, GS108E v4, GS30xEP | dto. | Ports sperren, LEDs, Kabeltest | im Einsatz |
| Netgear GS116E v2 / JGS | GS116Ev2, JGS516PE, JGS524Ev2 | Ports, Tempo, Beschreibung, Datenrate | Ports sperren | GS116Ev2 im Einsatz |
| Netgear GS316EP/EPP | GS316EP, GS316EPP | Ports, Datenrate, PoE-Summe | LEDs | gegen Beispielseiten getestet |
| TP-Link Easy Smart | TL-SG105E/108E/116E … | Ports, Tempo (keine Datenrate) | – | Entwurf |
| TP-Link Archer / Deco | Archer AX55 Pro, Archer C80 … | WLAN-Clients, CPU/Speicher, Funknetze an/aus | WLAN, Gäste-WLAN, IoT-Netz, neu starten | Lesen im Einsatz, Schalten neu |
| AVM FRITZ!Box / Repeater | 7590 u. a., FRITZ!Repeater | DSL, Internet-Rate, LAN, WLAN-Clients | – | im Einsatz |
| Telekom Speedport | Smart 3, Smart 4, Smart 4R | DSL, LAN-Buchsen, WLAN-Clients; mit Passwort auch öffentliche IP | mit Passwort: WLAN, Gäste-WLAN, neu verbinden, neu starten | im Einsatz (Smart 4R Typ A) |

### 6.2 Netgear Plus (alle Varianten)

- Passwort der Switch-Weboberfläche eintragen, Treiber „automatisch“ genügt.
- Netgear erlaubt meist nur **eine Anmeldung gleichzeitig** – bist du in der Switch-Oberfläche angemeldet,
  meldet die nächste Abfrage dich dort ab (und umgekehrt).
- **Uplink-Port** eintragen: der wird nie gesperrt und nie im Kabeltest unterbrochen.
- **Port-Beschreibungen** am Switch pflegen (Gerätename oder Name des nächsten Switches) – netmon schlägt
  daraus die Verbindungen vor.

### 6.3 FRITZ!Box und FRITZ!Repeater

1. In der FritzBox: *Heimnetz → Netzwerk → Netzwerkeinstellungen* → „Zugriff für Anwendungen zulassen“ und
   „Statusinformationen über UPnP übertragen“.
2. *System → FRITZ!Box-Benutzer:* eigenen Benutzer (z. B. `netmon`) mit Recht „FRITZ!Box Einstellungen“.
3. In netmon: Typ „Router“, Treiber „AVM FRITZ!Box / Repeater“, Benutzer + Passwort.

**Repeater:** Typ „Access Point“, Treiber „AVM FRITZ!Box / Repeater“, **Benutzer leer lassen**, nur Kennwort –
netmon ermittelt den internen Benutzer selbst. Liefert die WLAN-Clients (Signal kommt in Prozent und wird grob in dBm
umgerechnet).

**Repeater per WLAN an einem fremden Router** (z. B. FRITZ!Repeater am Speedport): Der Repeater zeigt alle Geräte hinter
sich mit **seiner eigenen MAC-Adresse**. netmon erkennt das selbst (eine MAC unter mindestens drei IPs, oder unter zwei,
wenn eine als AVM-Gerät antwortet – Geräte, die einfach zwei IPs haben, gelten nicht als Repeater), hält den Repeater
auf seiner eigenen IP und legt die Geräte dahinter getrennt an – im Baum **unter dem Repeater**. Ist der Repeater mit Kennwort
eingerichtet, kommen deren **echte MAC-Adressen** aus seiner WLAN-Liste; sonst erkennt netmon sie nur an der IP
(Hersteller „hinter Repeater“; wechselt die IP, entsteht ein neuer Eintrag). Darum: Repeater mit Kennwort einrichten und
ihm im Router eine feste IP geben.

### 6.4 TP-Link Archer / Deco (Access Points)

TP-Link verschlüsselt seine Oberfläche; netmon nutzt dafür das Python-Paket `tplinkrouterc6u`:

```bash
sudo apt install python3-venv
sudo python3 -m venv /opt/netmon-python
sudo /opt/netmon-python/bin/pip install tplinkrouterc6u
```

In `/var/www/html/netmon/config.php` im `return [ … ]`-Block ergänzen:

```php
'python' => '/opt/netmon-python/bin/python',
```

(Nicht im Home-Ordner anlegen – der Webserver darf dort nicht hinein.)
Im **AP-Modus** liefert TP-Link die Signalstärke, im **Router-Modus** (z. B. C80) nicht – dann zeigt netmon „WLAN“
und das Band. Kabel-Geräte und abgemeldete Einträge aus der Liste ignoriert netmon. Auch TP-Link erlaubt nur eine
Admin-Sitzung (Tether-App wird abgemeldet).

### 6.5 Telekom Speedport

Typ „Router“, Treiber „Telekom Speedport“ → Verbinden & abfragen. Das **Gerätepasswort ist freiwillig**:

- **Ohne Passwort** liest netmon die Statusseite `/data/Status.json` (bei Smart 3/4 verschlüsselt, netmon entschlüsselt
  sie selbst): Modell, Firmware, DSL-Status und -Sync, „Internet verbunden seit“, LAN-Buchsen mit Tempo,
  WLAN-Geräte mit Signal, WLAN und Gäste-WLAN an/aus. Internet-Rate und Störabstand stehen dort nicht drin.
- **Mit Gerätepasswort** meldet sich netmon zusätzlich an (Challenge-Verfahren wie die Weboberfläche) und kann
  **WLAN** und **Gäste-WLAN** schalten, **Internet neu verbinden** und den **Speedport neu starten**; dazu zeigt es
  die öffentlichen IP-Adressen. Die Knöpfe stehen in der Profi-Ansicht im Router-Dialog (Admin) und als Karte
  „Router“ in der einfachen Ansicht (Admin und Familie; Neustart nur Admin).

Der Speedport erlaubt nur **eine Anmeldung gleichzeitig**. Darum meldet sich netmon nur an, wenn es nötig ist –
beim Schalten, beim stündlichen Info-Abgleich und fürs Analyse-Paket. Der Abgleich jede Minute läuft ohne Anmeldung.
Ist man gerade selbst in der Speedport-Oberfläche angemeldet, kann ein Knopfdruck in netmon diese Sitzung beenden.

**Hinweis:** Geräte im WLAN eines Repeaters/Access Points sieht der Speedport als „LAN-Gerät“ – sie erscheinen erst
richtig, wenn der Repeater/AP selbst abgefragt wird.

---

## 7. Steuern: LEDs, Ports, Router, einfache Ansicht

### 7.1 Switch-LEDs

- **Einstellungen → Switch-LEDs:** zwei Uhrzeiten (aus/an), z. B. 22:00 und 06:30. Gilt für alle Switches,
  die es können (GS308Ev4/GS108Ev4/GS30xEP, GS316EP). Leer = nie. GS105Ev2 (alte Oberfläche) und GS116Ev2 haben
  keinen LED-Schalter bzw. er ist noch nicht eingebaut.
- Sofort: in der einfachen Ansicht „Lichter aus/an“ oder auf der Kommandozeile `leds.php aus|an`.

### 7.2 Ports sperren

Ein gesperrter Port ist per Software abgeschaltet – alles daran ist vom Netz getrennt, bis du ihn freigibst.
Typischer Einsatz: ein eigener Access Point fürs Kinderzimmer.

- Switch öffnen → Port-Liste → **🔒 Sperren** bzw. **🔓 Freigeben** (ohne Rückfrage). netmon wartet, bis der Switch
  den neuen Zustand meldet (ein paar Sekunden).
- Gesperrte Ports sind rot umrandet, jede Änderung steht unter Ereignisse.
- Name und übrige Einstellungen des Ports bleiben erhalten.
- Unterstützt: Netgear GS308Ev4/GS108Ev4, die älteren Plus-Switches (GS105E/v2, GS108Ev3) und GS116Ev2.

**Geschützte Ports (🛡):** Nicht sperrbar sind der Uplink-Port und jeder Port, hinter dem – auch mehrere Ebenen tief –
ein **Switch**, der **Router** oder **netmon selbst** hängt. Sonst würde sich netmon vom Netz abschneiden und könnte den
Port nicht wieder freigeben. Access Points bleiben sperrbar. Der Schutz richtet sich nach „Hängt an“/Port im Baum –
stimmt der Baum, stimmt der Schutz.

**Zeitplan per Cron**, z. B. `/etc/cron.d/netmon-kinder`:

```
0 20 * * 1-5  root  /usr/bin/php /var/www/html/netmon/collector/port.php aus 192.168.2.10 7
0 14 * * 1-5  root  /usr/bin/php /var/www/html/netmon/collector/port.php an  192.168.2.10 7
```

### 7.3 Einfache Ansicht (Schnellzugriff)

Für alle, die sich mit Netzwerken nicht auskennen – und fürs Handy. Aufruf: ⚡-Symbol in der Profi-Ansicht
(oder `…/netmon/schnell.php`). Zurück über „Profi-Ansicht“ unten. **netmon merkt sich je Benutzer die zuletzt
benutzte Ansicht** und startet beim nächsten Mal wieder darin.

- **Ampel:** „Internet läuft“ (grün, mit gemessener Geschwindigkeit), „langsam / Test fehlgeschlagen“ (gelb),
  „gestört“ (rot, Router meldet keine DSL-Verbindung).
- **Wo bin ich:** „Du bist hier mit *Handy* – über WLAN von *TP-Link C80*“ bzw. „von unterwegs“.
- **Anschlüsse** in Alltagssprache („An · 3 Geräte online“, „Gesperrt – hier gibt es kein Netz“).
  Beim Sperren erscheint zuerst, **wer danach kein Netz mehr hat** – auch die WLAN-Geräte eines Access Points
  dahinter. Hängt das eigene Gerät daran, warnt netmon deutlich: von diesem Gerät aus ließe sich der Anschluss
  danach nicht mehr freigeben.
- Geht etwas nicht, steht der Grund dabei: „geschützt“ (dahinter hängt ein Switch, der Router oder netmon),
  „Switch nicht eingerichtet“, „Switch hat sich länger nicht gemeldet“, „nur ansehen“.
- **Router & WLAN** – je Gerät eine Karte (Speedport mit Gerätepasswort, TP-Link Archer): WLAN aus/an – vorher steht da,
  wer dann kein Netz mehr hat, auch alles hinter einem Repeater –, Gäste-WLAN aus/an, beim Speedport „Internet neu verbinden“.
- **Lichter an den Switches** aus/an.
- **Was zuletzt passiert ist:** nur Sperren/Freigeben und Ausfälle von Router, Switches, Access Points.
- **Hilfe** mit den häufigsten Fragen (auch: „Ich habe mich selbst ausgesperrt“).
- **Anschlüsse hinzufügen** (Admin): Profi-Ansicht → Switch öffnen → Port-Liste → **☆ Schnellzugriff**.
  Als Name erscheint die Port-Beschreibung vom Switch – also dort z. B. „WLAN Kinderzimmer“ eintragen.

| Am PC | Am Handy, Rückfrage vor dem Sperren |
|---|---|
| ![Einfache Ansicht](simple.png) | ![Einfache Ansicht am Handy](simple-mobile.png) |

**Benutzer und Rollen** (Einstellungen → Benutzer):

| Rolle | darf | Start-Ansicht |
|---|---|---|
| Admin | alles | Profi |
| Familie | ansehen, Anschlüsse sperren/freigeben, Lichter schalten | Einfach |
| Betrachter | nur ansehen | Einfach |

Die Start-Ansicht ist nur ein Vorschlag – jeder kann umschalten.

### 7.4 Router & WLAN schalten

| Gerät | Was | Voraussetzung |
|---|---|---|
| Telekom Speedport | WLAN, Gäste-WLAN an/aus · Internet neu verbinden · neu starten | Gerätepasswort eingetragen ([6.5](#65-telekom-speedport)) |
| TP-Link Archer / Deco | WLAN, Gäste-WLAN, IoT-Netz an/aus (alle Bänder zusammen) · neu starten | Python-Helfer wie zum Lesen ([6.4](#64-tp-link-archer--deco-access-points)) |

- **Profi-Ansicht:** Knöpfe im Geräte-Dialog (nur Admin); sie zeigen nur die passende Richtung.
- **Einfache Ansicht:** je Gerät eine Karte unter „Router & WLAN“ (Admin und Familie, Neustart nur Admin). Vor dem
  WLAN-Ausschalten steht da, wer dann kein Netz mehr hat – auch alles hinter einem Repeater im WLAN.
- Jede Schaltung steht unter Ereignisse.

### 7.5 Internet für ein Gerät sperren (FritzBox)

Beispiel Drucker: Er soll im Heimnetz drucken, aber nichts nach außen senden (keine Cloud, kein „Nach-Hause-Telefonieren“,
keine ungefragten Firmware-Updates). Das erledigt die **Kindersicherung der FritzBox** – netmon schaltet sie per TR-064.

- Gerät öffnen → **Übersicht** → Zeile **Internet**: „erlaubt“ / „gesperrt“ und der Knopf **Internet sperren** bzw.
  **Internet freigeben** (Admin und Familie).
- Das Gerät bleibt **im Heimnetz erreichbar**; nur der Weg ins Internet ist zu. Jederzeit wieder freizugeben.
- In der Geräteliste steht dann **„kein Internet“** hinter dem Namen; jede Änderung steht unter Ereignisse.
- Ist das Gerät in der FritzBox über ein Kindersicherungs-Profil gesperrt, zeigt netmon das an, ändert es aber nicht.
- Vorsicht bei netmon selbst (DynDNS, Zertifikat, Speedtest) und beim eigenen PC – netmon weist darauf hin.

**Voraussetzung:** Die FritzBox ist als Router mit Benutzer und Passwort eingetragen ([6.3](#63-fritzbox-und-fritzrepeater));
der Benutzer braucht das Recht **„FRITZ!Box Einstellungen“**. Die FritzBox muss das Gerät kennen (es war schon einmal
in ihrem Heimnetz). Geht nur über die FritzBox selbst, nicht über einen Repeater, und nicht mit dem Speedport.

---

## 8. Festplatten überwachen (SMART)

Festplatten kündigen ihren Ausfall meist Wochen vorher an: Erst tauchen einzelne Sektoren auf, die sich nicht mehr
lesen lassen, dann ersetzt die Platte sie durch Reserve-Sektoren. Diese Zähler stehen in den SMART-Werten der Platte.
netmon sammelt sie im Reiter **Platten**, zeigt, wie voll die Platten sind, und meldet sich, sobald etwas steigt.

### 8.1 So funktioniert es

netmon kommt auf zwei Wegen an die Platten. Beide nutzen dasselbe Skript (`agent/netmon-smart.sh`) und liefern dieselben
Werte – du wählst je Rechner beim Hinzufügen:

| | **Agent** (der Rechner meldet) | **SSH-Abfrage** (netmon fragt) |
|---|---|---|
| Für | Linux-Server, Raspberry Pi, PC mit Linux | NAS und Geräte mit eigener Firmware: WD My Cloud, Synology … |
| Auf dem Gerät | Skript unter `/usr/local/bin`, stündlicher Cron | nichts – das Skript wird mitgeschickt, einmal ausgeführt und gelöscht |
| netmon braucht | nichts; der Rechner meldet mit eigenem Schlüssel (gespeichert nur als Prüfsumme) | SSH-Benutzer mit root-Rechten und Passwort |
| Übersteht Neustart/Reset/Firmware-Update | solange Cron und Skript bleiben | ja, solange SSH eingeschaltet ist |

Für beide gilt:

- **Schlafende Platten werden nicht geweckt.** Gefragt wird mit `smartctl -n standby`. Eine Platte im Ruhezustand
  steht dann als „schläft“ in der Liste und behält ihre letzten Werte.
- Das Skript läuft mit `sh`, `bash` und `busybox`. Es versteht die JSON-Ausgabe neuer `smartctl`-Versionen (ab 7.0) und
  die Textausgabe älterer Versionen, wie sie auf NAS-Firmware üblich sind. SATA, NVMe, SAS und die meisten USB-Gehäuse
  werden erkannt.
- Es meldet auch die **Belegung** der Dateisysteme (`df`), siehe [8.6](#86-belegung).
- Platten werden an **Modell + Seriennummer** erkannt. Baust du eine Platte in einen anderen Rechner um, behält sie
  ihren Verlauf.

### 8.2 Agent einrichten (Linux, Raspberry Pi)

1. Im Reiter **Platten** auf **+ Rechner hinzufügen** klicken (nur Admin).
2. Den Rechner wählen, **Agent auf dem Rechner** lassen und **Schlüssel erzeugen**.
3. Den angezeigten Befehl auf diesem Rechner einfügen (es gibt ihn mit `curl` und mit `wget`). Er lädt das Skript von
   netmon herunter, installiert bei Bedarf `smartmontools`, legt `/etc/netmon-smart.conf` und
   `/etc/cron.d/netmon-smart` an und meldet sofort zum ersten Mal.

Der Schlüssel wird nur in diesem Moment angezeigt. Neu erzeugen ersetzt ihn; der alte gilt dann nicht mehr.

Befehle auf dem Rechner:

| Befehl | Wirkung |
|---|---|
| `sudo netmon-smart` | jetzt melden (macht der Cron stündlich) |
| `sudo netmon-smart --test` | nur anzeigen, was gemeldet würde, nichts senden |
| `sudo netmon-smart --uninstall` | Cron und Konfiguration entfernen |

Findet `smartctl --scan-open` eine Platte nicht (manche USB-Gehäuse), trägst du die Geräte selbst in
`/etc/netmon-smart.conf` ein:

```
DEVICES="/dev/sda -d sat;/dev/sdb -d sat"
```

**Agent aktualisieren:** Ist auf einem Rechner eine ältere Version installiert, zeigt der Reiter Platten beim Rechner
einen Befehl. Er ersetzt nur das Skript; Konfiguration und Schlüssel bleiben:

```
sudo curl -fsSL http://192.168.5.20/netmon/agent/netmon-smart.sh -o /usr/local/bin/netmon-smart && sudo netmon-smart
```

### 8.3 SSH-Abfrage einrichten (NAS)

Auf Geräten mit eigener Firmware hält ein Cron oft nicht: Die WD My Cloud etwa liest `/etc/cron.d` gar nicht und
schreibt ihre Crontab jede Nacht neu. Deshalb fragt netmon solche Geräte selbst ab.

1. **SSH auf dem Gerät einschalten.** WD My Cloud: Dashboard → Einstellungen → Netzwerk → SSH, Passwort festlegen.
   Der Benutzer heißt dort `sshd` und hat root-Rechte. Bei anderen NAS einen Benutzer mit root-Rechten nehmen –
   `smartctl` braucht sie.
2. Im Reiter **Platten** auf **+ Rechner hinzufügen**, das Gerät wählen und **Abfrage per SSH** anklicken.
3. Benutzer, Passwort und – falls nicht 22 – den Port eintragen, dann **Verbinden und testen**. netmon meldet sich sofort
   an und zeigt, welche Platten und Dateisysteme es gefunden hat, oder warum es nicht geklappt hat.

Danach fragt netmon das Gerät **stündlich** ab (`collector/smart_ssh.php`, angestoßen von `tick.php`). Mit
**Jetzt abfragen** beim Gerät geht es sofort.

- **Was auf dem Gerät passiert:** netmon schreibt das Skript nach `/tmp`, führt es einmal mit `--stdout` aus, löscht es
  wieder und liest das Ergebnis. Es bleibt nichts zurück, es wird nichts installiert.
- **Passwort:** wird in der netmon-Datenbank gespeichert, wie die Passwörter der Switches. Sichtbar ist es nirgends, ändern
  kann es nur ein Admin.
- **SSH-Schlüssel des Geräts:** netmon merkt sich beim ersten Verbinden dessen Fingerabdruck (steht im Dialog). Ändert er
  sich später – etwa nach einem Reset der NAS –, fragt netmon nicht mehr ab und zeigt das an. Stimmt die Änderung,
  übernimmt **Jetzt abfragen** bzw. **Speichern und testen** den neuen Schlüssel.
- Klappt eine Abfrage nicht, steht der Grund in Rot beim Gerät (z. B. „Keine Verbindung – ist SSH eingeschaltet?“
  oder „Anmeldung abgelehnt“); nach 3 Stunden ohne Werte werden die Platten grau.
- SSH ab- und den Agenten einschalten (oder umgekehrt) geht im selben Dialog: Ein Gerät meldet immer nur auf einem Weg.

Protokoll der stündlichen Abfragen: `/var/log/netmon-smart_ssh.log`.

### 8.4 Ampel und Ereignisse

| Farbe | Bedeutung |
|---|---|
| grün | alles in Ordnung |
| gelb | ersetzte Sektoren, neue Übertragungsfehler (CRC – meist Kabel oder USB-Adapter) oder zu warm |
| rot | wartende oder unlesbare Sektoren, Selbsttest FAILED – **Daten sichern, Platte tauschen** |
| grau | keine aktuellen Werte: Agent meldet sich nicht oder SSH-Abfrage klappt nicht (Standard: seit 3 Stunden) |

Übertragungsfehler zählen nie zurück. netmon warnt deshalb nur, wenn seit der ersten Meldung neue dazugekommen sind.

Unter **Ereignisse** erscheint ein Eintrag **„Platte“**, sobald ein Fehlerzähler steigt (z. B.
„wartende Sektoren 0→5“), bei FAILED, wenn eine Platte zu warm wird, ein Dateisystem fast voll ist, eine neue Platte
auftaucht und wenn ein Gerät keine Werte mehr liefert. Mit dem Filter „Platten“ siehst du nur diese Einträge.

### 8.5 Der Reiter Platten

Oben wählst du die Ansicht:

- **Nach Gerät** – je Rechner eine Zeile, die du auf- und zuklappst (der Browser merkt sich das). Die Zeile zeigt eine
  Sammel-Ampel (die schlechteste Platte zählt), Adresse, Weg (Agent oder SSH), wann zuletzt gemeldet bzw. abgefragt
  wurde, Problemfälle und die vollsten Dateisysteme. Aufgeklappt stehen darunter die Platten des Rechners; Admins
  finden dort **Bearbeiten** und bei SSH **Jetzt abfragen**. Geräte mit Problemen stehen oben.
- **Alle Platten** – alle Karten nebeneinander, mit Filter **HDD / SSD / NVMe** und Sortierung nach Zustand,
  Temperatur, Belegung oder Name. Ob HDD oder SSD, erkennt netmon an der Drehzahl, die SMART meldet.

**Ausgemusterte** blendet ausgebaute Platten wieder ein.

| Nach Gerät | Platten-Dialog |
|---|---|
| ![Platten nach Gerät](disks.png) | ![Platten-Dialog](disk.png) |

Ein Klick auf eine Platte öffnet ihren Dialog:

- den **Verlauf** der Fehlerzähler und der Temperatur und das **Belegungs-Diagramm** (siehe [8.6](#86-belegung)),
- die komplette **Attributtabelle**, wie `smartctl` sie liefert,
- einen **eigenen Namen** (z. B. „Backup links“), damit du Platten im selben Gerät auseinanderhältst,
- den Schalter **Ausgemustert** für ausgebaute Platten: ausgeblendet, keine Warnungen mehr, der Verlauf bleibt.
  Meldet das Gerät sie wieder, bleibt sie ausgemustert, bis du den Schalter zurücknimmst.
  Ausnahme: Platten eines **gelöschten Geräts** (Gruppe „ohne Gerät“) werden automatisch wieder aktiv, sobald sie sich
  an einem anderen Gerät melden – mit ihrem Verlauf (siehe [5.2](#52-gerätedialog)).

### 8.6 Belegung

Das Skript meldet auch, wie voll jedes Dateisystem ist. Es liest dafür `df` und findet über `/sys` heraus, auf welchen
Platten ein Dateisystem liegt – auch durch RAID (`/dev/md…`) und LVM hindurch. `df` liest nur Verwaltungsdaten aus dem
Speicher und weckt keine schlafenden Platten.

- **Auf der Platte:** Unter jeder Platte steht ein Balken je Dateisystem mit Prozent und freiem Platz. Ein RAID steht bei
  **jeder beteiligten Platte**, mit dem Zusatz „Verbund (RAID) auf sda, sdb“ – bei RAID 1 liegen die Daten ja auf beiden.
- **Beim Gerät:** Dateisysteme auf Platten ohne SMART-Werte (z. B. am USB-Adapter, der SMART nicht durchreicht) stehen
  beim Gerät. Ein Klick darauf öffnet ihr Diagramm.
- **Farben:** grün, gelb ab der Grenze „Speicher fast voll ab“ (Standard 90 %), rot ab 98 %.
- **Diagramm:** belegter Platz als Fläche, die Gesamtgröße als Linie, die Grenze „fast voll“ gestrichelt. Wächst das
  Dateisystem, zeigt eine rote gestrichelte Linie die **Prognose** bis „voll“. Zeitraum wie bei den anderen Kurven:
  7 Tage, 30 Tage, 1 Jahr, alles. netmon speichert einen Wert je Dateisystem und Tag.
- **Zuwachs:** Nach einer Woche steht unter dem Balken der Zuwachs der letzten 30 Tage und, wenn es eng wird, wann das
  Dateisystem voll ist (z. B. „+63 GB/Woche · voll in ca. 19 Tagen“). Auf der Karte erscheint die Prognose, sobald es
  weniger als 6 Monate sind.
- **Ereignis „Speicher fast voll“**, sobald ein Dateisystem die Grenze überschreitet. Erneut erst, wenn es zwischendurch
  wieder 2 Prozentpunkte darunter war.

Nicht angezeigt werden kleine Dateisysteme unter 1 GB (Boot- und Systempartitionen wie `/mnt/HD_a4` der WD), `/boot`,
Snap- und Docker-Einhängungen sowie `tmpfs`.

Die Einstellungen dazu (Temperaturgrenze, Speicher fast voll, wann ein Gerät als stumm gilt, wie lange der Verlauf
bleibt) stehen im [Kapitel 11](#11-einstellungen).

---

## 9. Fernzugriff mit Tailscale

Damit erreichst du von unterwegs netmon **und** alle Geräte im Heimnetz über ihre normale IP – ohne Portfreigabe.
Der netmon-Rechner wird dabei zum **Subnet-Router** für sein Heimnetz.

### 9.1 Einrichten

1. **Tailscale-Konto** auf <https://login.tailscale.com> anlegen (privat kostenlos).
2. **Auf dem netmon-Rechner:**
   ```bash
   cd ~/netmon && sudo bash install.sh --with-tailscale
   ```
   Beim ersten Mal erscheint ein Anmelde-Link – im Browser bestätigen. Das Skript zeigt am Ende die Tailscale-IP.
3. **Route freigeben** (einmalig): <https://login.tailscale.com/admin/machines> → Rechner → „…“ →
   **Edit route settings** → Heimnetz anhaken → **Save**.
4. **Handy/Laptop:** Tailscale-App, mit demselben Konto anmelden; „Use Tailscale subnets“ an
   (Linux: `sudo tailscale up --accept-routes`).
5. **Test** mit WLAN aus: `http://<IP des netmon-Rechners>/netmon/`, Router-IP, Switch-IP.

Bei späteren Updates reicht `sudo bash install.sh` – die Tailscale-Einstellung bleibt.

### 9.2 Mehrere Standorte

Jeder Standort mit eigenem netmon + `--with-tailscale` bietet sein eigenes Netz an. Die Netze müssen
**verschieden** sein (z. B. zu Hause `192.168.5.0/24`, bei Verwandten `192.168.2.0/24`), sonst weiß Tailscale nicht,
welches `192.168.x.10` gemeint ist.

In der Admin-Konsole je Rechner nur **sein** Netz angehakt lassen. Alte, nicht mehr angebotene Routen
(rotes Ausrufezeichen, „approved but not advertised anymore“) mit **Remove** entfernen.

### 9.3 Fehlersuche Tailscale

- `tailscale status` – ist der Rechner online?
- Welche Route bietet er an? `tailscale debug prefs | grep -A3 AdvertiseRoutes`
- Nur die 100.x-Adresse geht, 192.168.x nicht → Route nicht freigegeben oder „Use Tailscale subnets“ aus.
- „ERR_NETWORK_CHANGED“ → Tailscale verbindet sich gerade neu, kurz warten.
- Firewall (`sudo ufw status`) muss Weiterleitung erlauben (bei Mint/Raspberry Pi OS meist aus).

---

### 9.4 Ohne Tailscale: aus dem Internet (DynDNS + HTTPS)

Für Leute ohne Tailscale-App: netmon ist dann unter z. B. `https://netmon.meinedomain.de/netmon/` erreichbar.
Tailscale ist sicherer (nichts ist offen) – wer beides will, kann beides.

**Vorbereiten**

1. **Strato:** Domains → Subdomain anlegen (z. B. `netmon.meinedomain.de`) → DNS → **DynDNS** einschalten und ein
   DynDNS-Passwort für *diese* Subdomain vergeben. DynDNS-Benutzer ist die Subdomain selbst.
   Ein von Hand eingetragener A-Record reicht nicht – dann meldet Strato `nohost`.
2. **Router:** Port **80** und **443** (TCP) auf den netmon-Rechner weiterleiten – für **IPv4 und IPv6**
   (Speedport: Internet → Portfreischaltung, dort auch die IPv6-Freigaben; FritzBox: Internet → Freigaben,
   beim Gerät „IPv4“ und „IPv6“ anhaken). netmon meldet beide Adressen an Strato; viele Handys nutzen zuerst IPv6.
   Ohne IPv6-Freigabe: `DD_IPV6=0` in `/etc/netmon-dyndns.conf` und bei Strato den AAAA-Eintrag löschen.

**Einrichten**

```bash
cd ~/netmon && sudo bash install.sh --with-internet
```

Das Skript fragt einmalig Name, DynDNS-Benutzer (meist der Name selbst), DynDNS-Passwort und eine E-Mail
für Let's Encrypt und

- meldet die öffentliche IP alle 5 Minuten an Strato, wenn sie sich ändert (`/usr/local/bin/netmon-dyndns`,
  Protokoll `/var/log/netmon-dyndns.log`, Zugang in `/etc/netmon-dyndns.conf`, nur für root lesbar),
- holt ein **HTTPS-Zertifikat** von Let's Encrypt (erneuert sich selbst),
- lässt von außen **nur netmon** durch – phpMyAdmin und alles andere auf dem Webserver bleiben im Heimnetz und
  über Tailscale erreichbar,
- leitet von außen immer auf HTTPS um.

**Schutz im Login:** Nach 5 falschen Passwörtern ist eine IP 15 Minuten gesperrt, von außen insgesamt höchstens
30 Fehlversuche in 15 Minuten. Im Heimnetz und über Tailscale gilt nur die Sperre je IP.
Trotzdem: **starkes Admin-Passwort** – und für Familie/Freunde lieber eigene Konten mit der Rolle „Betrachter“
(Einstellungen → Benutzer), die nur ansehen dürfen.

**Prüfen / Fehlersuche**

| Problem | Lösung |
|---|---|
| Strato meldet `badauth` | Benutzer/Passwort falsch – `/etc/netmon-dyndns.conf` korrigieren oder löschen und neu aufrufen |
| Strato meldet `nohost` | DynDNS für die Subdomain bei Strato nicht eingeschaltet |
| Zertifikat geht nicht | Port 80 nicht weitergeleitet, oder der Name zeigt noch nicht hierher – später erneut `--with-internet` |
| IP sofort neu melden | `sudo netmon-dyndns --force` |
| Von außen geht nichts, von innen schon | im Handy WLAN aus und testen; Portfreigabe im Router prüfen |

## 10. Empfehlung: IP-Plan fürs Heimnetz

Feste Infrastruktur unten, wechselnde Geräte oben – dann sagt die IP schon, was es ist, und ein Fremder mit niedriger
IP fällt sofort auf.

| Bereich | Wofür |
|---|---|
| `.1` | Router |
| `.2 – .9` | Server, Raspberry Pi (netmon) |
| `.10 – .19` | Switches |
| `.20 – .29` | Access Points, Repeater |
| `.30 – .149` | Geräte mit fester IP (Drucker, Kameras, Fernseher …) |
| `.150 – .250` | DHCP für alles andere |

- Im Router den **DHCP-Bereich** auf `.150 – .250` setzen.
- Feste Adressen am besten als **Reservierung im Router** („immer die gleiche IP“) – nicht im Gerät selbst.
- In netmon unter **Einstellungen → Bereiche** dieselbe Aufteilung anlegen.
- netmon erkennt Geräte an der **MAC-Adresse** – wechselt eine IP, bleibt die Zuordnung erhalten (Ereignis „neue IP“).
- Handys nutzen je WLAN eine zufällige MAC („private MAC“). Für eindeutige Erkennung im Handy beim Heim-WLAN
  „Geräte-MAC verwenden“ einstellen.

---

## 11. Einstellungen

| Abschnitt | Einstellung | Standard |
|---|---|---|
| Netzwerkscan | Subnetz | automatisch erkannt |
| | Scan-Intervall | 5 Minuten |
| | Offline nach | 3 verpassten Scans |
| | Offline-Geräte ausblenden nach (nie, 1–30 Tage) | 3 Tage |
| | Domain-Endung (wird vom Hostnamen abgeschnitten) | `.fritz.box` |
| Speedtest | an/aus, Programm (LibreSpeed/Ookla), LibreSpeed-Server, Intervall (10 Min. bis täglich) | an, LibreSpeed, automatisch, stündlich |
| Switch-LEDs | aus um / an um | leer (nie) |
| Festplatten | Zu warm ab | 55 °C |
| | Agent meldet sich nicht (2 Stunden bis 2 Tage) | nach 3 Stunden |
| | Speicher fast voll ab | 90 % |
| Aufbewahrung | Speedtest-Rohdaten | 30 Tage (danach Tageswerte) |
| | Ereignisse | 365 Tage |
| | Scan-Protokoll | 30 Tage |
| | Verlauf Switches & Access Points (je Minute) | 7 Tage |
| | Festplatten-Verlauf | 730 Tage (Platten und Startwerte bleiben immer) |
| Bereiche | IP-Bereiche mit Typ (Kabel, WLAN, Labor, DHCP) und übergeordnetem Gerät | – |
| Benutzer | Admin (darf alles) / Familie (ansehen + Anschlüsse sperren) / Betrachter (nur ansehen); Start-Ansicht einfach/profi | – |

---

## 12. Befehle für die Kommandozeile

Alle unter `/var/www/html/netmon/collector/`, Aufruf mit `php …` (bzw. `sudo php …`):

| Befehl | Wirkung |
|---|---|
| `tick.php` | Taktgeber (läuft per Cron jede Minute): Scan, Abfragen, Speedtest, LEDs, Aufräumen |
| `scan.php` | Netzwerkscan sofort |
| `switches.php` | alle eingerichteten Geräte sofort abfragen |
| `speedtest.php` | Speedtest sofort |
| `netmon-dyndns [--force]` | (mit `--with-internet`) öffentliche IP an Strato melden |
| `leds.php aus\|an [IP …]` | LEDs aller (oder bestimmter) Switches schalten |
| `port.php aus\|an <Switch-IP> <Port>` | Port sperren/freigeben (geschützte Ports werden abgelehnt) |
| `cleanup.php` | alte Daten löschen (läuft nachts von selbst) |

Protokolle: `/var/log/netmon-tick.log`, `/var/log/netmon-scan.log`, `/var/log/netmon-switches.log`,
`/var/log/netmon-leds.log`.

---

## 13. Fehlersuche

| Problem | Lösung |
|---|---|
| Nach Update alte Oberfläche | Browser **Strg + F5** |
| Anmeldeseite meldet Datenbankfehler | `config.php` prüfen; `mysqltest.php` in den Webordner legen und aufrufen, danach löschen |
| `install.sh`: „Access denied for user root“ | ab 1.1.1 behoben – install.sh nutzt den Zugang aus `config.php` |
| Switch: „Anmeldung fehlgeschlagen“ | Passwort prüfen; ist jemand in der Switch-Oberfläche angemeldet? abmelden |
| FritzBox: „Anmeldung fehlgeschlagen“ | TR-064 („Zugriff für Anwendungen“) an? Benutzer mit Recht „Einstellungen“? |
| TP-Link: „Python-Paket fehlt“ | [6.4](#64-tp-link-archer--deco-access-points) – venv anlegen, `config.php` ergänzen |
| Unbekanntes Modell / „Seitenaufbau unbekannt“ | Analyse-Paket erstellen ([Kapitel 15](#15-neue-geräte-anlernen)) |
| Ein Eintrag springt ständig zwischen IPs, Hostname passt nicht | Repeater mit MAC-Tarnung – ab 1.12 erkennt netmon das selbst; Repeater mit Kennwort einrichten ([6.3](#63-fritzbox-und-fritzrepeater)) |
| Verbinden: „Das ergäbe eine Schleife“ | ab 1.13.1 löst netmon das selbst; sonst beim Gerät, das falsch darunter hängt (oft der Router), „Hängt an“ leeren |
| Keine Knöpfe 🔒 Sperren beim Switch | Treiber kann es nicht (siehe [6.1](#61-übersicht)), Port ist Uplink/geschützt, oder Benutzer ist kein Admin |
| Gerät hängt im Baum falsch | „Hängt an“/Port im Gerät setzen oder Port-Beschreibung am Switch pflegen |
| WLAN-Geräte am falschen AP | Den AP/Repeater selbst abfragen lassen (Treiber + Passwort) |
| Gelbe Leitung (100M) | altes Gerät (Pi 3, TV) – normal; sonst Kabel/Stecker prüfen, Kabeltest |
| Rote Leitung (10M) | meist Gerät im Standby; sonst Kabeltest |
| LEDs/Port schalten klappt nicht | Treiber kann es? Switch-Oberfläche abmelden, nochmal |

---

## 14. Technik: Aufbau, Dateien, Datenbank

### 14.1 Ablauf

```
cron (jede Minute) → collector/tick.php
   ├─ scan.php        nmap → devices, device_events, scans
   ├─ switches.php    Treiber je Gerät → switch_ports, port_history, wifi_clients, ap_history, dev_metrics
   ├─ speedtest.php   LibreSpeed / Ookla → speedtests
   ├─ leds.php        nach Zeitplan
   ├─ smart_lib.php   Festplatten-Agenten, die sich nicht mehr melden → grau + Ereignis
   ├─ smart_ssh.php   alle 5 Min. nachsehen: NAS per SSH abfragen (je Gerät stündlich)
   └─ cleanup.php     nachts 3:30
Browser → index.php / schnell.php → api.php (JSON, Anmeldung + CSRF)
netmon-smart (Cron auf dem Rechner mit den Platten) → smart_push.php (Schlüssel) → smart_disks, smart_readings, device_events
tick.php → collector/smart_ssh.php → SSH zum NAS, netmon-smart --stdout → dieselbe Auswertung
```

Damit sich Cron und Live-Ansicht nicht gegenseitig abmelden, meldet sich netmon je Gerät immer nur einmal
gleichzeitig an (MariaDB `GET_LOCK`).

### 14.2 Dateien

```
netmon/                    → /var/www/html/netmon
  index.php                Hauptoberfläche
  schnell.php              einfache Ansicht / Schnellzugriff
  login.php, logout.php
  api.php                  JSON-Schnittstelle
  smart_push.php           nimmt die Meldungen des Festplatten-Agenten an
  agent/netmon-smart.sh    Festplatten-Skript (Agent zum Herunterladen; bei SSH schickt netmon es mit)
  collector/vendor/        phpseclib (SSH in PHP, MIT-Lizenz) – nur für die SSH-Abfrage der Platten
  db.php                   Anmeldung, Sitzung, Einstellungen
  config.php               Datenbank-Zugang (nie im Paket)
  assets/                  app.js, app.css, Bootstrap, D3, Chart.js, Schriften (alles lokal, kein CDN)
  collector/               Cron-Skripte (nur Kommandozeile, im Browser 403)
    switch_drivers.php     gemeinsame Treiber-Grundlage
    drivers/               ein Treiber je Hersteller/Oberfläche
sql/                       schema.sql, migrate-vN.sql, zones-beispiel.sql
install.sh                 Installation/Update
docs/                      Handbuch, Bilder
```

### 14.3 Datenbank (Version 16)

| Tabelle | Inhalt |
|---|---|
| `devices` | alle Geräte (MAC, IP, Name, Typ, Raum, Hängt an, Port, Treiber, Zugang, Festplatten: Agent-Schlüssel bzw. SSH-Zugang) |
| `device_events` | Ereignisse |
| `scans` | Scan-Protokoll |
| `speedtests`, `speedtests_daily` | Speedtest roh und Tageswerte |
| `zones` | IP-Bereiche |
| `users` | Benutzer (Admin/Familie/Betrachter, zuletzt benutzte Ansicht) |
| `settings` | Einstellungen (Schlüssel/Wert) |
| `switch_ports` | aktueller Port-Status je Switch (inkl. `admin_off` = gesperrt) |
| `port_history` | Datenrate je Port und Minute |
| `wifi_clients` | WLAN-Clients je AP/Router mit Signal |
| `ap_history` | CPU, Speicher, Clients je AP und Minute |
| `login_fails` | fehlgeschlagene Anmeldungen je IP (Login-Sperre) |
| `dev_metrics` | Router-Messwerte je Minute (DSL, Internet) |
| `smart_disks` | Festplatten (Modell, Seriennummer, Ampel, Attribute, Startwerte, Name, ausgemustert); `device_id` leer, wenn das Gerät gelöscht wurde |
| `smart_readings` | Festplatten-Werte je Meldung (Temperatur, Betriebsstunden, Fehlerzähler) |
| `smart_volumes` | Belegung je Dateisystem (aktuell) mit Zuordnung zur Platte |
| `smart_volume_days` | Belegung je Dateisystem und Tag (für Zuwachs und Prognose) |

### 14.4 Neue Version veröffentlichen

Für alle, die an netmon selbst arbeiten:

1. Änderungen machen und testen, dabei `VERSION` hochzählen und oben in `CHANGELOG.md` einen Abschnitt anlegen.
   Ändert sich die Datenbank: `NETMON_SCHEMA` in `collector/settings.php` erhöhen, die Änderung dort einbauen,
   `sql/schema.sql` anpassen und `sql/migrate-vN.sql` für das Einspielen von Hand dazulegen.
2. ZIP bauen: alle Dateien aus dem Repo, mit `install.sh`, `sql/`, `docs/`, `VERSION` und `netmon/` nebeneinander
   (keine `config.php`). Gebaute Pakete liegen lokal in `zips/` – der Ordner steht in `.gitignore` und kommt nicht ins Repo.
3. Mit GitHub Desktop committen und pushen (der Upload im Browser schafft keine 100 Dateien auf einmal).
4. Auf GitHub ein Release `vX.Y.Z` anlegen, den Text aus `CHANGELOG.md` übernehmen und das ZIP als Datei anhängen.
5. Auf dem Server: `cd ~/netmon && git pull && sudo bash install.sh`

---

## 15. Neue Geräte anlernen

Für ein Gerät ohne passenden Treiber:

1. Gerät öffnen → Einstellungen → Passwort eintragen → **Analyse-Paket**.
   netmon lädt alle Seiten der Weboberfläche als Textdatei (ohne Passwörter, ohne Anmelde-Anfragen).
2. Alternativ ein **HAR** aus dem Browser: Weboberfläche öffnen, **erst anmelden**, dann F12 → Netzwerk →
   die gewünschte Aktion ausführen (z. B. Clientliste öffnen, LED umschalten) → „Als HAR speichern“.
3. Datei als Issue auf GitHub anhängen.

Ein Treiber ist eine PHP-Klasse in `collector/drivers/`, die `SwitchDriver` erweitert
(`detect`, `login`, `logout`, `ports`, optional `info`, `wifiClients`, `metrics`, `stats`, `cableTest`,
`setLeds`, `setPortEnabled`, `pages`) und in `SWITCH_DRIVERS` eingetragen wird.

---

## 16. Quellen und Danksagung

- **py-netgear-plus** (foxey u. a., Apache-2.0) – Vorlage für Anmeldung und Seitenaufbau mehrerer Netgear-Treiber,
  Beispielseiten zum Testen. Kein Code übernommen.
- **tplinkrouterc6u** (AlexandrErohin) – Bibliothek für TP-Link-Access-Points.
- **hass_tplink_easy_smart** (Vladimir Makeev, MIT) – Vorlage für „TP-Link Easy Smart“.
- **smrt** (pklaus, rgl; GPL) – Protokollbeschreibung, nur zum Nachlesen.
- **AVM TR-064** – Schnittstelle des FritzBox-/Repeater-Treibers.
- **dsl-monitoring** (aaronk6) – Entschlüsselung der Speedport-`Status.json`.
- **speedport-api** (Andre0512, MIT) – Vorlage für Anmeldung und Schalten beim Speedport (in PHP nachgebaut).
- Mitgeliefert: Bootstrap 5.3 (MIT), D3 (ISC), Chart.js (MIT), DM Sans / DM Serif Display (SIL OFL 1.1).

Jede Treiberdatei nennt ihre Quellen im Kopf. Lizenz von netmon: MIT.
