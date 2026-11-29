<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent;

use Klxm\ConsentKitBase\Consent;

/** Block „Externer Inhalt (mit Einwilligung)“ – Blockformat von Studio (Ausgabe: blocks/consent_embed.php) */
final class Block
{
    /** Block „Cookie-Übersicht“ für die Datenschutzerklärung: alle aktiven Dienste mit Anbieter, Zweck, Drittland und Einträgen */
    public static function overviewDefinition(): array
    {
        return [
            'label' => 'Cookie-Übersicht (Datenschutzerklärung)', 'icon' => 'cookie', 'group' => 'Text',
            'help' => 'Listet alle aktiven Dienste der Cookie-Einwilligung mit Anbieter, Zweck, Drittland, Datenschutzerklärung und Cookies – immer aktuell, für die Datenschutzerklärung.',
            'fields' => [
                ['name' => 'title', 'label' => 'Überschrift (optional)', 'type' => 'text'],
                ['name' => 'intro', 'label' => 'Einleitung (optional)', 'type' => 'textarea', 'rows' => 3],
            ],
        ];
    }

    public static function definition(): array
    {
        $opts = [];
        try {
            $opts = Consent::embeddableServices();
        } catch (\Throwable) {
        }
        return [
            'label' => 'Externer Inhalt (mit Einwilligung)', 'icon' => 'cookie', 'group' => 'Medien',
            'help' => 'Karte, Beitrag, Podcast oder Terminbuchung eines Anbieters als iframe – erst nach Einwilligung bzw. Klick („2-Klick-Lösung“). Anbieter anlegen unter Verwaltung → Cookie-Einwilligung (Dienst mit „Domains eingebetteter Inhalte“). YouTube/Vimeo: Block „Video“.',
            'fields' => [
                ['name' => 'title', 'label' => 'Überschrift (optional)', 'type' => 'text', 'width' => 'half'],
                ['name' => 'service', 'label' => 'Dienst', 'type' => 'select', 'required' => true, 'width' => 'half', 'options' => $opts ?: ['' => '– zuerst einen Dienst anlegen –']],
                ['name' => 'url', 'label' => 'Adresse zum Einbetten (https://…)', 'type' => 'url',
                    'help' => 'Die Embed-Adresse des Anbieters (z. B. „Karte teilen → Karte einbetten“ bei Google Maps). Der Host muss beim Dienst unter „Domains eingebetteter Inhalte“ stehen.'],
                ['name' => 'label', 'label' => 'Beschreibung für Screenreader (Titel des iframes)', 'type' => 'text', 'required' => true, 'width' => 'half'],
                ['name' => 'ratio', 'label' => 'Format', 'type' => 'select', 'default' => '16/9', 'width' => 'half', 'required' => true,
                    'options' => ['16/9' => '16:9', '4/3' => '4:3', '1/1' => '1:1', '3/4' => '3:4 (hoch)', '9/16' => '9:16 (Kurzvideo)']],
                ['name' => 'caption', 'label' => 'Bildunterschrift (optional)', 'type' => 'text', 'max' => 200],
            ],
        ];
    }
}
