# Projektanweisungen

## Fachliche Anforderungen

Änderungen an Buchungen müssen immer auch analog für Buchungsanfragen umgesetzt werden und amgekehrt. Das betrifft insbesondere die Buchungslogik, die Buchungsübersicht und die Buchungsdetails. Sofern sinnvoll sollen Änderungen an Platzbuchungen auch für die Buchungen von Fahrten umgesetzt werden und umgekehrt.

Änderungen am Benutzerprofil müssen immer auch für die Benutzerverwaltung umgesetzt werden und umgekehrt. Das betrifft insbesondere die Profilfelder, die Mannschaftsauswahl. Rolle und Status sind nur sichtbar, wenn man den Dialog aus der Benutzerverwaltung öffnet.

## Aufgabenabschluss

Wenn bei der aktuellen Aufgabe Code geändert wurde, führe vor der abschließenden Antwort im Projektverzeichnis `docker compose up --build -d` aus. Warte, bis der Befehl beendet ist, und prüfe, ob die Dienste laufen und die Anwendung antwortet. Falls das Erstellen, Starten oder Prüfen fehlschlägt, melde den Fehler ausdrücklich, statt die Aufgabe als erfolgreich abgeschlossen zu bezeichnen.

## Behandlung von Migrationen im Code

Baue keinen Code ein der eine Unterscheidung macht, ob Migrationen bereits durchgeführt wurden oder nicht. Migrationen müssen immer vom Administrator beim Einrichten der Anwendung oder bei einem Update durchgeführt werden. Migrationen dürfen nicht automatisch beim Start der Anwendung durchgeführt werden. Die einzige Ausnahme ist, wenn die Anwendung durch ein fehlendes Update oder eine fehlende Migration nicht mehr startet. In diesem Fall darf die Anwendung nur die Migrationen durchführen, die notwendig sind, um wieder zu starten. Alle anderen Migrationen müssen weiterhin manuell durchgeführt werden.

Lokal bei der Entwicklung sollen Migrationen automatisch durchgeführt werden, damit die Anwendung auch lokal immer startet. Dies darf aber nicht in der produktiven Umgebung passieren.