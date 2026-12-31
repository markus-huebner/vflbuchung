# Anleitung für Verwalter und Admins

Verwalter können Buchungen anlegen, Anfragen bearbeiten, bestätigte Termine und Mannschaften verwalten. Admins können das ebenfalls und zusätzlich Benutzer, Ressourcen und Buchungsarten administrieren. Eine separate [Anleitung zum SpielPlus-Import](/anleitung/spielplus-import/) beschreibt den Export und Import von Spielterminen.

## Kalender und Anfrageübersicht

![Kalender mit offener Anfrage und Aktionen für Verwalter](bilder/admin-kalender-anfragen.png)

Im Ansichtsmenü wechselst du unter **Belegung** zwischen Plätzen, Kabinen und Fahrzeugen. **Tag** und **Woche** wählst du dort unter **Zeitraum**. Die Tagesansicht zeigt standardmäßig 10:00 bis 21:00 Uhr und erweitert den Zeitraum automatisch, wenn ein Termin darüber hinausgeht. Die Anfrageübersicht zeigt offene Buchungs-, Änderungs- und Stornierungsanfragen; **Alle Anfragen anzeigen** blendet zusätzlich abgeschlossene Einträge ein. Den Trenner neben dem Kalender kannst du mit der Maus oder Tastatur verschieben.

Das Symbol vor jeder Buchungs- und Änderungsanfrage zeigt ihren Status. Zusätzliche Angaben und verfügbare Aktionen sind direkt sichtbar. Ein Klick auf den Eintrag oder das Kalendersymbol zeigt den Termin im Kalender; das Symbol ist deaktiviert, wenn kein Kalenderziel verfügbar ist. Eine abgelehnte Anfrage erscheint im Kalender nur bei gezielter Auswahl zur Orientierung und ist als **keine Belegung** gekennzeichnet.

## Buchungen direkt anlegen

Klicke auf **+ Buchung** (auf kleinen Bildschirmen **+**) und wähle **Platzbuchung** oder **Fahrzeugbuchung**. Eine direkt angelegte Buchung wird sofort bestätigt und erscheint nicht als Anfrage in der Anfrageübersicht.

### Eigene Platz- und Kabinennamen als Freitext

Bei einer Platzbelegung lassen sich neben verwalteten Ressourcen auch **eigene Platz- und Kabinennamen als Freitext** eingeben. Im Platzfeld kannst du einen Vorschlag auswählen oder einen Namen eintippen, zum Beispiel „Trainingsplatz West“. Ein Tippen ins Feld öffnet die Vorschlagsliste; beim Schreiben werden die Vorschläge gefiltert. Mit **Platz hinzufügen** ergänzt du weitere Platzzeilen. Unter **Kabinen (optional)** lassen sich über **Kabine hinzufügen** ebenfalls zusätzliche Zeilen anlegen; gib den Kabinennamen direkt ein und optional einen Belegungstext wie „Heim“, „Gast“ oder „Schiedsrichter“.

![Spielbuchung mit frei eingegebenen Platz- und Kabinennamen](bilder/admin-platz-kabine-freitext-dialog.png)

Freie Namen werden als buchungsbezogene Ressourcen gespeichert und im gebuchten Zeitraum im passenden Kalender angezeigt. Sie erscheinen nicht als regulär verwaltete Ressource in den Einstellungen und stehen Trainern nicht zur Auswahl. Wenn ein Name dauerhaft verwaltet werden soll, lege ihn in den Einstellungen unter **Plätze** oder **Kabinen** an; ein bereits verwendeter buchungsbezogener Name wird dabei übernommen und seine Buchungen bleiben erhalten. Trainer können keine freien Namen eingeben; ihre Platzfelder erlauben nur die Auswahl vorhandener Plätze.

Die Kategorie beginnt mit **Training**. Wähle bei Bedarf eine andere Kategorie und eine aktive **Mannschaft** aus. Bei Spielen kannst du optional den **Gegner** angeben. Der **Hinweis** ist optional, wenn eine Mannschaft ausgewählt wurde, sonst erforderlich. Im Belegungsplan stehen Mannschaft und Gegner bei Spielen durch „/“ getrennt; der Hinweis erscheint in der nächsten Zeile. Ergänze Datum und Uhrzeit. Training ist standardmäßig 90 Minuten, Spiele 2,5 Stunden und Turniere 4 Stunden lang. Bei Spielen wird zusätzlich der verpflichtende Anstoß erfasst und in den Termindetails angezeigt. Er muss innerhalb des gebuchten Zeitraums liegen. Änderst du den Anstoß, verschieben sich Beginn und Ende mit; änderst du den Beginn, bleibt der Anstoß stehen. Für mehrere Tage aktiviere **mehrtägig** und gib das Enddatum an. Bei einer Fahrzeugbuchung wählst du genau ein verwaltetes Fahrzeug und optional eine Mannschaft aus; der **Fahrtzweck** ist immer erforderlich. Die Standarddauer beträgt 5 Stunden. Interne Notizen sind öffentlich nicht sichtbar. Platzserien können täglich, wöchentlich, monatlich oder jährlich wiederkehren; lege Intervall sowie Enddatum oder Terminanzahl fest. Eine Serie ist auf 5.000 Termine begrenzt. Bei einer Serie behält jeder Termin die Dauer des ersten Termins. Zeitliche Überschneidungen werden nicht verhindert.

Das Serienenddatum wird bei Beginn vor dem 1. August mit dem 31. Juli, sonst mit dem 31. Dezember desselben Jahres vorbelegt. Du kannst es ändern; bereits gespeicherte Serien behalten ihr Enddatum.

Ein eigener Platz- oder Kabinenname muss zwischen 1 und 120 Zeichen lang sein. Wähle **Platz hinzufügen** oder **Kabine hinzufügen**, wenn eine Buchung mehrere Ressourcen benötigt. Dieselbe Ressource kann innerhalb einer Buchung nicht doppelt zugeordnet werden.

## Anfragen prüfen, freigeben oder ablehnen

### Wann werden welche E-Mails verschickt?

| E-Mail-Art | Versandzeitpunkt |
| --- | --- |
| Buchungs- und Anfragebenachrichtigungen, zum Beispiel neue oder geänderte Anfragen, Entscheidungen sowie neue oder geänderte Mannschaftstermine | Liegt der Termin innerhalb der Dringlichkeitsfrist, versendet der nächste Scheduler-Lauf die Nachricht. Die Frist beträgt standardmäßig 48 Stunden. |
| Buchungs- und Anfragebenachrichtigungen zu weiter entfernten Terminen | In der nächsten Sammelmail ab einer der eingestellten Uhrzeiten (standardmäßig 16:00 Uhr). Je Empfänger wird automatisch höchstens eine Sammelmail pro eingestelltem Zeitpunkt versendet. |
| SpielPlus-Meldungen zu Spielen | Nach deiner Bestätigung werden sie gesammelt zum nächsten Sammelzeitpunkt an die konfigurierte SpielPlus-verantwortliche Person geschickt. |
| Einladungen, Passwort-Reset, Benachrichtigungen zu Registrierungsanfragen, Ablehnungen von Registrierungen und Test-E-Mails | Werden bei der jeweiligen Aktion direkt an den Mailtransport übergeben; sie warten nicht auf den Scheduler. |

Der Scheduler verwendet die Zeitzone Europe/Berlin. Der Versand erfolgt beim nächsten Lauf, nicht zwingend genau zur eingestellten Uhrzeit. Bei einem Fehler wird der nächste Versandversuch frühestens nach 15 Minuten fällig. Dringlichkeitsfrist und Sammelmail-Uhrzeiten lassen sich unter **Einstellungen → Benachrichtigungen** ändern. Mehrere Uhrzeiten werden durch Kommas getrennt eingetragen, zum Beispiel `09:00, 16:00`.

Für bereits begonnene Termine werden keine Buchungs- und Anfragebenachrichtigungen verschickt. Bei Serien werden nur noch nicht begonnene Termine berücksichtigt. Ist der für eine vorgemerkte Nachricht maßgebliche Termin vor dem Versand bereits begonnen, wird die Nachricht verworfen.

Auf der Seite **Einstellungen → Termine → Mailversand** kannst du mit **Mails versenden** und anschließend **Jetzt versenden** vorgemerkte Buchungsbenachrichtigungen und SpielPlus-Meldungen sofort verschicken, ohne auf den Scheduler zu warten. Die Zahl am Button wird regelmäßig aktualisiert, auch wenn der Scheduler zwischenzeitlich Mails verschickt hat. Danach wird die Anzahl der versendeten E-Mails angezeigt; fehlgeschlagene Nachrichten werden später automatisch erneut versucht. Vor der Bestätigung siehst du die E-Mails mit Empfänger, Betreff und dem frühesten Zeitpunkt für die automatische Verarbeitung; durch Aufklappen einer Zeile wird der Mailtext angezeigt. Links werden erst beim Versand erstellt. Die Vormerkungen können sich bis zum Versand noch ändern oder auf mehrere E-Mails aufteilen; gegebenenfalls werden auch ausstehende zeitkritische Benachrichtigungen erneut versucht. Auch nach einem bereits erfolgten Sammelversand kannst du neue, noch unversendete Meldungen vorzeitig versenden; bereits versendete Meldungen werden nicht erneut aufgenommen.

Vorgemerkte Benachrichtigungen über offene Buchungs- und Änderungsanfragen werden bei deren Bearbeitung aktualisiert. Nach einer Entscheidung entfällt die Aufforderung zur Bearbeitung; bei teilweise entschiedenen Serien bleiben die noch offenen Termine aufgeführt. Bereits versendete E-Mails ändern sich nicht. Ältere, nicht zuordenbare Vormerkungen zu Änderungs- und Stornierungsanfragen werden verworfen und nicht nachgesendet; offene Anfragen bleiben in der Anfrageübersicht sichtbar.

Unter **Einstellungen → Termine → Mailversand** siehst du vorgemerkte und versendete Buchungs-, Anfrage- und SpielPlus-Mails gemeinsam in einer Tabelle mit Empfänger, Betreff, Inhalt und Versandstatus. Ein Statussymbol kennzeichnet vorgemerkte bzw. versendete Mails; die Tabelle kann gemeinsam durchgeblättert werden. Die Vorschau vorgemerkter Mails kann sich bis zum Versand ändern. Persönliche Anmeldelinks werden im Versandarchiv nicht gespeichert. Das Buchungsmail-Archiv erfasst nur Mails, die nach Einführung der Übersicht versendet wurden. Versandte Buchungsmails werden standardmäßig nach 180 Tagen gelöscht; Admins können die Aufbewahrungsfrist unter **Einstellungen → Benachrichtigungen** ändern.

Klicke bei einer offenen Anfrage auf **Freigeben**, oder öffne sie mit einem Klick im Kalender. Prüfe Buchungsart, Mannschaft/Hinweis, Datum, Uhrzeit und Ressourcen. Bei einer Platzanfrage kannst du freie Plätze und optionale Kabinen ergänzen oder ändern; Änderungen werden beim Freigeben übernommen.

![Freigabedialog einer offenen Platzanfrage](bilder/admin-freigabe-dialog.png)

Wähle **Freigeben**, um die angezeigten Angaben zu bestätigen. Bei einem Spiel mit Gegner erscheint zusätzlich die SpielPlus-Rückfrage. Du kannst auswählen, ob das Spiel in SpielPlus angelegt werden soll und ob ein offizieller Schiedsrichter angesetzt werden soll; beide Optionen übernehmen zunächst die Vorgaben der eigenen Mannschaft und lassen sich für diesen Vorgang ändern. Mit **Ablehnen** lehnst du die Anfrage ab; die Aktion wird vorab bestätigt. Bei Serien betrifft die Entscheidung alle noch offenen Termine der Serie. Bei Anfragen mit mehreren Plätzen betrifft sie alle offenen Platzzuordnungen. Eine Änderung, Freigabe, Ablehnung oder Löschung über den Kalender kann sich dagegen nur auf den ausgewählten Termin beziehen.

Änderungs- und Stornierungsanfragen stehen unter der ursprünglichen Buchung. Prüfe den gewünschten Termin, Ressourcen, Kategorie und Serienumfang. **Freigeben** übernimmt die Änderung oder storniert das Spiel; **Ablehnen** lässt die Buchung unverändert. Bei einem Spiel mit Gegner erscheint beim Freigeben eine SpielPlus-Rückfrage mit den Mannschaftsvorgaben als Standard. Hat sich die Buchung seit der Anfrage geändert, kann sie nicht freigegeben werden; der Trainer muss die Anfrage erneut stellen.

## Bestätigte Buchungen verwalten

Öffne einen bestätigten Kalendereintrag und wähle **Ändern**, um Termin, Kategorie, Mannschaft, Gegner, Hinweis, Plätze, Kabinen, Fahrzeug, Wiederholung oder interne Notiz zu bearbeiten. Bei Spielen erscheint die SpielPlus-Rückfrage, wenn sich eigene Mannschaft, Gegner oder Anstoß ändern. Beim Löschen eines Spiels mit Gegner kannst du in der Bestätigung zusätzlich auswählen, ob die Absage an die SpielPlus-verantwortliche Person gemeldet werden soll; die Meldung wird gesammelt vorgemerkt. Die bisherige Mannschaft bleibt ausgewählt, auch wenn sie inzwischen nicht mehr aktiv ist. Bei Serienterminen bestimmst du, ob die Änderung oder Löschung nur diesen Termin oder diesen und zukünftige Termine betrifft. Nach erfolgreichem Speichern wird der Kalender aktualisiert. Beim Löschen einer Serie wählst du ebenfalls den Umfang; anschließend bestätigst du die Löschung. Wird der letzte Platz einer Platzbuchung entfernt, wird auch der Termin mit seinen Kabinenzuordnungen gelöscht.

Wenn du einen Termin direkt für eine Mannschaft anlegst oder relevante Buchungsdaten änderst, werden die Trainer der Mannschaft benachrichtigt. Je nach Terminvorlauf erfolgt die Meldung beim nächsten Scheduler-Lauf oder in der täglichen Sammelmail.

Direkt angelegte Buchungen erscheinen nicht in der Anfrageübersicht. Buchungsbenachrichtigungen werden für den Scheduler vorgemerkt. Ein späterer Versandfehler macht eine bereits gespeicherte Buchung nicht rückgängig.

Verwalter und Admins finden im Zahnrad-Menü unter **Einstellungen → Termine löschen** die Löschfunktion. Wähle **Alle Termine**, **Manuell angelegte Termine** oder **Importierte SpielPlus-Spiele** und danach **Alle Termine dieser Art** oder **Nur im Zeitraum**. Bei einem Zeitraum ist der lokale Buchungsbeginn maßgeblich; Von- und Bis-Datum sind eingeschlossen. Die Auswahl umfasst auch offene und abgeschlossene Anfragen. Sollten ältere SpielPlus-Importe nicht als solche gekennzeichnet sein, werden sie wie manuell angelegte Termine behandelt. Jede Löschung ist dauerhaft und muss zweimal bestätigt werden; E-Mails werden nicht versendet.

Admins öffnen über das Zahnrad und **Einstellungen** die gemeinsame Einstellungsseite. In der Bereichsauswahl stehen **Buchungen**, **SpielPlus**, **Benachrichtigungen**, **Kalender** und **Systemeinstellungen** bereit. Speichere Änderungen im jeweiligen Bereich, bevor du zu einem anderen wechselst. Unter **Systemeinstellungen** bearbeiten Admins die Anwendung und führen Datenbankupdates aus. Die Datenbank- und Mailkonfiguration werden in eigenen Dialogen bearbeitet und einzeln gespeichert. Über **Verbindung testen** wird die Datenbankverbindung mit den eingegebenen Angaben geprüft; beim Speichern erfolgt die Prüfung erneut. Über **Test-E-Mail senden** wird eine Nachricht an die angegebene Testadresse übergeben. Die Tests speichern die Eingaben nicht; prüfe den Eingang der Test-E-Mail einschließlich Spam-Ordner. Passwörter werden nicht angezeigt; bei unverändertem Benutzernamen behalten leere Passwortfelder die gespeicherten Werte. Erstelle vor Datenbankupdates eine Sicherung.

Unter **Buchungen** sind Buchungsdauern Vorschläge für Buchungen und Anfragen; die Zeitauswahl verwendet ein festes 15-Minuten-Raster, Zeiten können weiterhin frei eingegeben werden. Unter **SpielPlus** gibst du im Abschnitt für die verantwortliche Person Name und E-Mail-Adresse gemeinsam ein oder lässt beide Felder leer. Ist die E-Mail-Adresse gesetzt, können Verwalter beim Speichern oder Freigeben eines Spiels mit Gegner eine SpielPlus-Mail vormerken. Die Mail enthält auch den Platz oder die Plätze des Spiels. Änderungen an eigener Mannschaft, Gegner oder Anstoß lösen dieselbe Rückfrage aus. Wird ein vorgemerktes Spiel vor dem Versand geändert, wird dessen Meldung aktualisiert statt eine weitere anzulegen. Wird es vor dem Versand gelöscht, entfällt eine noch unversendete Neuanlage; war das Spiel bereits gemeldet, kann stattdessen eine Absage vorgemerkt werden. Die Meldungen werden gebündelt zum nächsten Sammelzeitpunkt verschickt. SpielPlus-Vorgaben gelten für Mannschaften ohne bereits gespeicherte eigene Vorgaben. Der Kalender erweitert seinen Standardzeitraum automatisch für Termine außerhalb des Bereichs. Geänderte Sammelmail-Uhrzeiten gelten für neue Vormerkungen, eine geänderte Dringlichkeitsfrist auch für bestehende.

Unter **SpielPlus** können Admins außerdem die gespeicherten Importeinstellungen aller Mannschaften nach Bestätigung löschen. Mannschafts- und Platzzuordnungen sowie individuelle Zeiten werden entfernt; bestehende Termine und allgemeine Vorgaben bleiben erhalten.

## Mannschaften verwalten

Verwalter und Admins öffnen die Mannschaftsliste über **Einstellungen → Mannschaften**. Name, **Spiele in SpielPlus**, **Schiedsrichter ansetzen** und Status können direkt in der Tabelle geändert werden. Gib neue Mannschaften in den Zeilen am Tabellenende ein: Sobald du eine Zeile bearbeitest, erscheint die nächste freie Zeile. So kannst du mehrere Mannschaften ohne Personenzuordnung gleichzeitig anlegen. Mit **Speichern** ober- oder unterhalb der Tabelle werden alle Änderungen und neuen Mannschaften gemeinsam übernommen. Beide Knöpfe sind nur aktiv, solange ungespeicherte Änderungen vorliegen. Nach dem Speichern öffnet **Personen zuordnen** den Dialog für die Personenzuordnung einer Mannschaft. Die beiden Spielangaben sind bei neuen Mannschaften zunächst ausgeschaltet und dienen als Vorgaben in der SpielPlus-Rückfrage. Sie lösen keine Spielanlage oder Schiedsrichteransetzung ohne deine Bestätigung aus. Im Zuordnungsdialog kannst du Personen nach Name oder Benutzername suchen und durch Anklicken ihrer Zeile zuordnen oder abwählen. **Nur Zugeordnete** zeigt die aktuelle Auswahl; sie bleibt auch beim Ändern der Suche erhalten. Deaktivierte Mannschaften stehen für neue Traineranfragen nicht zur Auswahl. Beim Löschen werden ihre Zuordnungen entfernt; bestehende Buchungen behalten ihren Mannschaftsnamen.

## Admin: Benutzer und Ressourcen

Das Zahnrad neben dem Benutzernamen öffnet die Einstellungen. Die Menüpunkte sind nach **Benutzer**, **Ressourcen** und **Termine** gruppiert; die Buchungsarten stehen unter **Ressourcen**. Verwalter sehen die für ihre Rolle verfügbaren Punkte.

### Benutzerverwaltung

Unter **Benutzerverwaltung** kannst du nach Name, Benutzername oder E-Mail suchen, Benutzer einladen, Benutzer ohne E-Mail-Adresse anlegen, Rollen und Kontostatus verwalten sowie Passwörter zurücksetzen. Zusätzlich siehst du den Zeitpunkt der letzten erfolgreichen Anmeldung. Die Erfassung beginnt nach Ausführung der entsprechenden Datenbankmigration; frühere Logins sind nicht enthalten. Einzelne Anmeldeereignisse werden nach sieben Tagen automatisch gelöscht, der letzte Anmeldezeitpunkt bleibt erhalten. Die Anlegedialoge verwenden dieselbe Mannschaftsauswahl wie **Benutzer ändern**. Beim Einladen kann die Einstellung für Buchungsbenachrichtigungen gewählt werden; ein Link zum selbstständigen Einrichten des Passworts wird verschickt und der Status ist zunächst **Eingeladen**. Beim Anlegen ohne E-Mail-Adresse vergibst du ein Startpasswort; das Konto ist sofort aktiv. Der letzte aktive Admin kann nicht gelöscht werden. Beim Löschen eines Benutzers bleiben Buchungen und Buchungshistorie bestehen.

**Benutzer ändern** verwendet dieselben Profilfelder und dieselbe Mannschaftsauswahl wie **Mein Profil**. Zusätzlich können Rolle und Status verwaltet werden; die eigene Administratorrolle und der eigene Status sind dabei geschützt.

Im eigenen Profil und beim Bearbeiten eines Benutzers lassen sich E-Mail-Benachrichtigungen zu Buchungen abschalten. Vorgemerkte Buchungsmails werden dabei verworfen und nicht nachgesendet. Einladungen, Passwort-Reset und Benachrichtigungen über Registrierungsanfragen bleiben aktiv.

### Plätze, Fahrzeuge und Kabinen

In der Ressourcenverwaltung kannst du Ressourcen hinzufügen, umbenennen, deaktivieren oder wieder aktivieren sowie die Reihenfolge innerhalb einer Kategorie ändern. Deaktivierte Ressourcen können nicht neu gebucht werden. Aktive Standardkabinen erscheinen immer im Kabinenplan; andere Kabinen erscheinen bei Belegung. Zum Sortieren kannst du den Griff ziehen oder per Tastatur bedienen. Die Reihenfolge gilt im Kalender; freie Namen folgen alphabetisch.

Wenn ein vorhandener Freitextname dauerhaft verwendet werden soll, lege ihn hier als Ressource an. Wird ein Platz oder eine Kabine auf einen bereits verwendeten freien Namen umbenannt, übernimmt die Anwendung dessen Buchungen auf die verwaltete Ressource. Beim Löschen einer Ressource werden auch die mit ihr verknüpften Buchungen entfernt.

### Buchungsarten

Unter **Buchungsarten** kannst du die verfügbaren Kategorien konfigurieren. Die Auswahl der Buchungsart im Dialog steuert Kategorie, Farbe und Darstellung der Kalendereinträge.

## Profil und Kalenderausgabe

**Mein Profil** im Benutzermenü ermöglicht allen angemeldeten Benutzern, Namen, Mannschaften und E-Mail-Adresse in einem Dialog zu ändern. Mannschaften lassen sich einzeln auswählen, hinzufügen und über den Papierkorb entfernen. Der Benutzername kann dort nicht geändert werden. Über **Passwort ändern** im Benutzermenü können alle angemeldeten Benutzer in einem Dialog mit ihrem aktuellen Passwort ein neues Passwort festlegen.

In der Kabinenansicht kannst du über die PDF-Schaltfläche das Standard- oder Turnierformat für den gewählten Tag beziehungsweise die Woche ausgeben.

## Unterschiede zwischen Verwalter und Admin

Verwalter können Mannschaften und Platz-, Kabinen- und Fahrzeugbelegungen verwalten sowie Anfragen freigeben oder ablehnen. Admins haben zusätzlich Zugriff auf Benutzerverwaltung, Ressourcen, Buchungsarten und weitere Optionen zum Löschen von Terminen nach Zeitraum. Die Registrierungsanleitung ist separat unter [Registrierungsprozess](/anleitung/registrierung/) verfügbar.
