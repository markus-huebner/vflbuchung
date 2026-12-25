# Anleitung für den SpielPlus-Import

Diese Anleitung führt vom CSV-Export in SpielPlus bis zum Import der Spiele in die Platz- und Busbelegung. Der Import ist für Verwalter und Admins verfügbar.

## Spielplan in SpielPlus exportieren

Öffne in SpielPlus den **Vereinsspielplan**. Stelle **Datum von** und **Datum bis** so ein, dass der gewählte Zeitraum höchstens drei Monate umfasst. Wähle bei **Heim/Gast/Verantwortlich** unbedingt **Heimspiele** und klicke auf **Suchen**.

![SpielPlus-Suchmaske mit einem Zeitraum von höchstens drei Monaten und der Auswahl „Heimspiele“](bilder/SpielPlus-Suchmaske.png)

Prüfe die angezeigten Spiele und klicke unten auf **Export**. SpielPlus erzeugt eine CSV-Datei. Diese Datei verwendest du anschließend als Importdatei in der Platz- und Busbelegung.

![SpielPlus-Ergebnisliste mit markierter Schaltfläche „Export“](bilder/SpielPlus-Suchen.png)

## CSV-Datei hochladen

Melde dich als Verwalter oder Admin an und öffne **Einstellungen → SpielPlus-Import**. Wähle die von SpielPlus exportierte CSV-Datei aus und klicke auf **Vorschau anzeigen**. Die Datei darf maximal 2 MB groß sein. Nach dem Hochladen zeigt die Vorschau den Dateinamen und die erkannten Spiele.

![SpielPlus-Import mit Dateiauswahl und Vorschau der erkannten Spiele](bilder/SpielPlus-Import-Vorschau.png)

Es werden nur ausgewählte Spiele mit Kaufering als Spielort importiert. Geeignete Spiele sind zunächst ausgewählt. Nicht erkannte Mannschaftsarten und ungültige Angaben werden mit einem Grund angezeigt und ausgelassen. Verlegte Spiele, bereits importierte Spiele und Spiele an anderen Orten werden in der Vorschau standardmäßig ausgeblendet. Du kannst diese Gruppen unter **Spieltermine anzeigen** einblenden. Geänderte Spiele bleiben sichtbar.

In der Spielübersicht werden SpielPlus-Heimmannschaft und Mannschaftsart gemeinsam unter **Heimmannschaft (SpielPlus)** angezeigt. Eine zugeordnete Vereinsmannschaft steht direkt daneben unter **Mannschaft**.

## Mannschaften und Plätze zuordnen

Die Tabelle **Platzzuordnung nach Mannschaft** zeigt Mannschaftsart, SpielPlus-Heimmannschaft, zugeordnete Mannschaft, Plätze sowie Warm-up und Spieldauer. Fehlende Zuordnungen sind rot hinterlegt und mit **Keine Zuordnung** gekennzeichnet. Die Zuordnung berücksichtigt Mannschaften aus Spielen mit Kaufering als Ort – unabhängig davon, ob Kaufering als Heimmannschaft eingetragen ist.

Klicke bei einer Mannschaft auf **Bearbeiten**, um eine aktive Mannschaft aus der Mannschaftsliste sowie Plätze, Warm-up und Spieldauer festzulegen. Für jedes ausgewählte Spiel sind eine aktive Mannschaft und mindestens ein Platz erforderlich. Fehlt die benötigte Mannschaft, kannst du sie über **Mannschaft anlegen** in einem eigenen Dialog erstellen; sie wird anschließend direkt ausgewählt. Das Anlegen ist unabhängig vom Speichern der Importeinstellungen und bleibt auch beim Abbrechen erhalten. Ältere interne Freitextnamen bleiben bis zum erneuten Speichern der Zuordnung erhalten, ersetzen aber nicht die erforderliche Mannschaftszuordnung. Wird eine zugeordnete Mannschaft deaktiviert oder gelöscht, wähle vor dem Import eine andere aktive Mannschaft. Standardmäßig sind 60 Minuten Warm-up und 90 Minuten Spieldauer bis zur E-Jugend beziehungsweise 120 Minuten ab der D-Jugend und für Erwachsene eingestellt. Admins können diese Vorgaben ändern; bereits gespeicherte Mannschaftseinstellungen bleiben erhalten. Warm-up kann 0 bis 720 Minuten und die Spieldauer 1 bis 720 Minuten betragen. **Speichern** übernimmt die Einstellungen sofort und sitzungsübergreifend, auch wenn du die Spiele noch nicht importierst. **Abbrechen** verwirft deine Änderungen an den Importeinstellungen.

Admins können unter **Einstellungen → Buchungen und SpielPlus → Importeinstellungen löschen** nach einer Bestätigung alle gespeicherten Mannschafts- und Platzzuordnungen sowie Zeiten löschen. Importierte Termine, Mannschaften und allgemeine Vorgaben bleiben erhalten. Anschließend gelten die allgemeinen Zeitvorgaben; Mannschaften und Plätze müssen neu zugeordnet werden. Offene Importvorschauen in allen Sitzungen schließen und die Datei erneut auswählen.

Die **Spieldauer inkl. Pausen** umfasst auch die Spielpausen. Die **Gesamtdauer** zeigt automatisch die Summe aus Warm-up und Spieldauer.

![Dialog zum Bearbeiten der Mannschafts-, Platz- und Zeiteinstellungen im SpielPlus-Import](bilder/SpielPlus-Import-Mannschaft.png)

Gleichnamige Mannschaften unterschiedlicher Mannschaftsarten werden getrennt behandelt. Eine Mannschaft kann über ihr Kontrollkästchen gesammelt an- oder abgewählt werden. Das Kontrollkästchen **Alle** in der Spieltabelle wählt alle geeigneten Spiele an oder ab. Einzelne Spiele kannst du über das Kontrollkästchen in der ersten Tabellenspalte auswählen. Fehlende Mannschafts- oder Platzzuordnungen werden für ausgewählte Spiele im Status angezeigt und verhindern deren Import.

Die Vorschau zu einem Spiel öffnest oder schließt du über **Vorschau** oder per Doppelklick auf die Spielzeile. Sie zeigt Mannschaft und Gegner, Belegungszeitraum, Anstoß und Plätze. Der Gegner wird bei zugeordneter Mannschaft auf 120 Zeichen, der gemeinsame Titel ohne Zuordnung auf 180 Zeichen begrenzt; die Vorschau weist auf Kürzungen hin. Überschneidungen werden nicht verhindert.

## Spiele importieren und Änderungen prüfen

Prüfe die Auswahl und die Buchungsvorschauen und klicke auf **Ausgewählte Spiele importieren oder aktualisieren**. Ausgewählte neue Spiele werden angelegt. Bereits importierte Spiele ohne Änderungen werden übersprungen; geänderte Spiele können aktualisiert werden.

Spiele mit „verlegt“ in der Spielstätte sowie doppelte Spielkennungen innerhalb derselben Datei werden ausgeschlossen. Bereits importierte Spiele werden anhand ihrer gespeicherten Spielkennung erkannt. Nach dem Löschen einer importierten Buchung ist ein erneuter Import möglich. Frühere Importe ohne gespeicherte Kennung können nicht automatisch geprüft werden. Spiele ohne Kennung können nicht auf Duplikate geprüft werden.

Bei neuen Importen mit Spielkennung werden die SpielPlus-Daten für einen späteren Vergleich gespeichert. Mannschaft und Gegner werden getrennt in der Buchung gespeichert; der Hinweis bleibt frei. Geänderte Spiele sind gelb markiert; die Vorschau zeigt alte und neue Werte. Auch Änderungen an Mannschaftseinstellungen – etwa an Mannschaft, Belegungszeit oder Plätzen – können eine bestehende Buchung als geändert markieren. Beim Aktualisieren werden die aktuellen Importwerte übernommen; Hinweise, interne Notizen und Kabinen bleiben erhalten. Auch beim Aktualisieren muss eine aktive Mannschaft zugeordnet sein. Bei älteren Importen ohne gespeicherte Spieldaten vergleicht die Anwendung stattdessen die vorhandenen Buchungsdaten mit den aktuellen Importwerten. Verlegte Spiele werden nicht aktualisiert.

Änderungen an einer Platzzuordnung werden erst auf bestehende Buchungen übertragen, wenn du die betroffenen Spiele auswählst und importierst. Bei einer reinen Platzänderung bleiben die übrigen Buchungsdaten erhalten.

## Importierte SpielPlus-Termine löschen

Verwalter und Admins können importierte SpielPlus-Termine löschen. Öffne **Einstellungen → Termine löschen**, wähle zuerst **Importierte SpielPlus-Spiele** und danach **Alle Termine dieser Art** oder **Nur im Zeitraum**. Bei einem Zeitraum ist der lokale Buchungsbeginn maßgeblich; beide Datumsgrenzen sind eingeschlossen. Sollten ältere Importe nicht als solche gekennzeichnet sein, werden sie wie manuell angelegte Termine behandelt. Prüfe die Auswahl sorgfältig und bestätige die Löschung zweimal. Verwalter und Admins können auch manuell angelegte oder alle Termine löschen.

Die Löschung ist dauerhaft und versendet keine E-Mails. Als SpielPlus-Termine erkennt die Anwendung nur Importe, deren Herkunft seit Einführung dieser Auswahl gespeichert wird. Frühere Importe können nicht automatisch erkannt und über diese Auswahl nicht gezielt gelöscht werden.
