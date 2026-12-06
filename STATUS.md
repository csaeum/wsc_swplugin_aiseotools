# Status

## Aktueller Stand — 2026-08-09

**Aktives Issue:** Keins — alle in dieser Sitzung bearbeiteten Issues sind erledigt und
gemergt. Version aktuell `1.6.2`.

**Erledigt diese Sitzung:**
- **Issue #16 — Custom Field `wsc_ai_seo_geo_defined_terms`** (PR #17, gemergt): JSON-Textarea
  für Produkte UND Kategorien, headless per API/Import befüllt. Ein gemeinsames Custom-Field-Set
  `wsc_ai_seo_geo` mit zwei Relationen (`product` + `category`) statt zwei separater Sets mit
  gleichem Feldnamen — `custom_field.name` ist in Shopware global eindeutig, ein zweites Set mit
  demselben Namen hätte das Feld nur umgehängt statt dupliziert.
- **Issue #19 — CMS-Block „Unterkategorien-Spalten"** (PR #20 Feature, PR #22 Bugfix, beide
  gemergt): Neuer CMS-Block, zeigt direkte aktive Unterkategorien einer gewählten Kategorie als
  Spalten mit konfigurierbarer Bootstrap-Spaltenbreite. Eigene Block-Kategorie „WSC AI-SEO" im
  Block-Picker. Nach Merge zunächst im Admin nicht sichtbar (PR #22 behoben, siehe Stolperfallen)
  — vom Nutzer im Backend visuell bestätigt.
- **CI/CD: Release-Pipeline** (PR #23, #24, #26, alle gemergt): Neuer Forgejo-Actions-Workflow
  `.forgejo/workflows/release.yml`. Bei Tag `vX.Y.Z` wird die Plugin-Zip per `git archive` gebaut
  und ein Forgejo-Release mit angehängter Zip erstellt — bewusst ohne externe Actions, nur
  `git`/`curl`/`jq` gegen die eigene Forgejo-API. `.gitattributes` erweitert, damit die Zip nur
  `composer.json` + `src/` enthält (kein `.idea/`, `.gitlab-ci.yml`, `STATUS.md` etc.).
  **Erster erfolgreicher Release-Lauf: `v1.6.2`**, Zip-Anhang verifiziert unter
  https://git.web-seo-consulting.eu/SW-Plugins/wsc_swplugin_aiseotools/releases/tag/v1.6.2
- Versionsbumps 1.4.0 → 1.6.2 (mehrere Patch-Bumps allein für die CI-Fixversuche).

**Nächster Schritt:** Keiner offen. Bei Bedarf: alte GitLab-CI-Reste aufräumen (siehe
Stolperfallen) und verwaiste Test-Tags löschen (siehe Blocker).

**Blocker / Offene Fragen:**
- Tags `v1.6.0` und `v1.6.1` existieren noch im Repo, zeigen auf Commits VOR den CI-Fixes und
  haben **kein** zugehöriges Release (die Runs dazu sind fehlgeschlagen). Aufräumen (Tags löschen)
  war in dieser Sitzung nicht gewünscht/beauftragt — offen für eine spätere Entscheidung.
- `.gitlab-ci.yml` + `.gitlab/ci/*.yml` (Codesniffer/PHPStan/SAST/alter Zip-Job) sind seit dem
  Umzug auf Forgejo tot (GitLab-CI läuft hier nicht) und bewusst unverändert liegen gelassen.
  Falls gewünscht: entweder nach Forgejo Actions migrieren oder löschen.

**Stolperfallen:**
- Shopwares `CmsSlotsDataResolver` (Core) hat in seiner injizierten Sales-Channel-Repository-Map
  NUR einen Eintrag für die Entity `product`. Nutzt ein eigener `CmsElementResolver` für eine
  ANDERE Entity (hier `category`) den generischen `collect()`/`CriteriaCollection`-Weg, fällt die
  Auflösung intern auf das NICHT Sales-Channel-fähige Basis-Repository zurück — das feuert
  `sales_channel.category.loaded` nicht, wodurch z. B. `category.seoUrl` leer bleibt (leerer
  `href`, keine Fehlermeldung). Fix: Für Entities außer `product` das passende
  `sales_channel.<entity>.repository` direkt in den Resolver injizieren und in `enrich()` selbst
  suchen; `collect()` gibt dann `null` zurück. Nur durch echten Live-Test in DDEV gefunden, nicht
  durch Unit-Tests mit Mocks.
- `src/Resources/public/` darf bei einem Shopware-Plugin mit Administration-Erweiterung
  **NIEMALS** gitignored werden. Shopwares `ViteFileAccessorDecorator`
  (`InfoController::getBundles()`, Quelle für `/api/_info/config`, Laufzeit-Basis für die
  Plugin-Bundle-Liste im Admin) liest `src/Resources/public/administration/.vite/entrypoints.json`
  **direkt aus dem Plugin-Verzeichnis**, nicht aus dem Shop-weiten `public/bundles/`-Ordner. War
  hier gitignored → jeder `rsync --delete` löschte den lokal gebauten Admin-Output wieder, Plugin
  fehlte komplett (ohne Fehlermeldung) in der Bundle-Liste. Der gebaute Output muss committet
  werden (Production-Shops können den mehrere-Plugins-umfassenden Vite-Admin-Build nicht selbst
  ausführen) — gleiche Konvention wie bei FroshTools/SwagPayPal in diesem Shop.
- Dieser Forgejo-Server verlangt Authentifizierung auch für **anonymen** `git clone` per HTTP,
  selbst bei einem öffentlichen Repo (Fehler ohne Auth: `could not read Username for '...'`).
  Funktionierendes URL-Format für Forgejo-Actions-Task-Token:
  `https://x-access-token:${GITHUB_TOKEN}@host/owner/repo.git` (NICHT `http.extraHeader`, das
  führte trotz gesetztem Header noch zum selben Credential-Prompt-Fehler).
- `GITHUB_SERVER_URL` löst auf diesem Runner intern auf eine falsch konfigurierte Adresse auf
  (`http://forgejo.localdomain` statt der echten Instanz-URL) — vermutlich veraltetes `ROOT_URL`
  bzw. Runner-Config, liegt außerhalb dieses Repos (Server-/Infra-Ebene, evtl. Docker-Stacks-Repo).
  Workaround: `FORGEJO_URL` als fester Workflow-`env`-Wert (`https://git.web-seo-consulting.eu`)
  statt `${GITHUB_SERVER_URL}` verwenden.
- Forgejo-Actions-Logs waren über die verfügbaren MCP-Tools und WebFetch nicht einsehbar
  (`get_workflow_run` liefert nur Metadaten, keine Job-Logs; WebFetch bekam 404 auf die
  Instanz-URL). Bei jedem Fehlschlag musste der Nutzer den Log-Text manuell aus dem Backend
  kopieren.
