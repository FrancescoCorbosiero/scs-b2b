<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Modelli grafici della newsletter (docs/11). "Personalizzato" è il testo
 * libero; negli altri la grafica è fissa e si compilano solo pochi parametri:
 * titolo, messaggio, date e prodotti, con testi già pronti in IT ed EN
 * (chiavi newsletter_tpl.{modello}.subject|title|message). Nei testi {nome} è il
 * nome del cliente e {anno} l'anno degli auguri (greetingYear).
 *
 * Aggiungere un modello: una voce qui, templates/emails/newsletter/{chiave}.twig,
 * i testi in lang/, la voce in EmailTestService e la miniatura public/img/newsletter/modello-{chiave}.png.
 */
final class NewsletterTemplates
{
    public const CUSTOM = 'personalizzato';

    public const PRODUCTS_NONE = 'none';
    public const PRODUCTS_OPTIONAL = 'optional';
    public const PRODUCTS_REQUIRED = 'required';

    /** Tutti i campi data possibili: la chiave è anche il nome del parametro. */
    public const DATE_FIELDS = ['last_shipping', 'closed_from', 'reopen_on', 'deadline'];

    /** Gruppi nella pagina di scelta, nell'ordine in cui compaiono. */
    public const GROUPS = ['greetings', 'products', 'messages'];

    /** @var array<string, array{group: string, products: string, dates: list<string>, date_required: bool}> */
    private const ALL = [
        'anno-nuovo' => ['group' => 'greetings', 'products' => self::PRODUCTS_OPTIONAL, 'dates' => ['closed_from', 'reopen_on'], 'date_required' => false],
        'natale' => ['group' => 'greetings', 'products' => self::PRODUCTS_OPTIONAL, 'dates' => ['last_shipping', 'closed_from', 'reopen_on'], 'date_required' => false],
        'pasqua' => ['group' => 'greetings', 'products' => self::PRODUCTS_OPTIONAL, 'dates' => ['last_shipping', 'closed_from', 'reopen_on'], 'date_required' => false],
        'estate' => ['group' => 'greetings', 'products' => self::PRODUCTS_OPTIONAL, 'dates' => ['last_shipping', 'closed_from', 'reopen_on'], 'date_required' => false],
        'nuovi-arrivi' => ['group' => 'products', 'products' => self::PRODUCTS_REQUIRED, 'dates' => [], 'date_required' => false],
        'nuova-stagione' => ['group' => 'products', 'products' => self::PRODUCTS_REQUIRED, 'dates' => [], 'date_required' => false],
        'selezione' => ['group' => 'products', 'products' => self::PRODUCTS_REQUIRED, 'dates' => [], 'date_required' => false],
        'di-nuovo-disponibili' => ['group' => 'products', 'products' => self::PRODUCTS_REQUIRED, 'dates' => [], 'date_required' => false],
        'ultimi-pezzi' => ['group' => 'products', 'products' => self::PRODUCTS_REQUIRED, 'dates' => ['deadline'], 'date_required' => false],
        'black-friday' => ['group' => 'products', 'products' => self::PRODUCTS_REQUIRED, 'dates' => ['deadline'], 'date_required' => false],
        'orari' => ['group' => 'messages', 'products' => self::PRODUCTS_NONE, 'dates' => ['last_shipping', 'closed_from', 'reopen_on'], 'date_required' => true],
        'grazie' => ['group' => 'messages', 'products' => self::PRODUCTS_NONE, 'dates' => [], 'date_required' => false],
        self::CUSTOM => ['group' => 'messages', 'products' => self::PRODUCTS_OPTIONAL, 'dates' => [], 'date_required' => false],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array<string, list<string>> gruppo => chiavi dei modelli */
    public static function grouped(): array
    {
        $groups = array_fill_keys(self::GROUPS, []);
        foreach (self::ALL as $key => $template) {
            $groups[$template['group']][] = $key;
        }

        return $groups;
    }

    public static function exists(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    /** Chiave valida, o "personalizzato" se non esiste (più). */
    public static function normalize(?string $key): string
    {
        return $key !== null && self::exists($key) ? $key : self::CUSTOM;
    }

    /** @return array{key: string, group: string, products: string, dates: list<string>, date_required: bool} */
    public static function get(string $key): array
    {
        $key = self::normalize($key);

        return ['key' => $key] + self::ALL[$key];
    }

    /** L'anno a cui si fanno gli auguri: da luglio in poi è quello che viene. */
    public static function greetingYear(\DateTimeImmutable $now): int
    {
        return (int) $now->format('Y') + ((int) $now->format('n') >= 7 ? 1 : 0);
    }
}
