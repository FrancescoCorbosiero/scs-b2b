<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Modelli grafici della newsletter (docs/11). "Personalizzato" è il testo
 * libero; negli altri la grafica è fissa e si compilano solo pochi parametri:
 * titolo, messaggio, date e prodotti, con testi già pronti in IT ed EN
 * (chiavi newsletter_tpl.{modello}.subject|title|message).
 *
 * Aggiungere un modello: una voce qui, templates/emails/newsletter/{chiave}.twig,
 * i testi in lang/ e la miniatura public/img/newsletter/modello-{chiave}.png.
 */
final class NewsletterTemplates
{
    public const CUSTOM = 'personalizzato';

    public const PRODUCTS_NONE = 'none';
    public const PRODUCTS_OPTIONAL = 'optional';
    public const PRODUCTS_REQUIRED = 'required';

    /** Tutti i campi data possibili: la chiave è anche il nome del parametro. */
    public const DATE_FIELDS = ['last_shipping', 'closed_from', 'reopen_on', 'deadline'];

    /** @var array<string, array{products: string, dates: list<string>, date_required: bool}> */
    private const ALL = [
        'natale' => ['products' => self::PRODUCTS_OPTIONAL, 'dates' => ['last_shipping', 'closed_from', 'reopen_on'], 'date_required' => false],
        'nuovi-arrivi' => ['products' => self::PRODUCTS_REQUIRED, 'dates' => [], 'date_required' => false],
        'selezione' => ['products' => self::PRODUCTS_REQUIRED, 'dates' => [], 'date_required' => false],
        'ultimi-pezzi' => ['products' => self::PRODUCTS_REQUIRED, 'dates' => ['deadline'], 'date_required' => false],
        'orari' => ['products' => self::PRODUCTS_NONE, 'dates' => ['last_shipping', 'closed_from', 'reopen_on'], 'date_required' => true],
        self::CUSTOM => ['products' => self::PRODUCTS_OPTIONAL, 'dates' => [], 'date_required' => false],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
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

    /** @return array{key: string, products: string, dates: list<string>, date_required: bool} */
    public static function get(string $key): array
    {
        $key = self::normalize($key);

        return ['key' => $key] + self::ALL[$key];
    }
}
