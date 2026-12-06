<?php

declare(strict_types=1);

/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

namespace WSC\WSCSWPluginAiSeoTools\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\CustomField\CustomFieldTypes;

/**
 * Installiert und aktualisiert alle Custom Field Sets des Plugins
 * ("P. AI-SEO-Tools" am Produkt, "KI-Bildkennzeichnung" am Medium,
 * "AI-SEO GEO" an Produkt UND Kategorie gemeinsam).
 *
 * ACHTUNG: Set-Namen und alle Feld-Keys dürfen NIEMALS umbenannt werden,
 * da sonst gespeicherte Produkt-/Medien-Daten verloren gehen.
 *
 * Strategie: Set und Felder werden getrennt geupsertet um den Unique-Constraint
 * auf custom_field.name zu umgehen (tritt auf wenn Felder bereits existieren,
 * das Set aber fehlt oder neu angelegt wird).
 */
class CustomFieldsInstaller
{
    // ACHTUNG: Diese Namen dürfen NIEMALS geändert werden
    private const CUSTOM_FIELDSET_NAME_PRODUCT = 'wsc_ai_seo_p_seo';
    private const CUSTOM_FIELDSET_NAME_MEDIA   = 'wsc_ai_seo_media_ai';
    private const CUSTOM_FIELDSET_NAME_GEO     = 'wsc_ai_seo_geo';

    // ACHTUNG: Diese Feld-Keys dürfen NIEMALS geändert werden
    public const FIELD_CANONICAL_BEHAVIOR   = 'wsc_ai_seo_canonical_behavior';
    public const FIELD_CANONICAL_CUSTOM_URL = 'wsc_ai_seo_canonical_custom_url';
    public const FIELD_ROBOTS_TAG           = 'wsc_ai_seo_robots_tag';
    public const FIELD_MEDIA_AI_STATUS      = 'wsc_ai_seo_media_ai_status';
    public const FIELD_MEDIA_AI_TYPE        = 'wsc_ai_seo_media_ai_type';
    public const FIELD_GEO_DEFINED_TERMS    = 'wsc_ai_seo_geo_defined_terms';

    // ACHTUNG: Diese Werte dürfen NIEMALS geändert werden.
    // Rohwerte, die JSON_UNQUOTE(JSON_EXTRACT(...)) für einen aktivierten Bool-Switch
    // liefern kann. Seit v1.2 ist das Feld ein Switch/bool, kein Select mehr — je nach
    // Schreibpfad (regulärer Admin-Speichervorgang vs. Massenänderung/Bulk-Edit) legt
    // Shopware den Rohwert unterschiedlich ab ("true" bei normalem Bool-Write, "1" wurde
    // in der Praxis bei einer Massenänderung über den Admin beobachtet, v1.3.0-Fund).
    // Raw-SQL-Vergleiche (Sitemap-Provider) müssen deshalb gegen ALLE Werte prüfen,
    // statt nur gegen einen einzelnen String. Shopwares eigene DAL-Hydration (z. B.
    // ProductPageSubscriber::getCanonicalActive()) ist davon nicht betroffen, da sie
    // automatisch in echtes PHP-bool konvertiert.
    public const CANONICAL_BEHAVIOR_ACTIVE_VALUES = ['1', 'true'];

    // Werte des manuellen ai_type-Select-Felds (Modul: KI-Bildkennzeichnung)
    public const MEDIA_AI_TYPE_FULLY_GENERATED     = 'fully_generated';
    public const MEDIA_AI_TYPE_PARTIALLY_GENERATED = 'partially_generated';
    public const MEDIA_AI_TYPE_AI_MODIFIED         = 'ai_modified';
    public const MEDIA_AI_TYPE_NOT_AI_CONFIRMED    = 'not_ai_confirmed';

    private const CUSTOM_FIELDS_PRODUCT = [
        // Modul 2: Canonical-Tag Verhalten (Hauptartikel)
        [
            'name' => self::FIELD_CANONICAL_BEHAVIOR,
            'type' => CustomFieldTypes::BOOL,
            'config' => [
                'customFieldPosition' => 10,
                'customFieldType' => 'switch',
                'componentName' => 'sw-field',
                'type' => 'switch',
                'label' => [
                    'de-DE' => 'Canonical auf Hauptartikel setzen',
                    'en-GB' => 'Set canonical to main product',
                ],
                'helpText' => [
                    'de-DE' => 'Aktiv: Alle Varianten dieses Hauptartikels verweisen per Canonical-Tag auf den Hauptartikel (in der jeweiligen Sales-Channel-Domain). Aus/nicht gesetzt: Shopware-Standardverhalten (Variante verweist auf sich selbst).',
                    'en-GB' => 'Active: All variants of this main product point their canonical tag to the main product (on their respective sales channel domain). Off/unset: Shopware default behavior (variant points to itself).',
                ],
            ],
        ],

        // Modul 2: Eigene Canonical-URL (Override, Hauptartikel)
        [
            'name' => self::FIELD_CANONICAL_CUSTOM_URL,
            'type' => CustomFieldTypes::TEXT,
            'config' => [
                'customFieldPosition' => 20,
                'customFieldType' => 'text',
                'componentName' => 'sw-field',
                'type' => 'text',
                'label' => [
                    'de-DE' => 'Eigene Haupt/Vater URL',
                    'en-GB' => 'Own main/parent URL',
                ],
                'placeholder' => [
                    'de-DE' => 'https://example.com/mein-hauptartikel',
                    'en-GB' => 'https://example.com/my-main-product',
                ],
                'helpText' => [
                    'de-DE' => 'Optional: Überschreibt die automatisch generierte Canonical-URL. Hat höchste Priorität.',
                    'en-GB' => 'Optional: Overrides the automatically generated canonical URL. Has highest priority.',
                ],
            ],
        ],

        // Modul 3: Robots-Meta-Tag (Hauptartikel UND Varianten)
        [
            'name' => self::FIELD_ROBOTS_TAG,
            'type' => CustomFieldTypes::SELECT,
            'config' => [
                'customFieldPosition' => 30,
                'customFieldType' => 'select',
                'componentName' => 'sw-single-select',
                'label' => [
                    'de-DE' => 'Robots-Meta-Tag',
                    'en-GB' => 'Robots meta tag',
                ],
                'placeholder' => [
                    'de-DE' => 'Standard Shopware (bei Varianten von Hauptartikel übernehmen)',
                    'en-GB' => 'Shopware default (variants inherit from main product)',
                ],
                'helpText' => [
                    'de-DE' => 'Standard Shopware: Variante erbt vom Hauptartikel, Hauptartikel erbt von Shopware-Global | Variante kann Hauptartikel überschreiben',
                    'en-GB' => 'Shopware default: Variant inherits from main product, main product inherits from Shopware global | Variant can override main product',
                ],
                'options' => [
                    ['value' => 'inherit',         'label' => ['de-DE' => 'Standard Shopware (bei Varianten von Hauptartikel übernehmen)', 'en-GB' => 'Shopware default (variants inherit from main product)']],
                    ['value' => 'index,follow',     'label' => ['de-DE' => 'index, follow',     'en-GB' => 'index, follow']],
                    ['value' => 'noindex,follow',   'label' => ['de-DE' => 'noindex, follow',   'en-GB' => 'noindex, follow']],
                    ['value' => 'noindex,nofollow', 'label' => ['de-DE' => 'noindex, nofollow', 'en-GB' => 'noindex, nofollow']],
                    ['value' => 'index,nofollow',   'label' => ['de-DE' => 'index, nofollow',   'en-GB' => 'index, nofollow']],
                ],
            ],
        ],
    ];

    // GEO (Generative Engine Optimization): headless per JSON befülltes Feld,
    // gehört zu einem eigenen Set das sowohl an "product" als auch "category" hängt
    // (ein Custom Field kann nicht in zwei Sets gleichzeitig existieren, da
    // custom_field.name global eindeutig sein muss — daher eigenes, geteiltes Set).
    private const CUSTOM_FIELDS_GEO = [
        [
            'name' => self::FIELD_GEO_DEFINED_TERMS,
            'type' => CustomFieldTypes::TEXT,
            'config' => [
                'customFieldPosition' => 10,
                'customFieldType' => 'textarea',
                'componentName' => 'sw-field',
                'type' => 'textarea',
                'label' => [
                    'de-DE' => 'GEO Defined Terms (JSON)',
                    'en-GB' => 'GEO defined terms (JSON)',
                ],
                'helpText' => [
                    'de-DE' => 'Wird headless (z. B. per API/Import) mit einem JSON-Objekt befüllt. Keine manuelle Pflege im Admin vorgesehen.',
                    'en-GB' => 'Filled headlessly (e.g. via API/import) with a JSON object. Not intended for manual editing in the admin.',
                ],
            ],
        ],
    ];

    private const CUSTOM_FIELDS_MEDIA = [
        // KI-Bildkennzeichnung: automatisch vom Upload-Scan gesetztes Flag (Art. 50 Abs. 4 KI-VO)
        [
            'name' => self::FIELD_MEDIA_AI_STATUS,
            'type' => CustomFieldTypes::BOOL,
            'config' => [
                'customFieldPosition' => 10,
                'customFieldType' => 'switch',
                'componentName' => 'sw-field',
                'type' => 'switch',
                'label' => [
                    'de-DE' => 'KI-Inhalt erkannt (automatisch)',
                    'en-GB' => 'AI content detected (automatic)',
                ],
                'helpText' => [
                    'de-DE' => 'Wird automatisch beim Upload gesetzt, wenn ein C2PA/Content-Credentials-Manifest mit KI-Herkunft (digitalSourceType) in der Datei gefunden wurde. Kann bei Bedarf manuell korrigiert werden.',
                    'en-GB' => 'Automatically set on upload when a C2PA/Content Credentials manifest with an AI-related digitalSourceType is found in the file. Can be manually corrected if needed.',
                ],
            ],
        ],

        // KI-Bildkennzeichnung: manuelle Klassifizierung durch den Admin
        [
            'name' => self::FIELD_MEDIA_AI_TYPE,
            'type' => CustomFieldTypes::SELECT,
            'config' => [
                'customFieldPosition' => 20,
                'customFieldType' => 'select',
                'componentName' => 'sw-single-select',
                'label' => [
                    'de-DE' => 'Art der KI-Kennzeichnung',
                    'en-GB' => 'AI labeling type',
                ],
                'placeholder' => [
                    'de-DE' => 'Nicht gesetzt (noch nicht geprüft)',
                    'en-GB' => 'Not set (not yet reviewed)',
                ],
                'helpText' => [
                    'de-DE' => 'Bestimmt den Text der sichtbaren Kennzeichnung im Shop. "Kein KI-Inhalt" erlaubt die manuelle Korrektur eines False-Positives aus dem automatischen Scan.',
                    'en-GB' => 'Determines the text of the visible label shown in the shop. "Not AI content" allows manually correcting a false positive from the automatic scan.',
                ],
                'options' => [
                    ['value' => self::MEDIA_AI_TYPE_FULLY_GENERATED,     'label' => ['de-DE' => 'Vollständig KI-generiert',        'en-GB' => 'Fully AI-generated']],
                    ['value' => self::MEDIA_AI_TYPE_PARTIALLY_GENERATED, 'label' => ['de-DE' => 'Teilweise KI-generiert',          'en-GB' => 'Partially AI-generated']],
                    ['value' => self::MEDIA_AI_TYPE_AI_MODIFIED,         'label' => ['de-DE' => 'KI-verändert',                     'en-GB' => 'AI-modified']],
                    ['value' => self::MEDIA_AI_TYPE_NOT_AI_CONFIRMED,    'label' => ['de-DE' => 'Kein KI-Inhalt (manuell bestätigt)', 'en-GB' => 'Not AI content (manually confirmed)']],
                ],
            ],
        ],
    ];

    /**
     * Liste aller Custom Field Sets des Plugins. Jeder Eintrag beschreibt ein Set
     * vollständig (Name/Label, Ziel-Entity, enthaltene Felder) und wird von
     * install()/addRelations()/uninstall() gleichermaßen durchlaufen.
     */
    private const SET_DEFINITIONS = [
        [
            'setConfig' => [
                'name' => self::CUSTOM_FIELDSET_NAME_PRODUCT,
                'config' => [
                    'label' => [
                        'de-DE' => 'P. AI-SEO-Tools',
                        'en-GB' => 'P. AI-SEO-Tools',
                    ],
                    'position' => 30,
                    'translated' => true,
                ],
            ],
            'entityName' => 'product',
            'fields' => self::CUSTOM_FIELDS_PRODUCT,
        ],
        [
            'setConfig' => [
                'name' => self::CUSTOM_FIELDSET_NAME_GEO,
                'config' => [
                    'label' => [
                        'de-DE' => 'AI-SEO GEO',
                        'en-GB' => 'AI-SEO GEO',
                    ],
                    'position' => 30,
                    'translated' => true,
                ],
            ],
            // Ein Set kann per mehrfacher Relation an mehrere Entities hängen —
            // hier bewusst genutzt statt zweier getrennter Sets mit demselben
            // Feld-Namen (siehe Kommentar bei CUSTOM_FIELDS_GEO).
            'entityName' => ['product', 'category'],
            'fields' => self::CUSTOM_FIELDS_GEO,
        ],
        [
            'setConfig' => [
                'name' => self::CUSTOM_FIELDSET_NAME_MEDIA,
                'config' => [
                    'label' => [
                        'de-DE' => 'KI-Bildkennzeichnung',
                        'en-GB' => 'AI image labeling',
                    ],
                    'position' => 30,
                    'translated' => true,
                ],
            ],
            'entityName' => 'media',
            'fields' => self::CUSTOM_FIELDS_MEDIA,
        ],
    ];

    /**
     * @param EntityRepository<EntityCollection<Entity>> $customFieldSetRepository
     * @param EntityRepository<EntityCollection<Entity>> $customFieldSetRelationRepository
     * @param EntityRepository<EntityCollection<Entity>> $customFieldRepository
     */
    public function __construct(
        private readonly EntityRepository $customFieldSetRepository,
        private readonly EntityRepository $customFieldSetRelationRepository,
        private readonly EntityRepository $customFieldRepository,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Erstellt oder aktualisiert alle Custom Field Sets und deren Felder getrennt.
     * Sicher für mehrfachen Aufruf (idempotent).
     */
    public function install(Context $context): void
    {
        foreach (self::SET_DEFINITIONS as $definition) {
            $this->installSet($definition, $context);
        }
    }

    /**
     * Verknüpft alle Custom Field Sets mit ihrer jeweiligen Ziel-Entity.
     * Sicher für mehrfachen Aufruf – bestehende Relation wird per ID aktualisiert statt neu eingefügt.
     */
    public function addRelations(Context $context): void
    {
        foreach (self::SET_DEFINITIONS as $definition) {
            $this->addRelation($definition, $context);
        }
    }

    /**
     * Löscht alle Plugin-Daten vollständig aus der Datenbank.
     * Wird nur aufgerufen wenn der Nutzer beim Deinstallieren "Nutzerdaten löschen" wählt.
     *
     * Reihenfolge: 1. JSON-Werte aus Produkten/Medien entfernen, 2. Feld-Definitionen löschen,
     * 3. Set-Relationen löschen, 4. Custom Field Sets löschen.
     */
    public function uninstall(Context $context): void
    {
        // Schritt 1: Gespeicherte Werte aus product_translation.custom_fields entfernen
        $this->connection->executeStatement(
            'UPDATE product_translation
             SET custom_fields = NULLIF(
                 JSON_REMOVE(
                     COALESCE(custom_fields, \'{}\'),
                     :keyBehavior,
                     :keyCustomUrl,
                     :keyRobotsTag,
                     :keyGeoDefinedTerms
                 ),
                 \'{}\'
             )
             WHERE custom_fields IS NOT NULL
               AND (
                   JSON_EXTRACT(custom_fields, :keyBehavior) IS NOT NULL
                   OR JSON_EXTRACT(custom_fields, :keyCustomUrl) IS NOT NULL
                   OR JSON_EXTRACT(custom_fields, :keyRobotsTag) IS NOT NULL
                   OR JSON_EXTRACT(custom_fields, :keyGeoDefinedTerms) IS NOT NULL
               )',
            [
                'keyBehavior'        => '$.'.self::FIELD_CANONICAL_BEHAVIOR,
                'keyCustomUrl'       => '$.'.self::FIELD_CANONICAL_CUSTOM_URL,
                'keyRobotsTag'       => '$.'.self::FIELD_ROBOTS_TAG,
                'keyGeoDefinedTerms' => '$.'.self::FIELD_GEO_DEFINED_TERMS,
            ]
        );

        // Schritt 1c: Gespeicherte Werte aus category_translation.custom_fields entfernen
        $this->connection->executeStatement(
            'UPDATE category_translation
             SET custom_fields = NULLIF(
                 JSON_REMOVE(
                     COALESCE(custom_fields, \'{}\'),
                     :keyGeoDefinedTerms
                 ),
                 \'{}\'
             )
             WHERE custom_fields IS NOT NULL
               AND JSON_EXTRACT(custom_fields, :keyGeoDefinedTerms) IS NOT NULL',
            [
                'keyGeoDefinedTerms' => '$.'.self::FIELD_GEO_DEFINED_TERMS,
            ]
        );

        // Schritt 1b: Gespeicherte Werte aus media_translation.custom_fields entfernen
        $this->connection->executeStatement(
            'UPDATE media_translation
             SET custom_fields = NULLIF(
                 JSON_REMOVE(
                     COALESCE(custom_fields, \'{}\'),
                     :keyAiStatus,
                     :keyAiType
                 ),
                 \'{}\'
             )
             WHERE custom_fields IS NOT NULL
               AND (
                   JSON_EXTRACT(custom_fields, :keyAiStatus) IS NOT NULL
                   OR JSON_EXTRACT(custom_fields, :keyAiType) IS NOT NULL
               )',
            [
                'keyAiStatus' => '$.'.self::FIELD_MEDIA_AI_STATUS,
                'keyAiType'   => '$.'.self::FIELD_MEDIA_AI_TYPE,
            ]
        );

        foreach (self::SET_DEFINITIONS as $definition) {
            $this->uninstallSet($definition, $context);
        }
    }

    /**
     * WICHTIG: Die bestehende ID wird vor dem upsert gesucht und mitgegeben.
     * Ohne ID würde Shopware bei jedem Aufruf einen NEUEN Datensatz anlegen
     * statt den bestehenden zu aktualisieren.
     */
    private function installSet(array $definition, Context $context): void
    {
        $setName = $definition['setConfig']['name'];

        // Schritt 1: Prüfen ob Set bereits existiert → ID für echten upsert (UPDATE statt INSERT)
        $existingId = $this->getCustomFieldSetId($setName, $context);

        $setData = $definition['setConfig'];
        if ($existingId !== null) {
            $setData['id'] = $existingId;
        }

        $this->customFieldSetRepository->upsert([$setData], $context);

        // Schritt 2: Set-ID ermitteln (bestehende oder neu angelegte)
        $setId = $existingId ?? $this->getCustomFieldSetId($setName, $context);
        if ($setId === null) {
            return;
        }

        // Schritt 3: Jedes Feld einzeln upserten → vermeidet Unique-Constraint-Fehler
        foreach ($definition['fields'] as $fieldDefinition) {
            $this->upsertCustomField($fieldDefinition, $setId, $context);
        }
    }

    /**
     * Ein Set kann an mehrere Entities hängen (z. B. "product" UND "category") —
     * $definition['entityName'] ist deshalb entweder ein einzelner String oder ein Array.
     */
    private function addRelation(array $definition, Context $context): void
    {
        $setName = $definition['setConfig']['name'];

        $setId = $this->getCustomFieldSetId($setName, $context);
        if ($setId === null) {
            return;
        }

        foreach ((array) $definition['entityName'] as $entityName) {
            $data = ['customFieldSetId' => $setId, 'entityName' => $entityName];

            $existingRelationId = $this->getCustomFieldSetRelationId($setId, $entityName, $context);
            if ($existingRelationId !== null) {
                $data['id'] = $existingRelationId;
            }

            $this->customFieldSetRelationRepository->upsert([$data], $context);
        }
    }

    private function uninstallSet(array $definition, Context $context): void
    {
        $setName = $definition['setConfig']['name'];

        $setId = $this->getCustomFieldSetId($setName, $context);
        if ($setId === null) {
            return;
        }

        // Schritt 2: Custom Field Definitionen löschen
        foreach ($definition['fields'] as $fieldDefinition) {
            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter('name', $fieldDefinition['name']));
            $fieldId = $this->customFieldRepository->searchIds($criteria, $context)->firstId();
            if ($fieldId !== null) {
                $this->customFieldRepository->delete([['id' => $fieldId]], $context);
            }
        }

        // Schritt 3: Custom Field Set Relationen löschen (kann mehrere geben)
        foreach ((array) $definition['entityName'] as $entityName) {
            $relationId = $this->getCustomFieldSetRelationId($setId, $entityName, $context);
            if ($relationId !== null) {
                $this->customFieldSetRelationRepository->delete([['id' => $relationId]], $context);
            }
        }

        // Schritt 4: Custom Field Set löschen
        $this->customFieldSetRepository->delete([['id' => $setId]], $context);
    }

    private function upsertCustomField(array $fieldDefinition, string $setId, Context $context): void
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $fieldDefinition['name']));

        $existing = $this->customFieldRepository->search($criteria, $context)->first();

        $data = array_merge($fieldDefinition, ['customFieldSetId' => $setId]);

        if ($existing === null) {
            $this->customFieldRepository->create([$data], $context);
            return;
        }

        if ($existing->getType() !== $fieldDefinition['type']) {
            // Der Feldtyp ist bei Shopware nach dem Anlegen unveränderlich (immutable) —
            // ein Update mit geändertem "type" schlägt fehl. Bei einer Typänderung muss das
            // Feld gelöscht und neu angelegt werden. Bereits gespeicherte Werte in
            // product_translation.custom_fields bleiben davon unberührt (leben unabhängig
            // von der Feld-Definition), müssen aber manuell neu gepflegt werden, wenn sich
            // auch das Datenformat ändert (z. B. String -> Bool, siehe v1.2.0).
            $this->customFieldRepository->delete([['id' => $existing->getId()]], $context);
            $this->customFieldRepository->create([$data], $context);
            return;
        }

        $data['id'] = $existing->getId();
        $this->customFieldRepository->update([$data], $context);
    }

    private function getCustomFieldSetId(string $setName, Context $context): ?string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $setName));

        return $this->customFieldSetRepository->searchIds($criteria, $context)->firstId();
    }

    private function getCustomFieldSetRelationId(string $setId, string $entityName, Context $context): ?string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('customFieldSetId', $setId));
        $criteria->addFilter(new EqualsFilter('entityName', $entityName));

        return $this->customFieldSetRelationRepository->searchIds($criteria, $context)->firstId();
    }
}
