# Tip-Goals: Webhooks – Entwurf

Stand: 2026-12-23. Grundlage ist das Spec „Spendenplugin: Webhook-Funktion“
vom Benutzer, wie er es eingefügt hat. Hier stehen nur die Abweichungen und
die Entscheidungen, alles andere gilt wie dort.

## Abgesprochen

- **Beliebig viele Webhooks, nichts Farm-Spezifisches.** Die Farm ist nur
  der erste Eintrag.
- **Erstversand über den Worker:** `Donations::complete()` legt die
  Zustellung an, mit „fällig: jetzt“. Der Worker schickt sie beim nächsten
  Takt, nach höchstens 15 s. Der Spender wartet dadurch nie auf seine
  Danke-Seite.
- **Kopfzeilen:** `X-Tips-Timestamp` und `X-Tips-Signature`, dazu mit
  denselben Werten `X-Farm-Timestamp` und `X-Farm-Signature`, damit die Farm
  wie abgesprochen funktioniert.
- **Die Webhook-Seite zeigt die Bedingungen für Empfänger:** Kopfzeilen,
  Inhalt, Signatur, Antworten, Wiederholungen.
- Nur Spenden mit einer Zeile in `tip_donations` werden gemeldet (heute
  PayPal). StreamElements und Streamlabs nicht, siehe Gespräch.

## Meine Entscheidungen

- **Eigene Seite** `/display/goals/tips/webhooks`, als Reiter in derselben
  Reihe wie „Aussehen“. Rechte: View zum Ansehen, Edit zum Ändern, Testen
  und erneut Senden.
- **Tabelle `tip_webhooks`:** id, url, active, position. Das Geheimnis liegt
  verschlüsselt in den Plugin-Einstellungen (`webhook_secret_<id>`). Es wird
  nie angezeigt, nur „gesetzt“. Ein leeres Feld behält das alte Geheimnis.
  Daneben ein Knopf „erzeugen“, der ein zufälliges 64-Zeichen-Geheimnis
  einträgt; so lässt es sich einmal kopieren.
- **Tabelle `tip_webhook_deliveries`:** token, webhook_id, url, body
  (die exakten Bytes), status (`pending`, `delivered`, `failed`), attempts,
  last_status, last_error, next_attempt_at, give_up_at, created_at,
  delivered_at. Eindeutig über (token, webhook_id).
- **Antworten allgemein:**
  - 2xx gilt als zugestellt
  - 408, 412, 425, 429, 5xx und Netzfehler werden wiederholt
  - andere 4xx gelten als gescheitert und werden nicht wiederholt (nach
    „erneut senden“ gibt es aber einen neuen Anlauf)
- **Wiederholung:** 1 min, 5 min, 15 min, 1 h, 6 h, danach alle 24 h, bis
  `give_up_at` (3 Tage nach dem Anlegen). „Erneut senden“ setzt die Frist neu.
- **Testen** schickt sofort, also synchron, und zeigt Status und den Anfang
  der Antwort.
- Die Liste der Zustellungen zeigt die letzten offenen und gescheiterten,
  jeweils mit „erneut senden“.
- Tip-Goals **1.2.0**.
