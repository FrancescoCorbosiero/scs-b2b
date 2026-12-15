<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * Ultima chiamata di ogni sito collegato all'API catalogo (docs/10): la
 * dashboard admin la usa per accorgersi di un sito che non legge più il
 * listino (giù, token sbagliato, rete). Una riga per client, aggiornata in
 * place: niente tabella che cresce a ogni richiesta.
 */
final class ApiClientRepository
{
    /** L'API catalogo ha un solo token, quindi un solo client. */
    public const CATALOG = 'catalog';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * 200/304 = lettura riuscita (304: listino invariato), 401 = token
     * sbagliato. Un 401 non tocca last_ok_at né last_user_agent: può venire
     * da chiunque trovi l'URL.
     */
    public function record(string $name, int $status, string $userAgent): void
    {
        $now = date('Y-m-d H:i:s');
        $ok = $status === 200 || $status === 304;
        $full = $status === 200 ? 1 : 0;

        if ($this->find($name) === null) {
            try {
                $this->pdo->prepare(
                    'INSERT INTO api_clients (name, last_request_at, last_status, last_ok_at, last_unauthorized_at,
                        ok_requests, full_responses, last_user_agent)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$name, $now, $status, $ok ? $now : null, $ok ? null : $now,
                    $ok ? 1 : 0, $full, $ok ? $userAgent : null]);

                return;
            } catch (\PDOException) {
                // due prime richieste insieme: la riga ora c'è, si aggiorna
            }
        }

        if ($ok) {
            $this->pdo->prepare(
                'UPDATE api_clients SET last_request_at = ?, last_status = ?, last_ok_at = ?,
                    ok_requests = ok_requests + 1, full_responses = full_responses + ?, last_user_agent = ?
                 WHERE name = ?'
            )->execute([$now, $status, $now, $full, $userAgent, $name]);
        } else {
            $this->pdo->prepare(
                'UPDATE api_clients SET last_request_at = ?, last_status = ?, last_unauthorized_at = ? WHERE name = ?'
            )->execute([$now, $status, $now, $name]);
        }
    }

    /** @return array<string, mixed>|null */
    public function find(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM api_clients WHERE name = ?');
        $stmt->execute([$name]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}
