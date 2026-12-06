# WSC_SWPlugin_AiSeoTools

## Projektbeschreibung

Shopware 6 Plugin das mehrere SEO-Funktionen für KI-Crawler und Suchmaschinen vereint:

2. **Canonical-URL für Produktvarianten:** Setzt automatisch Canonical-Tags bei Produktvarianten,
   um Duplicate-Content-Probleme zu vermeiden. Unterstützt Multi-Language-Vererbung sowie
   Custom-URL-Override pro Produkt.

3. **Robots-Meta-Tag für Produkte und Varianten:** Ermöglicht die Steuerung des
   `<meta name="robots">`-Tags auf drei Ebenen: Shopware-Global → Hauptartikel → Variante.
   Varianten können die Einstellung des Hauptartikels erben oder überschreiben.

> **Modul 1 (LLMs.txt-Auslieferung) wurde entfernt** (Routen `/llms.txt`, `/llms-full.txt`,
> `/content.txt`). Shopware liefert `/llms.txt`, `/llms-full.txt` und `/agents.md` seit
> 6.7.12 nativ pro Sales Channel (Core "Agentic Discovery"). Die Modul-Nummerierung von
> Modul 2/3/4 bleibt aus Historie-Gründen unverändert.

## Technologie-Stack

- Shopware: 6.7.x (getestet auf 6.7.8.2)
- PHP: 8.1+
- Plugin-Namespace: WSC_SWPlugin_AiSeoTools

## Verzeichnisse

- **Plugin-Quellcode (nur hier editieren):**
  ~/Entwicklungsumgebung/GitLab/SW-Plugins/wsc_swplugin_aiseotools

- **DDEV Test-Shop (nur lesen/testen, NIEMALS direkt editieren):**
  ~/Entwicklungsumgebung/ddev/sw6-plugin

- **Deployment-Zielpfad im DDEV-Shop:**
  ~/Entwicklungsumgebung/ddev/sw6-plugin/custom/plugins/wsc_swplugin_aiseotools
  Claude kopiert geänderte Dateien vom Plugin-Quellcode dorthin.
  Niemals direkt im DDEV-Shop editieren.
  ACHTUNG: Muss klein geschrieben sein (Kleinschreibung) — unter diesem Pfad ist das
  Plugin tatsächlich in der `plugin`-Tabelle registriert (`SELECT path FROM plugin`).
  Ein gleichnamiger Ordner in PascalCase (WSC_SWPlugin_AiSeoTools) war zeitweise
  zusätzlich vorhanden, wurde von Shopware aber nie genutzt (2026-08-09 entdeckt
  und entfernt) — falls er wieder auftaucht: Karteileiche, löschen.

## DDEV-Befehle

Für ddev-Befehle immer zuerst in das DDEV-Verzeichnis wechseln:
cd ~/Entwicklungsumgebung/ddev/sw6-plugin

## Plugin-Struktur

Basis-Struktur wurde über bin/console generate:plugin nach Shopware Best Practice erstellt.
Nicht benötigte Verzeichnisse und Dateien aus der generierten Struktur dürfen gelöscht
werden, wenn sie für dieses Plugin nicht benötigt werden.

## Fachliche Anforderungen

### Modul 1 — LLMs.txt (entfernt)

Ersatzlos entfernt, weil Shopware seit 6.7.12 `/llms.txt`, `/llms-full.txt` und `/agents.md`
nativ pro Sales Channel ausliefert (Core "Agentic Discovery", PR shopware/shopware#17033).
`/content.txt` war kein anerkannter Standard und hatte keinen Konsumenten. Gespeicherte
`system_config`-Werte (`llmsContent`, `llmsFullContent`, `contentTxtContent`) bleiben als
verwaiste Zeilen in der DB zurück — harmlos, kein Cleanup nötig.

### Modul 2 — Canonical URL für Produktvarianten

1. **Custom Fields:** Custom Field Set "P. SEO" am Hauptartikel (nicht Variante) mit:
    - Switch "Canonical auf Hauptartikel setzen" (Bool: an/aus, kein Select mehr seit v1.2.0)
    - Textfeld "Eigene Haupt/Vater URL" (optional, überschreibt Standard-Logik)
2. **Vererbungslogik (seit v1.2.0 auf Shopwares eigene Sprachvererbung umgestellt):**
   Es gibt keinen eigenen `inherit`-Wert mehr. Stattdessen:
    - Sprachen mit nativer Shopware-Sprachkette (z. B. "Österreich"/"Schweiz" als Kind von
      "Deutsch", erkennbar am Ketten-Symbol im Admin) übernehmen den Switch-Wert automatisch
      über Shopwares eigene Feld-Vererbung, solange die Kette geschlossen bleibt — dafür ist
      kein Plugin-Code nötig.
    - Unabhängige Sprachen ohne `parent_id` (z. B. "English", eigener Sales Channel) haben
      keine native Kette und brauchen einen eigenen, explizit gesetzten Switch-Wert. Ist er
      nicht gesetzt, greift als letzte Ebene der Fallback auf die Standardsprache
      (`Defaults::LANGUAGE_SYSTEM`) in `ProductPageSubscriber::loadParentWithLanguageFallback()`.
3. **Custom URL:** Hat höchste Priorität und überschreibt den Switch.
4. **Event:** Subscriber auf `ProductPageLoadedEvent`.
5. **Multi-Shop-Vererbung (ein Sales Channel pro Sprache):** Wird der Switch in der
   Standardsprache aktiviert, gilt das für alle Sales Channels — jeder Shop verlinkt dabei auf
   seine EIGENE Domain (`$context->getSalesChannel()->getId()` steuert die URL-Auswahl), nicht
   auf die Domain der Standardsprache.
6. **Historie:** In v1.1.0 gab es statt des Switches ein 3-Werte-Dropdown
   (`active`/`inactive`/`inherit`) plus einen eigenen Schutzmechanismus
   (`ProductCanonicalConfigValidator`) gegen versehentlich falsch gesetzte Standardsprache.
   Beides wurde in v1.2.0 entfernt, weil der `inherit`-Wert mit Shopwares eigener
   Sprachketten-Vererbung kollidierte und genau diese Verwechslung die Fehlerquelle war.
7. **Sitemap-Interaktion (`SitemapSubscriber.php` + `SitemapCanonicalProductUrlProvider.php`,
   im Code als "Modul 4" kommentiert, hier aber Teil von Modul 2 dokumentiert):**
   Shopware-Core listet Hauptartikel mit Varianten (`child_count > 0`) standardmäßig NICHT in der
   Sitemap, dafür aber alle Varianten einzeln — außer der Shop nutzt zusätzlich Shopwares eigene
   native "Hauptvariante"-Funktion (`product.canonical_product_id`, unabhängig von diesem Plugin).
   Damit die Sitemap konsistent zum Canonical-Tag bleibt, greifen zwei Komponenten ineinander:
    - `SitemapSubscriber` hängt sich in `SitemapQueryEvent` (Core-`ProductUrlProvider`) und
      schließt Varianten aus der Sitemap aus, deren Hauptartikel Canonical = aktiv oder eine
      Custom-URL gesetzt hat.
    - `SitemapCanonicalProductUrlProvider` fügt in diesen Fällen die Hauptartikel-URL selbst
      wieder zur Sitemap hinzu (die Core sonst wegen `child_count > 0` ausschließen würde).
    - **Bug in v1.2.0, behoben in v1.3.0:** Beide Klassen lesen den Switch-Wert per Raw-SQL
      (`JSON_EXTRACT` auf `product_translation.custom_fields`) statt über Shopwares DAL/Entity-API
      wie `ProductPageSubscriber::getCanonicalActive()`. Dadurch griff der Vergleich gegen einen
      einzelnen fest codierten String nicht zuverlässig — je nach Schreibpfad (regulärer Bool-Write
      vs. Massenänderung im Admin) steht in der DB `"true"` oder `"1"`. Seit v1.3.0 vergleichen beide
      Klassen gegen `CustomFieldsInstaller::CANONICAL_BEHAVIOR_ACTIVE_VALUES` (Liste aller bekannten
      Rohwerte), statt gegen einen einzelnen String.

### Modul 3 — Robots-Meta-Tag für Produkte und Varianten

1. **Drei-Ebenen-Vererbung:**
    - **Ebene 1 (Global):** Shopware-Standardeinstellung unter
      `/admin#/sw/settings/basic/information/index` → Basis-Fallback.
    - **Ebene 2 (Hauptartikel):** Custom Field am Hauptartikel. Steht es auf `inherit`,
      gilt die Shopware-Globaleinstellung.
    - **Ebene 3 (Variante):** Custom Field an der Variante. Steht es auf `inherit`,
      gilt die Einstellung des Hauptartikels (der wiederum ggf. vom Global erbt).
      Wird es explizit gesetzt, überschreibt es Hauptartikel und Global.

2. **Vererbungsregel (Zusammenfassung):**
    - Variante `inherit` → erbt vom Hauptartikel
    - Hauptartikel `inherit` → erbt vom Shopware-Global
    - Variante hat eigene Einstellung → gilt nur für diese Variante
    - Hauptartikel hat eigene Einstellung → gilt für alle Varianten auf `inherit`

3. **Custom Fields:** Werden zum bestehenden Custom Field Set "P. SEO" hinzugefügt:
    - Dropdown "Robots-Meta-Tag": `inherit` / `index,follow` / `noindex,follow` /
      `noindex,nofollow` / `index,nofollow`
    - Verfügbar sowohl am Hauptartikel als auch an Varianten.

4. **Empfohlenes Verhalten für Canonical+Robots Kombination:**
    - Hauptartikel: `index,follow` + selbstreferenzierendes Canonical-Tag
    - Varianten mit Canonical auf Hauptartikel: `noindex,follow` oder kein robots-Tag
      (damit Google dem Canonical folgt ohne die Variante zu indexieren)

5. **Fallback:** Ist kein Wert gesetzt (leer oder `inherit` bis zur Global-Ebene),
   wird kein eigenes Meta-Robots-Tag ausgegeben → Shopware-Standardverhalten greift.

6. **Debug-Logging:** Gemeinsam mit Modul 2 über dieselbe Log-Datei:
   `var/log/wsc_ai_seo_tools_debug.log`. Per Plugin-Konfiguration ein-/ausschaltbar.

7. **Event:** Subscriber auf `ProductPageLoadedEvent` (gemeinsam mit Modul 2).

## Verbotene Aktionen (projektspezifisch)

- NIEMALS Dateien direkt im DDEV-Shop bearbeiten
- NIEMALS Shopware-Migrationen ohne Bestätigung ausführen
- NIEMALS Plugin-Konfigurationsfelder oder Custom-Field-Keys umbenennen
  (bricht bestehende Konfigurationen und Produktdaten)
- NIEMALS Robots-Meta-Tag am Hauptartikel auf `inherit` setzen wenn kein
  Shopware-Global-Fallback definiert ist

## Die Grunderstellung ist abgeschlossen. Bitte immer auf meinen Prompt warten und nichts machen!