<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Accesso tipizzato alla configurazione applicativa (variabili d'ambiente).
 * Ogni chiave è documentata in .env.example.
 */
final class Config
{
    public const DEFAULT_COMPANY_NAME = 'SHOES & CLOTHING DISTRIBUTION (B2B)';

    /** @param array<string, string> $values */
    public function __construct(private readonly array $values)
    {
    }

    public static function fromEnv(string $rootPath): self
    {
        $values = ['ROOT_PATH' => rtrim($rootPath, '/')];
        foreach ($_ENV as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $values[$key] = $value;
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && is_string($value) && !isset($values[$key])) {
                $values[$key] = $value;
            }
        }

        return new self($values);
    }

    public function str(string $key, string $default = ''): string
    {
        $value = $this->values[$key] ?? '';

        return $value !== '' ? $value : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->values[$key] ?? '';

        return is_numeric($value) ? (int) $value : $default;
    }

    public function float(string $key, float $default = 0.0): float
    {
        $value = $this->values[$key] ?? '';

        return is_numeric($value) ? (float) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = strtolower($this->values[$key] ?? '');
        if ($value === '') {
            return $default;
        }

        return in_array($value, ['1', 'true', 'on', 'yes'], true);
    }

    public function rootPath(): string
    {
        return $this->values['ROOT_PATH'] ?? dirname(__DIR__, 2);
    }

    public function isProduction(): bool
    {
        return $this->str('APP_ENV', 'production') === 'production';
    }

    /**
     * Nome commerciale mostrato su sito, email e documenti. Non è la
     * denominazione legale: quella è il titolare (CONTACT_OWNER_NAME).
     */
    public function companyName(): string
    {
        return $this->str('CONTACT_COMPANY_NAME', self::DEFAULT_COMPANY_NAME);
    }

    /**
     * Coordinate per il bonifico, unico canale di pagamento (docs/06): pagine,
     * email e pro-forma le leggono tutte da qui.
     *
     * @return array{holder: string, name: string, iban: string, bic: string}
     */
    public function bankDetails(): array
    {
        return [
            'holder' => $this->str('BANK_ACCOUNT_HOLDER'),
            'name' => $this->str('BANK_NAME'),
            'iban' => $this->str('BANK_IBAN'),
            'bic' => $this->str('BANK_BIC'),
        ];
    }
}
