---
name: commit-nachricht-erstellen
description: Erstellt eine kurze deutsche Conventional-Commit-Nachricht für vorhandene Änderungen. Verwenden, wenn eine Commit-Nachricht formuliert werden soll.
---

# Commit-Nachricht erstellen

1. Prüfe die für den Commit vorgesehenen Änderungen. Wenn Änderungen gestaged sind, verwende den Staging-Bereich; andernfalls verwende die Änderungen im Arbeitsverzeichnis. Berücksichtige einen ausdrücklich angegebenen Änderungsumfang.
2. Gib eine einzelne kurze Nachricht im Format `<typ>[(scope)]: <deutsche Beschreibung>` aus. Wähle einen passenden Conventional-Commit-Typ wie `feat`, `fix`, `docs`, `refactor` oder `test` und ergänze einen Scope nur, wenn er hilfreich ist.
3. Erstelle keinen Commit, sofern dies nicht ausdrücklich verlangt wurde.
