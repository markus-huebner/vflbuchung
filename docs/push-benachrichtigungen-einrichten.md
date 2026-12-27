# Push-Benachrichtigungen einrichten

Diese Anleitung beschreibt die Servereinrichtung für Web-Push sowie die nötigen Schritte zum Freischalten und Prüfen. Push-Nachrichten werden über die Push-Dienste der Browser zugestellt; der Server benötigt dafür keine eigens geöffneten eingehenden Ports.

## Voraussetzungen

- Die Anwendung ist mit einer gültigen HTTPS-Adresse erreichbar. `localhost` ist nur für lokale Tests eine Ausnahme.
- Auf dem Server ist PHP mit cURL und OpenSSL verfügbar. Das Projekt-Dockerimage enthält diese Erweiterungen.
- Der Server kann ausgehend HTTPS-Verbindungen (TCP-Port 443) zu den Push-Diensten der Browser aufbauen.
- Der Push-Scheduler kann mit derselben Anwendungskonfiguration und Datenbank wie der Webserver laufen.

## 1. Datenbankmigration ausführen

Bei einer Aktualisierung muss ein Administrator die Migrationen in Produktion manuell ausführen, bevor die neue Push-Funktion verwendet wird. In der Anwendung findest du sie unter **Einstellungen → Datenbank**.

Bei Docker kann die Migration nach dem Build mit einem einmaligen Container ausgeführt werden:

```sh
docker compose build web
docker compose run --rm --no-deps web php -r 'require "www/vendor/autoload.php"; $config = \App\Config::fromEnvironment(); (new \App\DatabaseSetup(\App\Database::connect($config)))->migrate();'
```

In Produktion werden Migrationen nicht automatisch beim normalen Anwendungsstart ausgeführt. Einzige Ausnahme: Fehlen die Tabellen, ohne die angemeldete Benutzer die Anwendung nicht laden können, werden nur die beiden Push- und Beta-Benutzer-Migrationen nachgeholt (der Datenbankbenutzer benötigt dafür das Recht `CREATE`). Sie bleiben in der Liste als ausstehend, bis ein Administrator die Migrationen ausführt.

## 2. VAPID-Schlüsselpaar erzeugen

Das Schlüsselpaar kann auf dem Server **oder auf einem anderen Rechner** erzeugt werden. Der Rechner benötigt PHP CLI und die Projektabhängigkeit `minishlink/web-push` in `www/vendor`.

Im Projektverzeichnis ausführen:

```sh
php -r 'require "www/vendor/autoload.php"; $keys = \Minishlink\WebPush\VAPID::createVapidKeys(); echo "WEB_PUSH_PUBLIC_KEY=".$keys["publicKey"].PHP_EOL."WEB_PUSH_PRIVATE_KEY=".$keys["privateKey"].PHP_EOL;'
```

Die Ausgabe enthält den öffentlichen und den privaten Schlüssel. Beide Werte sicher auf den Server übertragen und dort eintragen. Das Schlüsselpaar dauerhaft aufbewahren und nicht bei jedem Deployment neu erzeugen. Ein Wechsel des Schlüsselpaares erfordert eine erneute Push-Aktivierung auf allen Geräten.

Alternativ kann der Befehl ausgeführt werden, während der Docker-Webcontainer läuft:

```sh
docker compose exec web php -r 'require "www/vendor/autoload.php"; $keys = \Minishlink\WebPush\VAPID::createVapidKeys(); echo "WEB_PUSH_PUBLIC_KEY=".$keys["publicKey"].PHP_EOL."WEB_PUSH_PRIVATE_KEY=".$keys["privateKey"].PHP_EOL;'
```

## 3. Konfiguration hinterlegen

Folgende Werte eintragen; als Kontaktadresse eine zum Betreiber gehörende Adresse verwenden:

```dotenv
WEB_PUSH_PUBLIC_KEY=<öffentlicher Schlüssel>
WEB_PUSH_PRIVATE_KEY=<privater Schlüssel>
WEB_PUSH_SUBJECT=mailto:admin@verein.example
```

- **Docker:** Die Werte können in der Compose-`.env` im Projektverzeichnis stehen oder in `www/config/.env`. Die Compose-`.env` wird beim Erstellen der Container an Webanwendung und Scheduler weitergegeben; `www/config/.env` ist über das gemeinsame Konfigurationsvolume verfügbar.
- **Ohne Docker:** Die Werte gehören in die geschützte Anwendungskonfiguration `www/config/.env`.

Webanwendung und Push-Scheduler müssen dasselbe Schlüsselpaar verwenden. Den privaten Schlüssel nicht ins Git-Repository einchecken. Nach Änderungen an der Compose-`.env` die Container neu erstellen:

```sh
docker compose up --build -d web push-scheduler
```

## 4. Push-Scheduler einrichten

Der Scheduler verarbeitet vorgemerkte Push-Nachrichten und soll jede Minute laufen.

**Docker:** Der Dienst `push-scheduler` ist in `docker-compose.yml` bereits für minütliche Läufe eingerichtet. Nach der Konfiguration kann er mit dem obigen Compose-Befehl erstellt oder aktualisiert werden.

**Ohne Docker:** Einen Cronjob einrichten und PHP-Binary sowie Pfade an die Installation anpassen:

```cron
* * * * * /usr/bin/php /pfad/zur/installation/www/scripts/push-scheduler.php >> /pfad/zu/push-scheduler.log 2>&1
```

Der Cronjob-Benutzer benötigt Schreibzugriff auf `www/config`, damit der Scheduler seine Sperrdatei anlegen kann. Außerdem muss GNU `timeout` aus Coreutils im `PATH` des Cronjobs verfügbar sein. Der Scheduler protokolliert Fehler und beendet den Lauf mit einem Fehlerstatus. Den Scheduler nicht zusätzlich direkt über `push-notifications.php` starten.

## 5. Konten und Geräte freischalten

1. Ein Administrator markiert das Konto in der Benutzerverwaltung als **Beta-Benutzer**.
2. Der Benutzer öffnet im Benutzermenü **Push-Benachrichtigungen** auf dem gewünschten Gerät und wählt **Push auf diesem Gerät aktivieren**.
3. Der Benutzer erlaubt Push-Benachrichtigungen im Browser.

Die Gerätefreigabe erfolgt pro Gerät. Der Button und der Status zeigen, ob das aktuelle Gerät für das angemeldete Konto registriert ist; eine fehlende Browserberechtigung wird zusätzlich angezeigt. Die Kontoeinstellung gilt unabhängig davon für alle Geräte. Auf iPhones ab iOS 16.4 muss die Website zuerst über **Zum Home-Bildschirm** hinzugefügt und anschließend von dort geöffnet werden.

Unter **Registrierte Geräte und Browser** lassen sich die Geräte des eigenen Kontos einzeln entfernen. Dabei werden auch deren vorgemerkte Push-Nachrichten verworfen; bereits an einen Push-Dienst übergebene Nachrichten können noch ankommen. Die Browserberechtigung auf anderen Geräten bleibt bestehen. Neue Einträge zeigen, soweit erkennbar, Browser und Betriebssystem sowie den Registrierungszeitpunkt. Vor dem Update registrierte Geräte bleiben erhalten, haben aber zunächst keine Gerätebezeichnung und kein Registrierungsdatum; nach erneuter Aktivierung werden diese Angaben erfasst.

Wird die Beta-Markierung eines Kontos entfernt, werden ausstehende Nachrichten verworfen und neue nicht mehr versendet. Gerätefreigaben bleiben bei einer späteren erneuten Freischaltung erhalten.

## 6. Funktion prüfen

Nach Aktivierung eine Aktion auslösen, die eine Push-Benachrichtigung erzeugt, und anschließend den Output beziehungsweise das Log des Push-Schedulers prüfen. Push-Nachrichten werden unabhängig von E-Mails vorgemerkt und beim nächsten Scheduler-Lauf verarbeitet. Fehlgeschlagene Übertragungen werden bis zum Terminbeginn erneut versucht; abgelaufene Geräteabos werden gelöscht.

Eine erfolgreiche Übergabe im Scheduler-Log bestätigt nur, dass der Push-Dienst die Nachricht angenommen hat. Sie garantiert nicht, dass die Nachricht auf dem Gerät angezeigt wurde. Die Nachricht nennt die Art des Ereignisses, Kategorie, Termin und Ressource beziehungsweise die Änderungen (alt → neu); diese Angaben können auch auf dem Sperrbildschirm erscheinen. Interne Notizen, Begründungen und Namen der Anfragenden werden nicht übertragen. Ein Tipp auf die Nachricht meldet wie ein E-Mail-Link ohne Passwort als Empfänger an (auch wenn gerade ein anderer Benutzer angemeldet ist) und öffnet den Termin oder die Buchungsanfrage. Der Link ist fünf Tage gültig. Wer Zugriff auf das Gerät hat, kann so das Empfängerkonto öffnen.

## Fehlerprüfung

- **Push ist noch nicht eingerichtet:** Prüfen, ob öffentlicher Schlüssel, privater Schlüssel und `WEB_PUSH_SUBJECT` gesetzt sind und von Webanwendung sowie Scheduler gelesen werden.
- **Keine Verarbeitung:** Prüfen, ob der minütliche Scheduler läuft und ob der Cronjob auf das korrekte PHP-Binary und Skript zeigt.
- **Scheduler kann nicht starten:** Schreibrechte für `www/config` und Verfügbarkeit von GNU `timeout` im `PATH` prüfen.
- **Übertragungsfehler:** Server-Ausgangsverbindungen über TCP 443, PHP-cURL/OpenSSL, das Schlüsselpaar und die Scheduler-Logs prüfen.
- **Gerät empfängt nichts:** HTTPS, Browser-Berechtigung, Beta-Freigabe des Kontos und die Geräteaktivierung im Profil prüfen.
