# Regressionstests

Mit PHP 8.2+ und cURL aus dem Modulverzeichnis ausführen:

```sh
php tests/run.php
php tests/bootstrap-compat.php
node tests/player-loading.js
```

Die Tests verwenden einen kontrollierbaren Cache und ersetzen API-Aufrufe sowie HumHub/Yii-Abhängigkeiten durch Testdoubles. Geprüft werden Cache-Treffer und Ablauf, Fehler-Wartezeit, konkurrierende Abrufe, leere und gefüllte Live-Beschreibungen, Passwortschutz, frische Metadatenprüfung, Bildadress- und Inhaltsgrenzen sowie Zugriff auf bereits gecachte Bilder. Zusätzlich prüfen sie die sichere WebVTT-Auswertung, Zeitmarken und die Ablehnung fremder Untertitelpfade. `bootstrap-compat.php` simuliert eine ältere HumHub-Modulkonfiguration und stellt sicher, dass Modul- und Eventklasse nur einmal deklariert werden. Es werden keine echten Netzwerkzugriffe oder Datenbankänderungen ausgeführt.

Vor Deployment zusätzlich auf HumHub CE 1.18.5 / PeerTube 8.2.4 prüfen: Livequelle ohne Beschreibung erzeugen; Vorschaubilder in Mediathek, Profil, Stream und geteilten Beiträgen laden; Zugriff als Gast und nach Rechteentzug ablehnen; Bild nach Bearbeitung erneuern; wiederholte Seitenaufrufe anhand der PeerTube-Zugriffslogs vergleichen. Ein neues Video öffnen, den Status „Transkript wird erstellt.“ prüfen, nach Abschluss das Aufklappfeld, Zeitmarken, Live-Hervorhebung und den Kopierknopf testen sowie einen nur im Transkript vorkommenden Begriff in der globalen HumHub-Suche finden. Bei PeerTube-Ausfall sollen vorhandene Cache-Bilder verfügbar bleiben und neue fehlgeschlagene Abrufe pro Schlüssel höchstens einmal je Minute erfolgen.


## Community-Stream-Zeitplanung

`php tests/stream-schedule.php` prüft Zeitzonen, ungültige und mehrdeutige
Zeitpunkte, Freigabe fälliger Termine, Wiederholung, Änderung, Abbruch,
Rechteentzug, archivierte/gelöschte Inhalte und den unveränderten Zugriffsschutz
mit Testdoubles. Vor Freigabe zusätzlich auf einer getrennten HumHub-Instanz:

- Migration ausführen, Cache leeren, PHP-Tests und Syntaxprüfung ausführen.
- Direktupload und normalen Upload mit und ohne Planung testen; geplante
  Inhalte dürfen vor Fälligkeit nicht in Dashboard-, Profil- oder Space-Streams
  erscheinen. Die weiterhin erlaubte Mediathek-Sichtbarkeit prüfen.
- Termin ändern, abbrechen und sofort freigeben. Bei zwei parallelen Cronläufen
  darf derselbe Beitrag nicht doppelt erscheinen. Alte Termine nach einem
  Neustart nachholen. Rechteentzug zwischen Upload und Termin verhindert Freigabe.
- PeerTube-Sichtbarkeit, Passwort, HumHub-Content-Sichtbarkeit, Ordnerrechte
  und tatsächlichen Gast-/Mitgliederzugriff vor und nach jedem Planungsschritt
  vergleichen; kein PeerTube-Schreibaufruf durch die Zeitplanung.
- Prüfen, dass ein fälliger Beitrag entsprechend dem Veröffentlichungszeitpunkt
  sortiert wird und bestehende Reaktionen und Kommentare erhalten bleiben.


### Reproduzierbarer Integrationstest (HumHub 1.19.6)

Eine **separate, leere Testinstallation** mit MariaDB verwenden. Die
Mediathek aktivieren und alle Modulmigrationen ausführen. Ein Test-Admin
mit Benutzername `admin` muss existieren. Nicht auf einer Produktivinstanz
ausführen: Die Tests erstellen Benutzer, Spaces und Medien und verändern
ausschließlich Testeinstellungen.

```sh
HUMHUB_TEST_DISPOSABLE=1 HUMHUB_TEST_ROOT=/pfad/zur/testinstallation \
  php tests/stream-schedule-humhub.php
```

Der Test nutzt die echte HumHub-Datenbank, Yii-Formulare, Profil-, Dashboard-
und Space-Stream-Abfragen, Cron und zwei parallele Cronprozesse. Bei einer
separaten PHP-CLI kann `HUMHUB_TEST_PHP` auf deren ausführbare Datei zeigen.

Die HTTP-Prüfungen benutzen die echte HumHub-Webanwendung und eine lokale
PeerTube-API-Attrappe, **keinen produktiven Videoserver**. Python benötigt
`requests` und `beautifulsoup4`. Erwartete ausschließlich lokale
Testkonfiguration: HumHub auf 127.0.0.1:33317, MariaDB auf
127.0.0.1:33316 mit Datenbank und Benutzer `humhubtest`, Passwort
`isolated-test-only`; der ausschließlich lokale Test-Admin hat das Passwort
`test` (HumHub-Installer `installer/auto`). Im Modul der Testinstallation
die folgenden Werte setzen (Beispiel aus `protected/`):

```sh
php yii settings/set peertube baseUrl http://127.0.0.1:33318
php yii settings/set peertube username fake
php yii settings/set peertube password fake
php yii settings/set peertube channelId 1
php yii settings/set peertube directUploadSecret isolated-test-direct-upload-secret-0123456789
```

Die lokale Test-Webanwendung starten und in zwei Terminals aus dem Modulordner:

```sh
HUMHUB_TEST_DISPOSABLE=1 python tests/http/mock-peertube.py
# zweites Terminal:
HUMHUB_TEST_DISPOSABLE=1 python tests/http/stream-schedule-http.py
```

Der HTTP-Test verifiziert Normal- und Direktupload jeweils mit/ohne Planung,
serverseitig gespeicherte Direktupload-Parameter gegen manipulierte Finalize-
Parameter, POST/CSRF-Schutz, Terminänderung, Abbruch und sofortige Freigabe.
Die simulierte PeerTube-Gegenstelle bleibt bei allen reinen Planungsaktionen
unverändert und erhält keinen API-Aufruf. Die echte PeerTube-Installation
oder deren Transkodierung ist nicht Teil dieses Tests.
