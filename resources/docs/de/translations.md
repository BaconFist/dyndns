# Übersetzungen

## Mitgeliefert

Kataloge unter `resources/translations/{locale}/messages.yaml` (`en`, `de`).

## Über die Web-UI (empfohlen)

1. Als **Admin** anmelden
2. **Einstellungen → Übersetzungen**
3. `en` oder `de` **herunterladen**
4. YAML bearbeiten (Keys lassen, Werte übersetzen)
5. Mit Locale-Code hochladen (`de`, `fr`, …) — Datei **oder** Einfügen
6. Der Katalog wird im laufenden Prozess sofort neu geladen (kein Docker-Neustart)

Uploads liegen im Daten-Volume unter `data/translations/{locale}/messages.yaml` und überschreiben mitgelieferte Keys.

## Über das Dateisystem

Gleicher Pfad im Container/Volume. Neue Locales erscheinen nach Restart im Sprachmenü.

## E-Mail-Vorlagen

Separat von UI-Übersetzungen: **Einstellungen → E-Mail-Vorlagen** (Platzhalter wie `{{reset_url}}`).
