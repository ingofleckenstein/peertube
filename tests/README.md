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
