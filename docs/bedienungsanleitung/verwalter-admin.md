# Anleitung für Verwalter und Admins

Verwalter können Buchungen anlegen, Anfragen bearbeiten und bestätigte Termine verwalten. Admins können das ebenfalls und zusätzlich Benutzer, Ressourcen und Buchungsarten administrieren.

## Kalender und Anfrageübersicht

![Kalender mit offener Anfrage und Aktionen für Verwalter](bilder/admin-kalender-anfragen.png)

Im Ansichtsmenü wechselst du unter **Belegung** zwischen Plätzen, Kabinen und Fahrzeugen. **Tag** und **Woche** wählst du dort unter **Zeitraum**. Die Tagesansicht zeigt standardmäßig 10:00 bis 21:00 Uhr und erweitert den Zeitraum automatisch, wenn ein Termin darüber hinausgeht. Die Anfrageübersicht zeigt offene Buchungs- und Änderungsanfragen; **Alle Anfragen anzeigen** blendet zusätzlich abgeschlossene Einträge ein. Den Trenner neben dem Kalender kannst du mit der Maus oder Tastatur verschieben.

## Buchungen direkt anlegen

Klicke auf **+ Buchung** (auf kleinen Bildschirmen **+**) und wähle **Platzbuchung** oder **Fahrzeugbuchung**. Eine direkt angelegte Buchung wird sofort bestätigt und erscheint nicht als Anfrage in der Anfrageübersicht.

### Eigene Platz- und Kabinennamen als Freitext

Bei einer Platzbelegung lassen sich neben verwalteten Ressourcen auch **eigene Platz- und Kabinennamen als Freitext** eingeben. Im Platzfeld kannst du einen Vorschlag auswählen oder einen Namen eintippen, zum Beispiel „Trainingsplatz West“. Mit **Platz hinzufügen** ergänzt du weitere Platzzeilen. Unter **Kabinen (optional)** lassen sich über **Kabine hinzufügen** ebenfalls zusätzliche Zeilen anlegen; gib den Kabinennamen direkt ein und optional einen Belegungstext wie „Heim“, „Gast“ oder „Schiedsrichter“.

![Buchungsdialog mit frei eingegebenen Platz- und Kabinennamen](bilder/admin-platz-kabine-freitext-dialog.png)

Freie Namen werden als buchungsbezogene Ressourcen gespeichert und im gebuchten Zeitraum im passenden Kalender angezeigt. Sie erscheinen nicht als regulär verwaltete Ressource in den Einstellungen und stehen Trainern nicht zur Auswahl. Wenn ein Name dauerhaft verwaltet werden soll, lege ihn in den Einstellungen unter **Plätze** oder **Kabinen** an; ein bereits verwendeter buchungsbezogener Name wird dabei übernommen und seine Buchungen bleiben erhalten. Trainer können keine freien Namen eingeben; ihre Platzfelder erlauben nur die Auswahl vorhandener Plätze.

Wähle die Kategorie **Training**, **Spiel** oder **Extern**, ergänze Mannschaft/Hinweis, Datum und Uhrzeit. Training ist standardmäßig 90 Minuten, Spiele 2,5 Stunden und Turniere 4 Stunden lang. Bei Spielen wird zusätzlich der verpflichtende Anstoß erfasst und in den Termindetails angezeigt. Er muss innerhalb des gebuchten Zeitraums liegen und wird bei einer Verschiebung des Beginns entsprechend mitverschoben. Für mehrere Tage aktiviere **mehrtägig** und gib das Enddatum an. Bei einer Fahrzeugbuchung wählst du das Fahrzeug und gibst Mannschaft/Hinweis sowie den Zeitraum an; die Standarddauer beträgt 5 Stunden. Interne Notizen sind öffentlich nicht sichtbar. Platzserien können täglich, wöchentlich, monatlich oder jährlich wiederkehren; lege Intervall sowie Enddatum oder Terminanzahl fest. Eine Serie ist auf 5.000 Termine begrenzt. Bei einer Serie behält jeder Termin die Dauer des ersten Termins. Zeitliche Überschneidungen werden nicht verhindert.

Ein eigener Platz- oder Kabinenname muss zwischen 1 und 120 Zeichen lang sein. Wähle **Platz hinzufügen** oder **Kabine hinzufügen**, wenn eine Buchung mehrere Ressourcen benötigt. Dieselbe Ressource kann innerhalb einer Buchung nicht doppelt zugeordnet werden.

## Spiele aus SpielPlus importieren

Verwalter und Admins öffnen **Einstellungen → SpielPlus-Import**, wählen den SpielPlus-CSV-Export (maximal 2 MB) und zeigen die Vorschau an. Unter **Spieltermine anzeigen** können bereits importierte, verlegte und nicht in Kaufering stattfindende Spiele getrennt ein- und ausgeblendet werden. Alle drei Gruppen sind zunächst ausgeblendet. Geänderte Spiele bleiben sichtbar. Über die Kontrollkästchen in der Spalte **Import** können die Spiele einzeln ausgewählt werden; geeignete Spiele sind zunächst markiert. **Alle** in der Tabellenüberschrift wählt alle geeigneten Spiele an oder ab. In der Platzzuordnung kann außerdem jede Mannschaft mit ihrem Kontrollkästchen gesammelt an- oder abgewählt werden. Importiert werden nur ausgewählte Spiele mit Kaufering als Spielort. Nicht erkannte Mannschaftsarten oder ungültige Angaben werden mit Grund angezeigt und ausgelassen.

Die Platzzuordnung berücksichtigt ausschließlich Mannschaften aus Spielen mit Kaufering als Ort, unabhängig vom Namen der Heimmannschaft und auch wenn ihre Spiele verlegt oder bereits importiert sind. Spiele an anderen Orten erscheinen nicht in der Platzzuordnung.

Der Name der ausgewählten Datei wird bei der Vorschau angezeigt. Ein Doppelklick auf eine Spielzeile öffnet oder schließt deren Buchungsvorschau; alternativ steht die Schaltfläche **Vorschau** zur Verfügung.

Die Tabelle zur Platzzuordnung zeigt Mannschaftsart, Heimmannschaft, internen Namen, Plätze und Zeiten. Fehlende Platzzuordnungen und nicht ermittelte Spielzeiten haben einen hellroten Hintergrund. Über **Bearbeiten** änderst du den internen Namen sowie Plätze, Warm-up und Spieldauer. Der interne Name ist anfangs der SpielPlus-Name und wird zusammen mit der Gastmannschaft in die Buchung übernommen. Vorgaben sind 60 Minuten Warm-up und 90 Minuten Spieldauer bis E-Jugend beziehungsweise 120 Minuten ab D-Jugend und für Erwachsene. Warm-up ist zwischen 0 und 720 Minuten, Spieldauer zwischen 1 und 720 Minuten möglich. **Speichern** übernimmt diese Einstellungen sofort und sitzungsübergreifend, auch ohne Import; bestehende Buchungen werden erst durch den anschließenden Import ausgewählter Änderungen aktualisiert. **Abbrechen** verwirft Änderungen. Gleichnamige Mannschaften unterschiedlicher Mannschaftsarten werden getrennt zugeordnet. Für jedes ausgewählte Spiel muss mindestens ein Platz zugeordnet sein. Über **Vorschau** lassen sich die Buchungsdaten als Karte aufklappen. Ausgewählte Spiele mit Platzzuordnung sind grün markiert, abgewählte importierbare Spiele grau und nicht importierbare oder ausgewählte Spiele ohne Platzzuordnung rot. Überschneidungen werden nicht verhindert.

Spiele mit „verlegt“ in der Spielstätte sowie Duplikate anhand der Spielkennung werden ausgeschlossen. Innerhalb der Datei bleibt der erste gültige Datensatz einer Spielkennung auswählbar. Bereits importierte Spiele werden über die beim Import gespeicherte Kennung erkannt; nach Löschen der Buchung ist ein erneuter Import möglich. Spielkennungen früherer Importe wurden nicht gespeichert und können nicht automatisch geprüft werden. Spiele ohne Kennung bleiben importierbar, können aber nicht auf Duplikate geprüft werden.

Für neu importierte Spiele mit Spielkennung werden die SpielPlus-Daten für einen späteren Vergleich gespeichert. Ändert sich ein weiterhin importierbares Spiel oder weicht dessen Buchung durch geänderte Einstellungen bei Titel, Belegungszeiten oder Plätzen ab, erscheint es gelb; die Vorschau zeigt die Änderungen mit alten und neuen Werten. Auch manuell abweichende Titel, Anstoß- oder Belegungszeiten werden als Änderung angezeigt und beim Aktualisieren durch die aktuellen Importwerte ersetzt. Ausgewählte Änderungen aktualisieren die bestehende Buchung mit den aktuellen Mannschafts-, Platz- und Zeiteinstellungen. Interne Notizen und Kabinen bleiben erhalten. Bei älteren Importen ohne gespeicherte Spieldaten ist kein zuverlässiger Vergleich der SpielPlus-Daten möglich. Stattdessen werden die vorhandenen Buchungsdaten mit den aktuellen Importwerten verglichen; dabei können auch Änderungen der SpielPlus-Daten als Buchungsänderungen erscheinen. Verlegte Spiele bleiben vom Import ausgeschlossen und bestehende Buchungen unverändert.

Die Mannschaftseinstellungen stehen auch für bereits importierte Spiele in der Datei zur Verfügung. Wird die Platzzuordnung geändert, erscheinen betroffene Buchungen als geändert und zeigen die bisherigen und neuen Plätze in der Vorschau. Die Zuordnung wird erst beim Import der ausgewählten Spiele auf die bestehenden Buchungen übertragen; bei einer reinen Platzänderung bleiben die übrigen Buchungsdaten erhalten.

Der Buchungstitel ist auf 180 Zeichen begrenzt. Sind die Mannschaftsnamen zusammen länger, werden sie für den Buchungstitel gekürzt; die vollständigen SpielPlus-Angaben bleiben in der Importtabelle sichtbar. Die Vorschau zeigt den tatsächlich importierten Titel und weist auf die Kürzung hin.

## Anfragen prüfen, freigeben oder ablehnen

Öffne eine offene Anfrage in der Übersicht oder klicke auf **Freigeben**. Prüfe Buchungsart, Mannschaft/Hinweis, Datum, Uhrzeit und Ressourcen. Bei einer Platzanfrage kannst du freie Plätze und optionale Kabinen ergänzen oder ändern; Änderungen werden beim Freigeben übernommen.

![Freigabedialog einer offenen Platzanfrage](bilder/admin-freigabe-dialog.png)

Wähle **Freigeben**, um die angezeigten Angaben zu bestätigen. Mit **Ablehnen** lehnst du die Anfrage ab; die Aktion wird vorab bestätigt. Bei Serien betrifft die Entscheidung alle noch offenen Termine der Serie. Bei Anfragen mit mehreren Plätzen betrifft sie alle offenen Platzzuordnungen. Eine Änderung, Freigabe, Ablehnung oder Löschung über den Kalender kann sich dagegen nur auf den ausgewählten Termin beziehen.

Änderungsanfragen stehen unter der ursprünglichen Buchung. Prüfe den gewünschten Termin, Ressourcen, Kategorie und Serienumfang. **Freigeben** übernimmt die Änderung; **Ablehnen** lässt die Buchung unverändert. Hat sich die Buchung seit der Anfrage geändert, kann sie nicht freigegeben werden; der Trainer muss die Anfrage erneut stellen.

## Bestätigte Buchungen verwalten

Öffne einen bestätigten Kalendereintrag und wähle **Ändern**, um Termin, Kategorie, Plätze, Kabinen, Fahrzeug, Wiederholung oder interne Notiz zu bearbeiten. Bei Serienterminen bestimmst du, ob die Änderung nur diesen Termin oder diesen und zukünftige Termine betrifft. Nach erfolgreichem Speichern wird der Kalender aktualisiert. Beim Löschen einer Serie wählst du ebenfalls den Umfang; anschließend bestätigst du die Löschung. Wird der letzte Platz einer Platzbuchung entfernt, wird auch der Termin mit seinen Kabinenzuordnungen gelöscht.

Direkt angelegte Buchungen erscheinen nicht in der Anfrageübersicht. Wenn eine Aktion eine E-Mail-Benachrichtigung auslöst, zeigt die Anwendung während der Verarbeitung einen Wartehinweis und danach Erfolg oder einen Versandfehler an. Ein Versandfehler macht eine bereits gespeicherte Buchung nicht rückgängig.

Admins können unter **Einstellungen → Zeitraum löschen** alle Termine, nur bestätigte Buchungen, nur offene Anfragen oder nur importierte SpielPlus-Spiele für einen Zeitraum löschen. Maßgeblich ist der lokale Buchungsbeginn; Von- und Bis-Datum sind eingeschlossen. Alternativ löscht **Alle Termine in der Datenbank löschen (ohne Zeitraum)** sämtliche Termine einschließlich offener und abgeschlossener Anfragen, ohne Datumsangaben. Die Herkunft wird erst seit Einführung dieser Auswahl gespeichert: Frühere Importe lassen sich nicht zuverlässig erkennen und sind von der Auswahl „Importierte SpielPlus-Spiele“ ausgenommen. Die Löschung ist dauerhaft, versendet keine E-Mails und erfordert zwei Bestätigungen.

## Admin: Benutzer und Ressourcen

Das Zahnrad neben dem Benutzernamen öffnet die Einstellungen. Die Menüpunkte sind nach **Benutzer**, **Ressourcen** und **Termine** gruppiert; die Buchungsarten stehen unter **Ressourcen**. Verwalter sehen die für ihre Rolle verfügbaren Punkte.

### Benutzerverwaltung

Unter **Benutzerverwaltung** kannst du nach Name, Benutzername oder E-Mail suchen, Benutzer einladen, Benutzer ohne E-Mail-Adresse anlegen, Rollen und Kontostatus verwalten sowie Passwörter zurücksetzen. Beim Einladen wird ein Link zum selbstständigen Einrichten des Passworts verschickt. Beim Anlegen ohne E-Mail-Adresse vergibst du ein Startpasswort. Der letzte aktive Admin kann nicht gelöscht werden. Beim Löschen eines Benutzers bleiben Buchungen und Buchungshistorie bestehen.

### Plätze, Fahrzeuge und Kabinen

In der Ressourcenverwaltung kannst du Ressourcen hinzufügen, umbenennen, deaktivieren oder wieder aktivieren sowie die Reihenfolge innerhalb einer Kategorie ändern. Deaktivierte Ressourcen können nicht neu gebucht werden. Aktive Standardkabinen erscheinen immer im Kabinenplan; andere Kabinen erscheinen bei Belegung. Zum Sortieren kannst du den Griff ziehen oder per Tastatur bedienen. Die Reihenfolge gilt im Kalender; freie Namen folgen alphabetisch.

Wenn ein vorhandener Freitextname dauerhaft verwendet werden soll, lege ihn hier als Ressource an. Wird ein Platz oder eine Kabine auf einen bereits verwendeten freien Namen umbenannt, übernimmt die Anwendung dessen Buchungen auf die verwaltete Ressource. Beim Löschen einer Ressource werden auch die mit ihr verknüpften Buchungen entfernt.

### Buchungsarten

Unter **Buchungsarten** kannst du die verfügbaren Kategorien konfigurieren. Die Auswahl der Buchungsart im Dialog steuert Kategorie, Farbe und Darstellung der Kalendereinträge.

## Profil und Kalenderausgabe

**Mein Profil** im Benutzermenü ermöglicht allen angemeldeten Benutzern, Namen und E-Mail-Adresse zu ändern. Der Benutzername kann dort nicht geändert werden.

In der Kabinenansicht kannst du über die PDF-Schaltfläche das Standard- oder Turnierformat für den gewählten Tag beziehungsweise die Woche ausgeben.

## Unterschiede zwischen Verwalter und Admin

Verwalter können Platz-, Kabinen- und Fahrzeugbelegungen verwalten sowie Anfragen freigeben oder ablehnen. Admins haben zusätzlich Zugriff auf Benutzerverwaltung, Ressourcen, Buchungsarten und das Löschen von Terminen nach Zeitraum. Die Registrierungsanleitung ist separat unter [Registrierungsprozess](/anleitung/registrierung/) verfügbar.
