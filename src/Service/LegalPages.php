<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Config;
use App\Support\Lang;
use App\Support\TwigExtension;

/**
 * Pagine legali: privacy, cookie e condizioni di vendita (docs/13-legal.md).
 * I testi stanno in lang/legal/<locale>.php, i dati variabili nel .env. Le
 * pagine sono sempre pubbliche: un dato mancante si omette dal testo, mai
 * inventato, e si segnala solo all'admin (missing()).
 */
final class LegalPages
{
    /** Versione dei testi, salvata con ogni ordine: aggiornarla a ogni modifica sostanziale. */
    public const VERSION = '2026-12-22';

    /** documento => percorso pubblico */
    public const PATHS = ['privacy' => '/privacy', 'cookie' => '/cookie', 'terms' => '/termini'];

    /** Titolare della ditta individuale, se il .env non dice altro. */
    private const DEFAULT_OWNER = 'Vanessa de Vincenzo';

    public function __construct(
        private readonly Config $config,
        private readonly Lang $lang,
        private readonly ShippingService $shipping,
    ) {
    }

    /**
     * Documento nel locale corrente, con i dati della configurazione.
     *
     * @return array{title: string, intro: string,
     *   sections: list<array{title: string, text: list<string>, list: list<string>}>}
     */
    public function document(string $name): array
    {
        $documents = require $this->config->rootPath() . '/lang/legal/' . $this->lang->locale() . '.php';
        $source = $documents[$name];
        $values = $this->values();
        $fill = static fn (string $text): string => strtr($text, $values);

        $sections = [];
        foreach ($source['sections'] as $section) {
            $sections[] = [
                'title' => $section['title'],
                'text' => array_map($fill, $section['text'] ?? []),
                'list' => array_map($fill, $section['list'] ?? []),
            ];
        }

        return ['title' => $source['title'], 'intro' => $fill($source['intro']), 'sections' => $sections];
    }

    /**
     * Dati del titolare da completare o controllare nel .env: avviso per il
     * solo admin, i clienti non lo vedono.
     *
     * @return list<'vat'|'rea'>
     */
    public function missing(): array
    {
        $missing = [];
        if (!self::isItalianVatNumber((string) preg_replace('/\D/', '', $this->vatNumber()))) {
            $missing[] = 'vat';
        }
        if ($this->config->str('LEGAL_REA') === '') {
            $missing[] = 'rea';
        }

        return $missing;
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
        $vat = $this->vatNumber();
        $rea = $this->config->str('LEGAL_REA');

        return [
            ':site' => (string) preg_replace('~^https?://~', '', rtrim($this->config->str('APP_URL', 'https://b2b.shoesclothingstore.com'), '/')),
            ':company' => $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING'),
            ':owner' => $this->lang->t('legal.owner', ['name' => $this->config->str('LEGAL_OWNER_NAME', self::DEFAULT_OWNER)]),
            ':registered_office' => $this->config->str('LEGAL_REGISTERED_OFFICE', $this->config->str('CONTACT_ADDRESS', 'Via Paolo Ricci 12/a, 76121 Barletta (BT)')),
            ':vat_part' => $vat !== '' ? $this->lang->t('legal.vat_part', ['vat' => $vat]) : '',
            ':rea_part' => $rea !== '' ? $this->lang->t('legal.rea_part', ['rea' => $rea]) : '',
            ':email_provider' => $this->config->str('LEGAL_EMAIL_PROVIDER', $this->lang->t('legal.default_email_provider')),
            ':email' => $this->config->str('CONTACT_EMAIL', 'shoes.clothing_reselling@yahoo.com'),
            ':hosting' => $this->config->str('LEGAL_HOSTING_PROVIDER', $this->lang->t('legal.default_hosting')),
            ':session_days' => (string) max(1, $this->config->int('SESSION_LIFETIME_DAYS', 7)),
            ':min_items' => (string) $this->config->int('MIN_ORDER_ITEMS', 5),
            ':free_from' => (string) $this->shipping->freeFromItems(),
            ':fee' => TwigExtension::formatEur($this->shipping->fee()),
            ':days_min' => (string) max(1, $this->config->int('SHIPPING_DAYS_MIN', 4)),
            ':days_max' => (string) max(1, $this->config->int('SHIPPING_DAYS_MAX', 5)),
        ];
    }

    /** Numero come configurato in CONTACT_VAT, senza l'etichetta ("P.IVA 012…"). */
    private function vatNumber(): string
    {
        return self::stripVatLabel($this->config->str('CONTACT_VAT'));
    }

    /** Titolare da stampare sui documenti: lo stesso di ricevute e pagine legali. */
    public static function ownerName(Config $config): string
    {
        return $config->str('CONTACT_OWNER_NAME', $config->str('LEGAL_OWNER_NAME', self::DEFAULT_OWNER));
    }

    /** "P.IVA 012…" → "012…" */
    public static function stripVatLabel(string $vat): string
    {
        return trim((string) preg_replace('/^\s*(p\.?\s*iva|partita\s+iva|vat)\b[\s:.]*/iu', '', $vat));
    }
}
