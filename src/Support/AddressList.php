<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Legge un elenco di indirizzi incollato da qualsiasi parte: separati da
 * virgola, punto e virgola, spazi o a capo, "Nome <email>", oppure righe di un
 * CSV con nome ed email.
 */
final class AddressList
{
    /**
     * Indirizzi in minuscolo, senza doppioni; vince il primo nome trovato.
     *
     * @return array{valid: array<string, string>, invalid: list<string>} valid: email => nome ('' = senza nome)
     */
    public static function parse(string $text): array
    {
        $valid = [];
        $invalid = [];
        $add = static function (string $email, string $name) use (&$valid): void {
            $key = mb_strtolower($email);
            if (($valid[$key] ?? '') === '') {
                $valid[$key] = $name;
            }
        };
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            // una riga con un solo indirizzo: tutto il resto è il nome
            if (substr_count($line, '@') === 1 && preg_match('/[^\s,;<>"\'()]+@[^\s,;<>"\'()]+/u', $line, $m) === 1 && self::isEmail($m[0])) {
                $add($m[0], self::cleanName(str_replace($m[0], ' ', $line)));
                continue;
            }
            foreach (preg_split('/[,;\t]+/', $line) ?: [] as $item) {
                $item = trim($item);
                if (preg_match('/^(.*?)<\s*([^<>\s]+)\s*>$/u', $item, $m) === 1 && self::isEmail($m[2])) {
                    $add($m[2], self::cleanName($m[1]));
                    continue;
                }
                foreach (preg_split('/\s+/u', $item, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                    if (self::isEmail($word)) {
                        $add($word, '');
                    } else {
                        $invalid[] = mb_strimwidth($word, 0, 80, '…');
                    }
                }
            }
        }

        return ['valid' => $valid, 'invalid' => array_values(array_unique($invalid))];
    }

    /**
     * Elenco → testo, una riga per indirizzo ("Nome <email>").
     *
     * @param array<string, string> $addresses email => nome
     */
    public static function format(array $addresses): string
    {
        $lines = [];
        foreach ($addresses as $email => $name) {
            $lines[] = $name !== '' ? "{$name} <{$email}>" : (string) $email;
        }

        return implode("\n", $lines);
    }

    private static function isEmail(string $email): bool
    {
        return mb_strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[<>"()]+/u', ' ', $name);
        $name = (string) preg_replace('/\s*[,;\t]+\s*/u', ' ', $name);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 190);
    }
}
