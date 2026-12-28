# Platz- und Busbelegung

Responsives Buchungssystem für Fußballplätze, Kabinen und Vereinsbus. Öffentliche Besucher sehen bestätigte Buchungen und offene Buchungsanfragen ohne Anmeldung; interne Benutzer melden sich für Anfragen und Verwaltung an.

Die [Online-Anleitungen](docs/bedienungsanleitung/README.md) sind in drei eigene Seiten aufgeteilt: [Registrierungsprozess](http://localhost:8100/anleitung/registrierung/), [Anleitung für Trainer](http://localhost:8100/anleitung/trainer/) und [Anleitung für Verwalter/Admins](http://localhost:8100/anleitung/verwalter-admin/). Die Registrierungsanleitung ist außerdem im Registrierungsformular verlinkt.

## Lokal mit Docker starten

1. Optional: Lege eine lokale Konfiguration an, um die Docker-Standardwerte zu überschreiben:

   ```powershell
   Copy-Item .env.example .env
   ```

2. Baue und starte die Anwendung:

   ```powershell
   docker compose up --build -d
   ```

   Den Webcontainer kannst du später mit folgendem Befehl neu starten:

   ```powershell
   docker compose restart web
   ```

3. Öffne [http://localhost:8100](http://localhost:8100). Wenn die Datenbank nicht erreichbar ist, öffnet sich zuerst ein Verbindungsassistent. Er erfasst Anwendungs- und Mail-Absenderdaten sowie Host, Port, Datenbankname und Zugangsdaten eines bereits angelegten MySQL-Datenbankbenutzers. Ein Root-Passwort wird nicht abgefragt. Nach einem erfolgreichen Verbindungstest kannst du die Angaben prüfen oder korrigieren und anschließend geschützt speichern. Die Einstellungen bleiben in einem separaten Docker-Volume erhalten. Bei einer leeren Datenbank öffnet sich danach die Einrichtung von Schema und erstem Administratorkonto; dafür ist kein Setup-Schlüssel erforderlich. Ein erkanntes aktuelles Datenbankschema wird nicht automatisch verändert; bei vorhandenen Anwendungstabellen kannst du die Daten behalten oder nach ausdrücklicher Bestätigung alle Anwendungstabellen neu anlegen lassen.

Die lokale Oberfläche läuft auf Port `8100`; phpMyAdmin ist unter `http://localhost:8101` und Mailpit unter `http://localhost:8103` erreichbar. MySQL ist auf Host-Port `8102` erreichbar. E-Mails werden lokal abgefangen und nicht an echte Empfänger versendet. Der Container `notification-scheduler` startet den E-Mail-Scheduler alle zehn Minuten; `push-scheduler` startet den Push-Scheduler jede Minute. Beide starten auch beim Containerstart. Dauert ein Lauf länger als das jeweilige Intervall, erfolgt der nächste Start zum nächsten passenden Zeitraster nach seinem Ende. Der E-Mail-Scheduler verarbeitet auch die Sammelmails zu den eingestellten Uhrzeiten (standardmäßig ab 16:00 Uhr) und löscht abgelaufene Anmeldeereignisse.

In Installationen ohne Docker beide Scheduler per Cronjob starten. Den Crontab mit `crontab -e` bearbeiten und beispielsweise für eine gehostete Installation eintragen:

```cron
*/10 * * * * /usr/bin/php /home/BENUTZER/htdocs/scripts/scheduler.php >> /home/BENUTZER/scheduler.log 2>&1
* * * * * /usr/bin/php /home/BENUTZER/htdocs/scripts/push-scheduler.php >> /home/BENUTZER/push-scheduler.log 2>&1
```

`/usr/bin/php` und die Pfade sind an den Hoster anzupassen; bei einer lokalen Installation liegen die Skripte unter `/pfad/zur/installation/www/scripts/`. Der Cronjob-Benutzer benötigt Schreibzugriff auf `www/config`; dort verhindern `scheduler.lock` und `push-scheduler.lock` unabhängig voneinander überlappende Läufe desselben Schedulers. Beide Scheduler benötigen GNU `timeout` aus Coreutils im `PATH`: Nach insgesamt einer Stunde beendet es die laufende Aufgabe und ihre Prozessgruppe zwangsweise. Der Abbruch wird protokolliert und die Sperre freigegeben; beim nächsten Lauf werden liegen gebliebene Benachrichtigungen erneut verarbeitet. Anmeldeereignisse, die älter als sieben Tage sind, werden ebenfalls gelöscht. Bei einem Abbruch während der Mailübergabe sind doppelte Zustellungen nicht ausgeschlossen. Vorhandene Scheduler-Cronjobs auf die beiden obigen Einträge umstellen und die Einzelskripte `booking-notifications.php` und `push-notifications.php` nicht zusätzlich betreiben. Aufgabenfehler werden protokolliert und mit einem Exitcode ungleich null gemeldet.

### Push-Benachrichtigungen

Die vollständige Anleitung für Servervoraussetzungen, Migration, VAPID-Schlüssel, Scheduler und Geräteaktivierung steht unter [Push-Benachrichtigungen einrichten](docs/push-benachrichtigungen-einrichten.md).

Push benötigt HTTPS (lokal ist `localhost` eine Ausnahme), PHP mit cURL und OpenSSL sowie einen minütlich laufenden Scheduler. Ein Administrator muss das Konto zunächst in der Benutzerverwaltung als **Beta-Benutzer** markieren; neue und bestehende Konten sind standardmäßig nicht freigeschaltet. Auf iPhones ab iOS 16.4 muss die Seite über „Zum Home-Bildschirm“ hinzugefügt und von dort geöffnet werden. Im Benutzermenü unter **Push-Benachrichtigungen** aktiviert **Push auf diesem Gerät aktivieren** nach Zustimmung im Browser sowohl das Konto als auch das jeweilige Gerät. Die Benutzerverwaltung kann die Erlaubnis für das Konto ebenfalls ändern; die Gerätefreigabe kann nur auf dem jeweiligen Gerät erfolgen. Wird die Beta-Markierung entfernt, werden ausstehende Push-Nachrichten verworfen und keine weiteren versendet; bereits an einen Push-Dienst übergebene Nachrichten können noch ankommen. Die Gerätefreigaben bleiben für eine erneute Freischaltung erhalten. Push wird unabhängig von E-Mails vorgemerkt und zum nächsten Scheduler-Lauf gesendet. Fehlgeschlagene Übertragungen werden bis zum Terminbeginn erneut versucht; abgelaufene Geräteabos werden gelöscht. Die Nachricht nennt die Art des Ereignisses, Kategorie, Termin und Ressource beziehungsweise die Änderungen (alt → neu); diese Angaben können auch auf dem Sperrbildschirm erscheinen. Interne Notizen, Begründungen und Namen der Anfragenden werden nicht übertragen. Ein Tipp auf die Nachricht meldet wie ein E-Mail-Link ohne Passwort als Empfänger an (auch wenn gerade ein anderer Benutzer angemeldet ist) und öffnet den Termin oder die Buchungsanfrage. Der Link ist fünf Tage gültig. Wer Zugriff auf das Gerät hat, kann so das Empfängerkonto öffnen.

Der Scheduler protokolliert für jede erfolgreiche Übergabe an einen Push-Dienst den Benutzernamen und die Benutzer-ID, jedoch keine Gerätekennung. Die Übergabe bestätigt nicht, dass die Nachricht auf dem Gerät angezeigt wurde.

Im Push-Menü lassen sich die registrierten Geräte des eigenen Kontos einzeln entfernen. Neue Registrierungen zeigen Browser, Betriebssystem und Zeitpunkt, soweit verfügbar; ältere Geräte bleiben ohne diese Angaben erhalten. Das Entfernen verwirft vorgemerkte Nachrichten für dieses Gerät, widerruft aber nicht die Browserberechtigung auf einem anderen Gerät.

Vor der Inbetriebnahme muss ein Administrator die Datenbankmigration ausführen und ein dauerhaftes VAPID-Schlüsselpaar erzeugen. Unter Docker beispielsweise:

```powershell
docker compose exec web php -r 'require "www/vendor/autoload.php"; $keys = \Minishlink\WebPush\VAPID::createVapidKeys(); echo "WEB_PUSH_PUBLIC_KEY=".$keys["publicKey"].PHP_EOL."WEB_PUSH_PRIVATE_KEY=".$keys["privateKey"].PHP_EOL;'
```

Die ausgegebenen Werte zusammen mit `WEB_PUSH_SUBJECT=mailto:admin@example.org` in der geschützten Konfiguration (`www/config/.env` oder bei Docker in der lokalen Compose-`.env`) eintragen und Web- und Scheduler-Container neu erstellen. Die Kontaktadresse muss zum Betreiber gehören. Den privaten Schlüssel geheim halten und nicht in Git einchecken; ein Schlüsselwechsel erfordert eine erneute Aktivierung auf allen Geräten. Bei Updates müssen die Migrationen in Produktion vor Verwendung der neuen Version vom Administrator ausgeführt werden. Im lokalen `debug`-Betrieb führt der Push-Scheduler sie automatisch aus.

Für ein Docker-Update kann der Administrator nach `docker compose build web` die Migration vor dem Neustart ausführen:

```powershell
docker compose run --rm --no-deps web php -r 'require "www/vendor/autoload.php"; $config = \App\Config::fromEnvironment(); (new \App\DatabaseSetup(\App\Database::connect($config)))->migrate();'
```

### Direktlinks zu den Belegungsansichten

Für die lokale Anwendung öffnen diese Links die jeweilige Kalenderansicht:

- [Platzbelegung](http://localhost:8100/?calendar=pitch)
- [Kabinenbelegung](http://localhost:8100/?calendar=cabin)
- [Fahrzeugbelegung](http://localhost:8100/?calendar=bus)

Für eine andere Installation `http://localhost:8100` durch deren Anwendungsadresse ersetzen. Die Adresszeile zeigt stets den Link zur aktuell gewählten Kalenderart zum Kopieren an; Tag, Woche und Datum sind nicht Teil des Links und werden weiterhin im Kalender gewählt.

Angemeldete Benutzer können die Kabinenbelegung als PDF im Standard- oder Turnierformat herunterladen. Die Turnierausgabe druckt pro Tag und belegter Kabine bis zu vier Belegungen je A4-Seite: Im Kopf stehen das Logo links und „Kabinenbelegung“ rechts, darunter das Datum mittig ohne farbigen Hintergrund. Hinweistext, Uhrzeit und Kabinentext stehen mittig untereinander; die Uhrzeit erscheint deutlich kleiner als die beiden Texte. Weitere oder besonders lange Belegungen erhalten zusätzliche Seiten. Der angezeigte Tages- oder Wochenzeitraum wird übernommen.

Der PDF-Export erzeugt durchsuchbare Texte mit eingebetteter DejaVu-Schrift über die projektlokale Bibliothek mPDF. Er benötigt PHP-GD mit FreeType-, PNG- und JPEG-Unterstützung sowie ein für PHP beschreibbares Verzeichnis `www/storage` für den Schriftcache. Die frei lizenzierten DejaVu-Schriften liegen einschließlich Lizenzhinweis in `www/assets/fonts` und müssen zusammen mit `www/vendor` bei einer Installation mit übertragen sowie für PHP lesbar sein; eine systemweite Schriftinstallation ist nicht erforderlich.

Für den PDF-Regressionstest `tests/cabin-calendar-pdf.php` werden zusätzlich die Poppler-Werkzeuge `pdfinfo`, `pdffonts`, `pdftotext` und `pdftoppm` benötigt. Sie sind nur zum Testen, nicht zum Betrieb erforderlich. Unter Docker installiert `.\tests\cabin-calendar-pdf.ps1` sie in einem Wegwerf-Container und führt den Test aus (benötigt Netzwerkzugriff).

Über **Anmelden → Registrieren** kann eine Registrierung beantragt werden. Aktive Admins mit E-Mail-Adresse werden über neue Registrierungsanfragen benachrichtigt. Der Link in der Benachrichtigung führt gegebenenfalls nach der Anmeldung zur Registrierungsübersicht; diese bleibt Verwaltern und Admins vorbehalten. Verwalter finden offene Registrierungen im Benutzermenü, Admins in den Einstellungen. Bei der Freigabe vergeben sie die Rolle bis höchstens zur eigenen Rolle; Admins können auch Admin vergeben. Erst nach Freigabe wird ein Einladungslink zum Einrichten des Passworts an die angegebene E-Mail-Adresse versendet. Bei Ablehnung wird die anfragende Person per E-Mail benachrichtigt und die Anfrage entfernt. Schlägt der Versand fehl, bleibt die Anfrage zur erneuten Bearbeitung offen.

### PHP-Debugging mit Xdebug

Die optionale Debug-Instanz läuft getrennt vom normalen Webcontainer und verwendet dieselbe Datenbank und Konfiguration. Änderungen an Buchungen oder anderen Daten wirken sich daher auf beide Instanzen aus.

```powershell
docker compose build web
docker compose -f docker-compose.yml -f docker-compose.debug.yml up --build -d web-debug
```

In der JetBrains-IDE unter **PHP → Servers** einen Server `vflbuchung-debug` mit Host `localhost`, Port `8104` und der Pfadzuordnung des Projektverzeichnisses `www` auf `/var/www/app/www` anlegen. Unter **PHP → Debug** den Xdebug-Port `9003` verwenden und **Listen for Debug Connections** einschalten. Einen Haltepunkt setzen und die Debug-Instanz unter `http://localhost:8104` mit dem Abfrageparameter `XDEBUG_TRIGGER=1` oder einer Xdebug-Browsererweiterung aufrufen. Xdebug startet nur bei gesetztem Trigger.

Nach Änderungen an PHP-Dateien zuerst `docker compose build web` und anschließend den obigen `up --build`-Befehl erneut ausführen. Zum Beenden nur der Debug-Instanz `docker compose -f docker-compose.yml -f docker-compose.debug.yml stop web-debug` verwenden.

Die Entwicklungsumgebung auf `8100` erhält lokale Anwendungsvorgaben standardmäßig aus `docker-compose.yml`: `APP_ENV=debug`, URL `http://localhost:8100` und Datenbank `db:3306` mit `belegungsplan`/`webuser`. Mailpit verlangt für SMTP-Befehle eine Anmeldung mit lokalem Testkonto `mailpit` / `mailpit-local-password`; Klartextauthentifizierung ist nur im lokalen Docker-Netzwerk für Tests aktiviert. PHP `mail()` leitet Nachrichten über `msmtp` mit diesem Konto an Mailpit auf Port `1025` weiter. Alternativ wählst du im Setup `SMTP mit Authentifizierung`, Host `mailpit`, Port `1025`, Verschlüsselung `Keine` und dieselben Testzugangsdaten. Produktionspasswörter gehören nicht in Git. Per `.env` entsprechen den Setup-Optionen `MAIL_TRANSPORT=smtp` beziehungsweise `MAIL_TRANSPORT=smtp-auth`; beide benötigen `MAIL_HOST` und `MAIL_PORT`, die authentifizierte Variante zusätzlich `MAIL_USERNAME`, `MAIL_PASSWORD` und `MAIL_ENCRYPTION` (`tls`, `ssl` oder `none`). Der Einrichtungsassistent schlägt für andere SMTP-Server Port `25` ohne Anmeldung, `587` mit STARTTLS oder `465` mit SSL/TLS vor. SMTP-Host und Port können je nach Mailanbieter abweichen; verwende dessen Angaben. Nach Änderungen an Compose-Umgebungsvariablen muss der Webcontainer neu erstellt werden.

Die separate Umgebung unter `D:\projects\vflbuchung_www` läuft auf `http://localhost:8200` als Hoster-Nachbildung: Ihr Webcontainer bekommt keine `APP_*`-, `DB_*`- oder `MAIL_*`-Variablen aus Docker Compose. Das Host-Verzeichnis `D:\projects\vflbuchung_www\www\config` ist direkt eingebunden; die Anwendung liest und der Einrichtungsassistent schreibt dort die Datei `.env`. Änderungen an dieser Datei werden beim nächsten Request eingelesen. Die Anwendung wird ansonsten aus dem Image statt über Quellcode-Bind-Mounts bereitgestellt. Codeänderungen dort erfordern `docker compose up --build -d web`. MySQL (`8202`), phpMyAdmin (`8201`) und Mailpit (`8203`) bleiben getrennte Hilfsdienste; Schema und Ressourcen werden bei neuen Datenbank-Volumes nicht automatisch importiert. Bestehende Datenbanken bleiben unverändert.

Die 8200-Kopie enthält nur Laufzeitdateien und die nötige Docker-Konfiguration. Entwicklung, Tests, Frontend-Builds und Composer-Installation bleiben in diesem Projekt. Für Aktualisierungen werden PHP-Anwendung, fertige Bundles, Bilder, SQL-Dateien und `vendor` übernommen; `www/config` und Laufzeitdaten bleiben erhalten. Das Dockerfile der 8200-Kopie baut keine npm- oder Composer-Abhängigkeiten mehr.

MySQL führt Dateien in `/docker-entrypoint-initdb.d` nur aus, wenn das Datenverzeichnis erstmals initialisiert wird. Bei einem bestehenden Docker-Volume werden `install.sql` und `seed_resources.sql` nicht automatisch erneut ausgeführt. **Das Volume nicht mit `docker compose down -v` löschen**, wenn vorhandene Daten erhalten bleiben sollen.

Der Einrichtungsassistent führt durch drei Schritte: **1. Datenbankverbindung**, **2. Mail-Konfiguration**, **3. erstes Administratorkonto**. Erst nach erfolgreichem Datenbanktest ist die Mail-Konfiguration zugänglich. Im zweiten Schritt wählst du PHP `mail()`, SMTP ohne Authentifizierung oder SMTP mit Authentifizierung. Bei SMTP gibst du den Host und Port an. Für SMTP mit Authentifizierung werden zusätzlich Verschlüsselung, Benutzername und Passwort eingeblendet. Als Ports werden `25` ohne Anmeldung, `587` mit STARTTLS oder `465` mit SSL/TLS vorgeschlagen; maßgeblich sind die Angaben des Mailanbieters. Ein leeres Passwortfeld behält bei unverändertem Benutzernamen ein gespeichertes SMTP-Passwort bei; Passwörter werden weder im Formular noch in der Prüfungsübersicht angezeigt. Außerdem gibst du Absender, optionale Reply-To-Adresse, Anwendungsdaten und eine separate Testadresse ein. Beim Fortfahren wird eine Test-E-Mail mit der gewählten Versandart versendet. Die Testadresse bleibt nur in der Sitzung und wird nicht als Anwendungseinstellung gespeichert. Eine erfolgreiche Übergabe bestätigt noch keine Zustellung: Prüfe Posteingang und Spam-Ordner. Nach der Prüfung und Bestätigung der Angaben werden die Einstellungen in `www/config/.env` gespeichert. Dabei wird die Datenbank erneut geprüft, aber keine zweite Test-E-Mail versendet. Danach richtet Schritt 3 das Schema und den ersten Administrator ein. Die E-Mail-Adresse des Administratorkontos ist optional und kann später im eigenen Profil ergänzt werden; ohne sie sind Benachrichtigungen und Passwort-Reset per E-Mail für dieses Konto nicht verfügbar. Die separate Mail-Konfiguration in Schritt 2 bleibt erforderlich. Das Passwort muss zweimal identisch eingegeben werden; die Prüfung erfolgt vor dem Anlegen oder Neuaufbau von Tabellen. Ist bereits ein Administrator vorhanden, wird kein weiteres Erstkonto angelegt. Bei ungültigen Angaben oder Versand-/Verbindungsfehlern bleiben gespeicherte Einstellungen unverändert und die Konfigurationseingaben für die Korrektur in der Sitzung erhalten. Das Datenbankkennwort wird nicht im Formular ausgegeben; ein leeres Kennwortfeld verwendet den bisherigen Wert weiter. Das Root-Passwort wird nicht gespeichert. In der lokalen Docker-Umgebung bleibt die Datei im separaten Volume `setup_config` erhalten; wird die Verbindung später wieder unterbrochen, startet der Verbindungsassistent erneut.

## Rollen und Funktionen

- **Admin:** Benutzer, Ressourcen und Buchungsarten über das Benutzermenü am Kopfsymbol neben dem Namen verwalten sowie Anfragen bearbeiten und bestätigte Termine löschen.
- **Verwalter:** Buchungen direkt bestätigen, Anfragen freigeben oder ablehnen und bestätigte Termine löschen. In der Ansicht „Alle Anfragen“ werden genehmigte Serientermine je Serie als ein Eintrag angezeigt; direkt angelegte Buchungen von Verwaltern und Admins erscheinen dort nicht.
- **Trainer:** Trainings-, Spiel- und Busanfragen über die Schaltfläche in der Anfrageübersicht stellen sowie eigene offene Anfragen im gemeinsamen Buchungsdialog ändern oder löschen. Gelöschte offene Anfragen werden dauerhaft entfernt. Die Anfrageübersicht zeigt standardmäßig offene Anfragen; bei Bedarf kann auf alle Anfragen umgeschaltet werden. Anfragen für Termine, die mehr als drei Monate zurückliegen, werden nicht angezeigt. Längere Listen werden mit jeweils zehn Einträgen pro Seite angezeigt. Ein ausgewählter Eintrag markiert alle zugehörigen Buchungen und Ressourcenspalten im Kalender und bleibt in der Anfrageübersicht hellgelb hervorgehoben. Anfragen können keine Kabinen belegen.
- Bei bestätigten Buchungen aus eigenen Anfragen können Trainer Mannschaft/Hinweis und interne Notizen sofort ändern. Andere Änderungen müssen beantragt und von Verwaltern oder Admins freigegeben werden. Trainer können einen einzelnen Termin ihrer bestätigten Buchung direkt stornieren; die Verwalter werden darüber informiert.
- Offene Änderungsanfragen stehen in der Anfrageübersicht direkt unter der ursprünglichen Buchung, zeigen den gewünschten Termin im deutschen Datumsformat und können vom anfragenden Trainer gelöscht werden. Im Belegungsplan sind sie zusätzlich zur aktuellen Buchung als gestrichelte Variante sichtbar.
- **Öffentliche Besucher:** bestätigte Belegungen und offene Anfragen für Plätze und Fahrzeuge einschließlich zugeordneter Kabinen ohne Anmeldung ansehen.

Jeder Benutzer hat einen Namen und einen eindeutigen Benutzernamen und meldet sich mit dem Benutzernamen oder seiner E-Mail-Adresse an. Über **Mein Profil** kann jeder angemeldete Benutzer den Namen und die E-Mail-Adresse bearbeiten; der Benutzername ist dort nicht änderbar. Bisherige Vor- und Nachnamen werden zu einem Namen zusammengeführt. Ein Admin lädt Benutzer per E-Mail-Einladungslink ein oder legt Benutzer ohne E-Mail-Adresse mit einem Startpasswort direkt an. Das bei einer Neuinstallation im Setup angelegte Administratorkonto erscheint nicht in der Benutzerverwaltung; sein eigenes Profil bleibt zugänglich. Bereits vorhandene Administratorkonten bleiben sichtbar. Admins können Passwörter in der Benutzerverwaltung ändern; Passwort-Reset-Links per E-Mail stehen nur Konten mit E-Mail-Adresse zur Verfügung. Benutzer können gelöscht werden; zugehörige Reservierungen und Buchungshistorie bleiben dabei erhalten, werden aber keinem Benutzer mehr zugeordnet. Der letzte aktive Administrator kann nicht gelöscht werden. Öffentliche Kalenderdaten enthalten keine Kontaktdaten, Fahrernamen oder internen Notizen.

E-Mails kennzeichnen ihren Anlass mit einem passenden Symbol. Buchungsbenachrichtigungen enthalten vorhandene Termin-, Ressourcen-, Kabinen- und Wiederholungsangaben sowie interne Notizen für berechtigte angemeldete Benutzer. Bei Änderungen einzelner Ressourcen oder Kabinen nennen sie die betroffene Zuordnung; bei Serien kann der angezeigte Termin stellvertretend für mehrere betroffene Termine stehen.

Ohne **Angemeldet bleiben** endet die Anmeldung mit der Browsersitzung oder nach 24 Minuten ohne Nutzung. Mit der Option bleibt sie bis 30 Tage nach der letzten Nutzung bestehen, auch wenn die Android-App geschlossen wird; **Abmelden**, eine Passwortänderung oder die Deaktivierung des Kontos beenden sie. Die Sitzungen liegen in `www/storage/sessions`.

E-Mail-Links sind fünf Tage gültig. Links in Buchungsbenachrichtigungen für Admins, Verwalter und Trainer melden das Empfängerkonto auch dann an, wenn im Browser bereits ein anderes Konto aktiv ist, und sind mehrfach verwendbar. Links zu Registrierungsanfragen melden nicht automatisch an; die Anmeldung erfolgt wie gewohnt. Bei gültigen Einladungs- und Passwort-Reset-Links wird ein bestehendes Konto zunächst abgemeldet; nach erfolgreichem Setzen des Passworts wird das Zielkonto automatisch angemeldet. Einladungs- und Reset-Links sind einmal verwendbar; das Passwort muss zweimal übereinstimmend eingegeben werden. Sitzungs-ID und CSRF-Token werden beim Kontowechsel erneuert, Daten der alten Sitzung verworfen. Ungültige, abgelaufene oder bereits verwendete Einladungs-/Reset-Links sowie Links deaktivierter Konten bewirken keinen Kontowechsel. Persönliche Zugangstoken dürfen nicht weitergeleitet werden. Die Setup-Testmail enthält keinen Anmeldelink. Bereits ausgestellte Links behalten ihre bisherige Ablaufzeit.

Der Startbestand enthält sieben Plätze (`Platz 1 Süd`, `Platz 1 Nord`, `Platz 2`, `Platz 3`, `Platz 4 Ost (5vs5)`, `Platz 4 West (7vs7)`, `Platz 5`), sechs Standardkabinen (`Kabine 1` bis `Kabine 6`), sechs weitere Kabinen (`SZ Kabine 1` bis `SZ Kabine 6`) und einen `Vereinsbus`. Die Buchungsarten heißen in dieser Reihenfolge `Training`, `Spiel`, `Turnier` und `Extern`. Eine Platzbelegung benötigt mindestens einen Platz; die Auswahl erfolgt zeilenweise. Trainer wählen ausschließlich vorhandene Plätze; Verwalter und Admins können zusätzliche Platznamen für einzelne Buchungen eingeben. Diese erscheinen nur bei Belegung im Tages- beziehungsweise Wochenkalender, nicht dauerhaft in der Vorschlagsliste. Konfigurierte aktive Plätze bleiben immer sichtbar; ein Standard-Flag für Plätze gibt es nicht. Optionale Kabinen gehören zur gesamten Buchung und nicht zu einzelnen Plätzen. Verwalter und Admins können Kabinen zusammen mit einer Platzbuchung auswählen; Traineranfragen können keine Kabinen belegen. Die Kabinenbelegung ist für alle in einer Tages- und Wochenansicht sichtbar; eigene Kabinenbuchungen gibt es nicht. Admins kennzeichnen Kabinen bei Anlage oder Bearbeitung als Standard: Aktive Standardkabinen erscheinen immer, andere nur bei Belegung am angezeigten Tag beziehungsweise in der angezeigten Woche. Bestehende Kabinen werden bei der Migration als Standard übernommen. Plätze, Kabinen und Fahrzeuge dürfen mehrfach für denselben oder überlappende Zeiträume gebucht werden. Beim Anlegen, Bearbeiten und Freigeben gibt es keine Konfliktsperre und keine erforderliche Übersteuerung mehr. Bestehende Übersteuerungsprotokolle bleiben erhalten. Admins können Ressourcen anlegen, umbenennen, deaktivieren, wieder aktivieren und löschen. Den Typ einer bereits verwendeten Ressource kann man nicht ändern. Beim Löschen einer Ressource werden alle Buchungen, die sie verwenden, einschließlich aller weiteren Ressourcenzuordnungen dieser Buchungen, gelöscht. Dabei werden keine E-Mails versendet.

Bei Neuinstallationen verwendet die Buchungsart `Turnier` den Code `turnier`. Bestehende Buchungsarten und Buchungen mit dem früheren Code `custom-turnier` werden nicht automatisch umgestellt.

Bei Platzbelegungen wird die Kategorie direkt im Buchungsdialog ausgewählt. Die Standardkategorien sind Training, Spiel und externe Belegung; Admins können weitere Kategorien hinzufügen und Namen sowie Kalenderfarben im Bearbeitungsdialog aus zehn Grundfarben mit jeweils vier Helligkeitsstufen wählen. Die Farbpalette läuft im Raster von links nach rechts durch die Farbtöne und von oben nach unten von dunkel nach hell. Pro Kategorie lässt sich festlegen, ob Trainer Anfragen stellen dürfen; Training und Spiel sind dafür standardmäßig freigegeben, externe Belegung nicht. Die Freigabe wird auch serverseitig geprüft. Die Schriftfarbe der Kalendereinträge passt sich für einen gut lesbaren Kontrast automatisch an. Ungenutzte Kategorien werden endgültig gelöscht, bei vorhandenen Terminen dagegen archiviert und für neue Buchungen gesperrt, damit die Historie erhalten bleibt. Für alle Kategorien stehen dieselben Angaben zur Verfügung; die Spiel-spezifischen Felder Gegner und Spielort werden nicht abgefragt. Plätze werden über Schaltflächen gewählt. Für jede optionale Kabine gibt es eine eigene Zeile mit einem Eingabefeld für die Auswahl oder einen zusätzlichen Namen sowie einem öffentlichen Belegungstext.

„Mannschaft / Hinweis“ ist bei allen Buchungsarten beim Anlegen und Bearbeiten verpflichtend. Das Feld ist zunächst einzeilig, kann bei Bedarf größer gezogen werden und zeigt den Hinweis „Mannschaft bzw. Mannschaft / Gegner“; leere Angaben oder reine Leerzeichen werden auch serverseitig abgelehnt.

Für Beginn und Ende gibt es ein gemeinsames Datumsfeld sowie getrennte Uhrzeitfelder. Neue Buchungen sind mit 90 Minuten Dauer vorbelegt. Wird das Datum oder die Anfangszeit geändert, verschiebt sich das Ende mit gleicher Dauer; eine manuell geänderte Endzeit legt die neue Dauer fest.

Der Zeitraum oberhalb des Kalenders öffnet eine direkte Datumsauswahl. Derselbe gestaltete Monatskalender ist über die Kalenderschaltflächen neben den Datumsfeldern erreichbar, auch für das Ende einer Serie. Monat und Jahr können direkt gewählt werden; Pfeiltasten, Home/End und PageUp/PageDown unterstützen die Tastaturbedienung. Neue Buchungen übernehmen den im Kalender ausgewählten Tag.

Wenn die Anfrageübersicht angezeigt wird, lässt sich ihre Breite am Trenner zwischen Belegungsplan und Übersicht per Drag-and-drop oder Pfeiltasten ändern. Die Aufteilung und die Auswahl zwischen Platzbelegung und Fahrzeugkalender bleiben im jeweiligen Browserfenster auch nach einer Aktualisierung erhalten.

Anlegen und Bearbeiten verwenden denselben Buchungsdialog. Verwalter und Admins können dort Kategorie, Ressourcen, Kabinen, Titel, Zeiten, interne Notizen und bei Fahrzeugen Ziel, Zweck und Fahrer ändern. Trainer können alle bei einer Anfrage verfügbaren Angaben einschließlich Kategorie, Plätzen, Zeiten, interner Notiz und Wiederholung ändern; Kabinen stehen für Anfragen nicht zur Verfügung. Bei Serien gilt die Auswahl „nur diesen Termin“, „diesen und folgende“ oder „alle Termine“ für sämtliche Änderungen. Eine geänderte Wiederholungsregel erzeugt die Termine innerhalb dieses Umfangs neu und entfernt dort nicht mehr enthaltene Termine; außerhalb des Umfangs bleiben Buchungen und abgelehnte Termine unverändert. Unveränderte Serienregeln erhalten vorhandene Ausnahmen. Ungültige Eingaben führen weiterhin zum vollständigen Zurückrollen der Änderung; zeitliche Überschneidungen sind erlaubt.

Der Buchungsdialog zeigt bei einer Wiederholung den berechneten letzten Termin schreibgeschützt an. Beim Bearbeiten berücksichtigt die Vorschau den gewählten Änderungsumfang und bestehende Terminausnahmen.

Nach erfolgreichem Speichern einer Buchung oder Anfrage schließt sich der Bearbeitungsdialog automatisch. Bei Speicherfehlern bleibt er zur Korrektur geöffnet; Hinweise zu Mail- oder Aktualisierungsfehlern bleiben sichtbar.

Ein Klick auf einen Kalendereintrag zeigt die Buchungsangaben auch ohne Wechsel in den Bearbeitungsdialog: Mannschaft / Hinweis, Kategorie, die zusammengefasste Liste „Gebuchte Plätze“, Kabinen, Beginn und Ende mit Datum sowie die Wiederholungsregel mit Intervall, Wochentagen und Serienende. Ein zusätzliches Feld „Ressource“ wird nicht angezeigt. Zeilenumbrüche im Feld Mannschaft / Hinweis bleiben in Kalendern, Details und Anfrageübersichten erhalten. Interne Notizen sind für alle angemeldeten Benutzer in den Kalendereinträgen und Buchungsdetails sichtbar, aber nicht in der öffentlichen Ansicht.

Admins können Ressourcen innerhalb ihrer Kategorie per Drag-and-drop in der Ressourcenverwaltung sortieren. Der gesamte umrandete Kategorieabschnitt dient als Ablagebereich; außerhalb wird die Änderung verworfen. Die gespeicherte Reihenfolge gilt auch im Kalender und in der Platzauswahl. Bei Plätzen und Kabinen folgen im Kalender danach die freien Namen alphabetisch; die Kabinenvorschläge sind alphabetisch sortiert. Per Pfeiltasten am Sortiergriff lässt sich die Reihenfolge ebenfalls ändern.

Kalenderansichten:

Das Burger-Menü rechts oben am Belegungsplan enthält Kalender- und Ansichtseinstellungen: Radiobuttons wählen Platzbelegung oder Fahrzeugkalender sowie Tag oder Woche; „Ganzen Tag anzeigen“ bleibt eine Checkbox. Nach einer Auswahl schließt sich das Menü automatisch. Ausgewähltes Datum und Tages-/Wochenansicht bleiben beim Kalenderwechsel erhalten.

Auf Handy und Desktop stehen dieselben beiden Kalendermenüs zur Verfügung: **+** öffnet für angemeldete Benutzer die Auswahl zum Anlegen einer Platz- oder Fahrzeugbuchung beziehungsweise einer Traineranfrage; das **Burger-Menü** enthält Kalender- und Ansichtseinstellungen und schließt sich nach einer Auswahl. „Ganzen Tag anzeigen“ ist nur in der Tagesansicht aktiv. Es ist immer nur eines der beiden Kalendermenüs geöffnet. In der Kopfzeile darf der Anwendungstitel zweizeilig umbrechen; der Benutzername bleibt daneben sichtbar, solange er mit höchstens zwei Zeilen hineinpasst. Über das Kopfsymbol sind „Mein Profil“ und „Abmelden“ erreichbar; Admins finden die Verwaltungsfunktionen im separaten Einstellungsmenü. Ohne Anmeldung erscheint nur „Anmelden“ und kein Anlegen-Menü.

- **Plätze:** Tagesraster mit Platzspalten (standardmäßig 09:00–21:00 Uhr; außerhalb dieses Zeitraums kann der restliche Tag eingeblendet werden) und Wochenansicht mit Tagen als Spalten. Die Tagesplan-Spalten teilen die verfügbare Breite gleichmäßig mit einer Mindestbreite von 3,6 rem, sodass „Platz 5“ einzeilig bleibt; Namenszusätze stehen darunter. Die Wochenansicht hat eine Mindestbreite von 36 rem und wächst bei mehr Platz ebenfalls auf die gesamte verfügbare Breite. Die Mindestbreiten der Platzbelegung sind damit gegenüber den bisherigen 6 beziehungsweise 60 rem um 40 Prozent reduziert; die Fahrzeugansicht bleibt unverändert. Bei horizontalem Bildlauf scrollen Wischgesten die Spalten. Eine neue Wischgeste am rechten Scrollrand nach links wechselt zum nächsten Tag, am linken Scrollrand nach rechts zum vorherigen. Das Erreichen des Randes während einer Scrollgeste löst keinen Datumswechsel aus. Stundenzeilen sind 51,2 statt 64 Pixel hoch; Eintragspositionen und Mindesthöhen verwenden denselben Maßstab.
- **Kabinen:** Zugeordnete Kabinen erscheinen direkt an den Platzterminen und in deren Buchungsdialog.
- **Fahrzeuge:** Tages- und Wochenansicht, standardmäßig 09:00–21:00 Uhr mit optional einblendbarem restlichen Tag; mehrtägige Einzelbuchungen sind möglich.
- Buchungskategorie und optionale öffentliche Zusatzinfo werden direkt im Kalender angezeigt.
- Gleichzeitige und überlappende Platztermine stehen im Tagesraster nebeneinander; die Platzspalte wird bei Bedarf breiter und der Kalender horizontal scrollbar. Die Wochenansicht listet sämtliche Einträge. Im Fahrzeug-Tagesraster stehen die Fahrzeuge als Spalten mit Namen oben und ihren Buchungen darunter; die Wochenansicht entspricht der Platzbelegung mit Tagen als Spalten und Fahrzeugen als Zeilen.
- Bei weniger als 110 Pixel verfügbarer Inhaltsbreite werden Kategorie und Serienkennzeichnung ausgeblendet; bei höhenbegrenzten Tageskarten gilt dies auch unter 52 Pixel Inhaltshöhe. Größere Karten zeigen beide Angaben wieder; Tooltip, zugängliche Beschreibung und Buchungsdetails behalten die Informationen. Wochenkarten passen ihre Höhe weiterhin an ihren Inhalt an.
- Offene Anfragen sind für alle sichtbar, auch ohne Anmeldung. Sie tragen zusätzlich zur unveränderten Kategorie die Kennzeichnung „Anfrage“, eine aufgehellte, weiterhin gut erkennbare Kategoriefarbe und den normalen Kalendereintragsrand. Die Legende zeigt die helle Anfragefarbe für jede Kategorie mit der Beschriftung „Anfrage“. Freigegebene Anfragen wechseln zur normalen Darstellung; abgelehnte und früher wegen Konflikten ausgelassene Anfragen bleiben ausgeblendet. Gelöschte Anfragen werden dauerhaft aus dem System entfernt. Interne Notizen und Fahrernamen bleiben geschützt. Mehrere Plätze eines Buchungstermins erscheinen gemeinsam als eine Buchungsanfrage; Freigabe und Ablehnung aus der Übersicht betreffen alle noch offenen Plätze. Die Freigabe öffnet den Bearbeitungsdialog, in dem die Angaben geprüft und angepasst werden können.
- Verwalter und Admins können bestätigte Termine bearbeiten, die Kabinenbelegung einer Platzbuchung ändern oder Termine löschen. Beim Löschen eines einzelnen Platzes bleibt die Kabinenbelegung erhalten, solange die Buchung weitere Plätze enthält; mit dem letzten Platz wird der Termin samt Kabinen entfernt. Trainer können eigene offene Anfragen ändern oder zurückziehen.
- **Terminarten:** Training (grün), Spiel (blau), externe Belegung (orange) und Fahrzeugbuchung (violett).
- Buchungszeiten verwenden 15-Minuten-Schritte und die Zeitzone `Europe/Berlin`. Platztermine enden am selben Tag; Busbuchungen dürfen mehrtägig sein.
- Platzserien unterstützen tägliche, wöchentliche, monatliche und jährliche Wiederholung. Serien sind auf 5.000 Termine begrenzt.

## Hosting-Konfiguration

### Übliche Webserver

Das Projektverzeichnis `www/` entspricht dem DocumentRoot. Auf dem Produktivserver wird sein Inhalt nach `htdocs/` übertragen; damit liegen auch `app/`, `config/`, `database/`, `scripts/`, `storage/` und `vendor/` darunter. Die aktive Konfiguration liegt auf dem Server in `htdocs/config/.env`. Die Beispiele `.env.example` und `.env.production.example` liegen im Projektstamm und gehören nicht nach `config/`.

**Wichtig:** Diese Struktur setzt Apache mit wirksamen `.htaccess`-Zugriffssperren voraus. Alle mitgelieferten `.htaccess`-Dateien müssen übertragen werden und der Server muss sie berücksichtigen. Vor dem Hochladen oder Anlegen von Zugangsdaten prüfen, dass `app/web-access-check.txt`, `config/web-access-check.txt`, `database/web-access-check.txt`, `scripts/web-access-check.txt`, `storage/web-access-check.txt` und `vendor/web-access-check.txt` jeweils HTTP 403 liefern. Die Dateien müssen tatsächlich hochgeladen sein; ein 404 ist kein Schutzbeweis. Bei abweichendem Ergebnis keine Zugangsdaten hochladen und die Installation nicht betreiben. Ein Webserver ohne diese Apache-Regeln braucht gleichwertige serverseitige Zugriffssperren.

Die Anwendung liest die aktive `.env` aus `www/config/.env`. Fehlen erforderliche Angaben, startet der Einrichtungsassistent. Er erfasst Anwendungsumgebung (`APP_ENV`), URL, Mailversand, Absender, optionale Reply-To-Adresse sowie die Datenbankverbindung und speichert die geprüften Einstellungen dort. Das Verzeichnis `www/config/` muss dafür vom PHP-Prozess beschreibbar sein. Für den Versand wird PHPMailer projektlokal unter `www/vendor` verwendet. Bei `MAIL_TRANSPORT=mail` übergibt PHPMailer Nachrichten an PHP `mail()`; der Hoster muss dafür einen funktionierenden Maildienst bereitstellen. Bei `MAIL_TRANSPORT=smtp` oder `smtp-auth` verbindet sich PHPMailer direkt mit dem konfigurierten SMTP-Server.

Admins können unter **Einstellungen → Systemeinstellungen** diese Werte bearbeiten und Datenbankupdates ausführen. Datenbank- und Mailkonfiguration werden in getrennten Dialogen gespeichert. Vor dem Speichern lässt sich die Datenbankverbindung testen beziehungsweise eine Test-E-Mail an eine angegebene Adresse senden; die Tests speichern keine Einstellungen. Beim Speichern wird die Datenbankverbindung erneut geprüft. Passwörter werden nicht angezeigt; leer gelassene Passwortfelder behalten das bisherige Passwort bei unverändertem Benutzernamen. Bei Änderungen der Datenbank oder URL sorgfältig prüfen, dass das Ziel zur Installation gehört. Vor Datenbankupdates eine Sicherung erstellen.

Nur die lokale Entwicklungsumgebung auf `8100` ergänzt fehlende Werte durch Docker-Compose-Vorgaben; die `.env` im Projektstamm kann diese überschreiben (Vorlage: `.env.example`). Die Anwendung selbst und das Dockerfile enthalten keine Konfigurationsvorgaben. Auf `8200` und beim Webhoster werden alle Anwendungseinstellungen ausdrücklich im Assistenten oder in `www/config/.env` gesetzt. Gespeicherte Assistenten-Einstellungen haben Vorrang vor Prozessvariablen, danach folgen `www/config/.env` und die optionale `www/config/hosting.php`. Eine Produktionsumgebung ohne `www/config/.env` startet ebenfalls den Assistenten.

| Variable | Beschreibung |
| --- | --- |
| `APP_ENV` | `production` auf dem Hoster; `debug` für die Entwicklung |
| `APP_URL` | Öffentliche Basis-URL, z. B. `https://verein.example` |
| `DB_HOST`, `DB_PORT` | Datenbankserver und Port |
| `DB_NAME` | Explizit festzulegender Datenbankname |
| `DB_USER`, `DB_PASSWORD` | Zugangsdaten eines eingeschränkten Datenbankbenutzers |
| `MAIL_FROM`, `MAIL_FROM_NAME` | Absenderadresse und Anzeigename |
| `MAIL_REPLY_TO` | Optionale Antwortadresse (Reply-To); leer oder nicht gesetzt: Antworten gehen an die Absenderadresse |

`debug` zeigt PHP-Fehler im Browser an und darf nicht für öffentlich erreichbare Produktionsinstallationen verwendet werden. Bestehende Konfigurationen mit `APP_ENV=local` werden aus Kompatibilitätsgründen wie `debug` behandelt; beim nächsten Speichern der Systemeinstellungen wird `debug` übernommen.

Vor dem Upload der Anwendung können Frontend-Dateien lokal erzeugt werden:

```powershell
npm ci
npm run build
```

Erzeuge die Abhängigkeiten mit `composer install --working-dir=www --no-dev --optimize-autoloader`. Übertrage die Laufzeitdateien aus `www/` einschließlich aller `.htaccess`-Dateien nach `htdocs/`, aber keine lokale Konfiguration oder Laufzeitdaten. Composer-Dateien werden zur Ausführung nicht benötigt. Prüfe zuerst die Zugriffssperren wie oben beschrieben und lege erst danach die aktive Produktionskonfiguration als `htdocs/config/.env` ab. Bei Updates vorhandene `config/.env` und `storage/` sichern und erhalten; auch die Cronjobs wie oben beschrieben auf beide Scheduler umstellen. Die Beispiel-Dateien bleiben im Repository-Stamm.

## Datenbankinstallation

`www/database/install.sql` enthält das vollständige Schema einschließlich der Ressourcenkategorien-Tabelle mit den Kategorien „Platz“, „Fahrzeug“ und „Kabine“. `www/database/seed_resources.sql` fügt die Startressourcen ein, wenn noch keine Ressourcen vorhanden sind. Der Web-Assistent kann diese Skripte beim ersten Einrichten ausführen. Bei vorhandenen Tabellen ergänzt die Option „Daten behalten“ fehlende Tabellen und aktualisiert das Buchungskategorieschema additiv, ohne vorhandene Ressourcen und Buchungsarten durch neue Vorgaben zu ersetzen. Die Option „Anwendungstabellen neu anlegen“ löscht alle Benutzer, Buchungen und Ressourcen in den Anwendungstabellen und ist nur mit einer zusätzlichen Bestätigung verfügbar; andere, nicht zur Anwendung gehörende Datenbanktabellen werden nicht gelöscht.

Alternativ zum Web-Assistenten können für eine neue lokale oder gehostete Datenbank zuerst `www/database/install.sql` und danach `www/database/seed_resources.sql` manuell ausgeführt werden. Die Buchungskategorie „Extern“ wird bereits im Installationsskript mit diesem Namen angelegt; bestehende Kategorienamen werden nicht nachträglich umbenannt. Beim Start wird ein unvollständiges Anwendungsschema erkannt und nicht automatisch verändert. Im Einrichtungsassistenten ergänzt „Daten behalten“ fehlende Tabellen und Schemaänderungen; nach ausdrücklicher Bestätigung können stattdessen alle Anwendungstabellen gelöscht und mit dem aktuellen Schema neu angelegt werden. Versionierte Schemaänderungen liegen in `www/database/migrations/`; ein Administrator kann sie unter **Einstellungen → Datenbank** ausführen. Die Anwendung führt diese Migrationen nicht bei normalen Requests aus. Der Einrichtungsassistent wendet sie bei einer Schemaeinrichtung ebenfalls an.

Die Migration `20261220_01_legacy_schema.php` entfernt die bisherigen Spalten `source_key`, `destination`, `purpose` und `driver_name` aus `booking_occurrences` einschließlich ihrer Inhalte. Vor dem Ausführen sollte deshalb eine Datenbanksicherung erstellt werden. Buchungen, Ressourcenzuordnungen und interne Notizen bleiben erhalten. Importzuordnungen werden nicht gespeichert; bereits importierte Buchungen bleiben als normale Buchungen bestehen.

### Optionale Beispieldaten

Im letzten Schritt des Einrichtungsassistenten kann **„Beispielbuchungen von Oktober 2026 bis März 2027 importieren“** ausgewählt werden. Die Auswahl ist standardmäßig deaktiviert. Der Import startet nach der Erstellung des Administratorkontos und legt 437 bestätigte Platzbuchungen an: 311 Trainings, 92 Spiele und 34 externe Belegungen. Quellen, Zeitauflösung und veröffentlichte Zeiträume sind in [Beispieldaten-Quelle](docs/beispieldaten-quelle.md) dokumentiert. Es werden keine zusätzlichen Benutzer, Serienregeln oder internen Notizen erzeugt.

**Der Import funktioniert ausschließlich bei leerem Buchungsbestand.** Sind in `booking_groups` oder `booking_occurrences` bereits Einträge vorhanden, bricht er ohne Datenänderungen ab. Das gilt auch für abgelehnte oder zurückgezogene Anfragen und für einen erneuten Import. Es werden keine Buchungen überschrieben oder automatisch gelöscht.

Alternativ kann nach abgeschlossener Einrichtung `www/database/seed_example_bookings.sql` über phpMyAdmin importiert werden. Erforderlich sind MySQL 8, ein aktiver Administrator, die aktiven Standardbuchungsarten und die sieben aktiven Standardplätze mit unveränderten Namen. Der Datenbankbenutzer benötigt `CREATE ROUTINE`, `ALTER ROUTINE` und `EXECUTE`; ohne diese Berechtigungen ist der Import auch im Assistenten nicht möglich. Der Docker-Start importiert keine Beispielbuchungen.

Für einen vollständigen Neustart beim Webhoster: zuerst die Datenbank sichern und die Website für andere Besucher sperren. Anschließend ausschließlich die Anwendungstabellen in phpMyAdmin löschen (nicht nur leeren). Bei unveränderten Zugangsdaten `config/.env` behalten, die Website in einem privaten Browserfenster öffnen, ein neues Administratorkonto einrichten und die Beispieldatenoption auswählen. Das Löschen der Tabellen entfernt alle bisherigen Benutzer und Buchungen unwiderruflich. Falls die Tabellen bereits manuell über `install.sql` und `seed_resources.sql` angelegt wurden, können sie im Assistenten beibehalten werden.

## Checks

Den Beispieldatenimport einschließlich Quellfingerabdruck, Zeitzonenumrechnung, aktuellem Schema, Fehler-Rollback und Ablehnung wiederholter Imports in einer isolierten Datenbank prüfen:

```powershell
.\tests\example-bookings.ps1
```

Der Test verwendet eine eigene Datenbank mit zufälligem Namen `vflbuchung_test_*` und entfernt sie anschließend. Die Anwendungsdatenbank bleibt unverändert.

Die Ersteinrichtung und beide Datenbankoptionen in einer eigens angelegten Testdatenbank prüfen:

```powershell
.\tests\database-setup.ps1
```

Der Test löscht ausschließlich die Datenbank `vflbuchung_setup_test` und entfernt sie danach wieder. Die Anwendungsdatenbank bleibt unverändert.

Empfängergebundene E-Mail-Links einschließlich Kontowechsel, Einladungen und Passwort-Reset prüfen:

```powershell
.\tests\email-links.ps1
```

Dieser Test benötigt ein aktuelles Web-Image (`docker compose build web`). Er verwendet eine eigene temporäre Datenbank und fängt E-Mails lokal ab. Geprüft werden die tatsächlich erzeugten HTML- und Text-Links sowie die Anmeldung über die Anwendungsrouten bei einem bereits aktiven anderen Konto; produktive Einstellungen und Daten werden nicht verändert.

Fehlgeschlagene Verbindungsprüfungen, erhaltene Setup-Eingaben und den PHP-Mailversand prüfen:

```powershell
php .\tests\database-connection-setup.php
php .\tests\mail-setup.php
```

Der Mail-Test läuft unter Linux (z. B. im Webcontainer) und verwendet einen temporären `sendmail_path` für echte PHP-`mail()`-Aufrufe. Er prüft MIME-Inhalte, Reply-To, Versandfehler, deaktiviertes `mail()` und den Testversand im Setup, ohne E-Mails an externe Empfänger zu versenden oder Einstellungen zu überschreiben.

Den Buchungsdialog und die rollenabhängigen Kategorien prüfen:

```powershell
php .\tests\booking-dialog.php
```

Die automatische Anpassung der Buchungszeiten prüfen:

```powershell
node --test .\tests\booking-dates.test.mjs .\tests\date-picker.test.mjs .\tests\event-details.test.mjs .\tests\calendar-layout.test.mjs .\tests\calendar-actions.test.mjs .\tests\calendar-navigation.test.mjs
```

Mit laufender Umgebung auf `8100` und installiertem Google Chrome prüft der Browser-Test alle Rollen bei 320 und 390 Pixel Handybreite sowie den Wechsel zur Desktop-Ansicht. Er verwendet gerenderte Rollen-Fixtures, prüft das Burger-Menü mit Radiobuttons und Tages-Checkbox sowie das rollenabhängige Benutzermenü und verändert keine Buchungen:

```powershell
node .\tests\calendar-menu-browser.mjs
```

Touch- und Mausradgesten einschließlich horizontalem Scrollen, Zeitraumwechsel am Scrollrand und unterbrechungsfreiem Übergang an die Buchungsanfragen unter dem Kalender prüfen:

```powershell
node .\tests\calendar-swipe-browser.mjs
node .\tests\calendar-swipe-browser.mjs --week
```

Diese beiden Tests verwenden isolierte Browser-Fixtures mit den aktuellen Kalenderstilen und der Scroll-/Navigationslogik. Sie benötigen Google Chrome, aber keine Anmeldung und keine Buchungsänderungen.

Den vertikalen Übergang zu den Buchungsanfragen zusätzlich in der tatsächlichen angemeldeten Anwendung bei 320 und 390 Pixel Breite prüfen: leicht schräg beginnende Wischgesten, mehrere aufeinanderfolgende Wischbewegungen durch den Kalender und eine Größenänderung durch die mobile Browserleiste. Der Test prüft die unmittelbare Umsetzung jeder Fingerbewegung beim Übergang zur Seite, auch bei aktiviertem CSS-Smooth-Scrolling:

```powershell
node .\tests\calendar-auth-scroll-browser.mjs
```

Dieser Test benötigt die laufende, aktuell gebaute Docker-Umgebung auf `8100`, Google Chrome, `APP_ENV=debug` und ein vorhandenes aktives Kalenderkonto. Er erzeugt nur eine temporäre PHP-Sitzung, die anschließend entfernt wird; Konten und Buchungen werden nicht verändert.

Nach `docker compose build web` prüft der Integrationstest vollständige Buchungsänderungen einschließlich Serien, Ressourcen, Doppelbuchungen und öffentlich sichtbaren Anfragen. Er legt eine eigene temporäre Testdatenbank an und entfernt sie anschließend; die vorhandene Datenbank bleibt unverändert:

```powershell
.\tests\booking-edit.ps1
```

Nach dem Start der Umgebung prüft der HTTP-Smoke-Test die Startseite, die Ressourcen-API und den öffentlichen Kalender:

```powershell
.\tests\smoke-index.ps1
```

Frontend-Bundle bauen:

```powershell
npm run build
```
