<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Config;
use App\Support\Lang;
use App\Support\TwigExtension;

/**
 * Pagine legali: privacy, cookie e condizioni di vendita (docs/13-legal.md).
 * I testi stanno in lang/legal/<locale>.php, i dati variabili nel .env. Un dato
 * mancante diventa un segnaposto evidente, mai un valore inventato.
 *
 * Finché LEGAL_PUBLISHED non è 1 le pagine sono una bozza visibile al solo
 * admin: niente link per i clienti e nessuna accettazione al checkout.
 */
final class LegalPages
{
    /** Versione dei testi, salvata con ogni ordine: aggiornarla a ogni modifica sostanziale. */
    public const VERSION = '2026-12-22';

    /** documento => percorso pubblico */
    public const PATHS = ['privacy' => '/privacy', 'cookie' => '/cookie', 'terms' => '/termini'];

    public function __construct(
        private readonly Config $config,
        private readonly Lang $lang,
        private readonly ShippingService $shipping,
    ) {
    }

    public static function isPublished(Config $config): bool
    {
        return $config->bool('LEGAL_PUBLISHED', false);
    }

    /**
     * Documento nel locale corrente. Ogni testo è una lista di segmenti:
     * quelli con missing = true sono segnaposto da completare.
     *
     * @return array{title: string, intro: list<array{text: string, missing: bool}>,
     *   sections: list<array{title: string, text: list<list<array{text: string, missing: bool}>>,
     *   list: list<list<array{text: string, missing: bool}>>}>, missing: int}
     */
    public function document(string $name): array
    {
        $documents = require $this->config->rootPath() . '/lang/legal/' . $this->lang->locale() . '.php';
        $source = $documents[$name];
        $values = $this->values();
        $missing = 0;
        $segments = static function (string $text) use ($values, &$missing): array {
            $parts = preg_split('/\[\[(.+?)\]\]/u', strtr($text, $values), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $out = [];
            foreach ($parts as $i => $part) {
                if ($part === '') {
                    continue;
                }
                // con DELIM_CAPTURE gli indici dispari sono i segnaposto
                $missing += $i % 2;
                $out[] = ['text' => $part, 'missing' => $i % 2 === 1];
            }

            return $out;
        };

        $intro = $segments($source['intro']);
        $sections = [];
        foreach ($source['sections'] as $section) {
            $sections[] = [
                'title' => $section['title'],
                'text' => array_map($segments, $section['text'] ?? []),
                'list' => array_map($segments, $section['list'] ?? []),
            ];
        }

        return ['title' => $source['title'], 'intro' => $intro, 'sections' => $sections, 'missing' => $missing];
    }

    /** Cifra di controllo della partita IVA italiana (11 cifre, algoritmo di Luhn). */
    public static function isItalianVatNumber(string $digits): bool
    {
        if (preg_match('/^\d{11}$/', $digits) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (str_split($digits) as $i => $digit) {
            $n = (int) $digit * ($i % 2 === 1 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }

        return $sum % 10 === 0;
    }

    /** @return array<string, string> */
    private function values(): array
    {
        // CONTACT_VAT è scritto per esteso ("P.IVA 012…"): qui serve solo il
        // numero, e uno formalmente sbagliato vale come mancante
        $vat = (string) preg_replace('/\D/', '', $this->config->str('CONTACT_VAT'));
        $owner = $this->config->str('CONTACT_OWNER_NAME');

        return [
            ':site' => (string) preg_replace('~^https?://~', '', rtrim($this->config->str('APP_URL', 'https://b2b.shoesclothingstore.com'), '/')),
            ':company' => $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING'),
            ':owner' => $owner !== '' ? $this->lang->t('legal.owner_line', ['owner' => $owner]) : $this->placeholder('owner'),
            ':registered_office' => $this->config->str('LEGAL_REGISTERED_OFFICE', $this->config->str('CONTACT_ADDRESS', $this->placeholder('registered_office'))),
            ':vat' => self::isItalianVatNumber($vat) ? $vat : $this->placeholder('vat'),
            ':rea' => $this->config->str('LEGAL_REA', $this->placeholder('rea')),
            ':email_provider' => $this->config->str('LEGAL_EMAIL_PROVIDER', $this->lang->t('legal.default_email_provider')),
            ':email' => $this->config->str('CONTACT_EMAIL', $this->placeholder('email')),
            ':hosting' => $this->config->str('LEGAL_HOSTING_PROVIDER', $this->lang->t('legal.default_hosting')),
            ':session_days' => (string) max(1, $this->config->int('SESSION_LIFETIME_DAYS', 7)),
            ':min_items' => (string) $this->config->int('MIN_ORDER_ITEMS', 5),
            ':free_from' => (string) $this->shipping->freeFromItems(),
            ':fee' => TwigExtension::formatEur($this->shipping->fee()),
            ':days_min' => (string) max(1, $this->config->int('SHIPPING_DAYS_MIN', 4)),
            ':days_max' => (string) max(1, $this->config->int('SHIPPING_DAYS_MAX', 5)),
        ];
    }

    private function placeholder(string $field): string
    {
        return '[[' . $this->lang->t('legal.missing_' . $field) . ']]';
    }
}
