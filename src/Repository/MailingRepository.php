<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * Email libere (docs/14): liste salvate, clienti da scegliere e contatti che
 * non sono clienti (consenso dichiarato e disiscrizione). Messaggi e coda di
 * invio sono in NewsletterRepository (kind = 'free').
 */
final class MailingRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    // ── Liste ────────────────────────────────────────────────────────

    /** @return list<array{id: int, name: string, consent_note: string, members: int, updated_at: string}> */
    public function lists(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.id, l.name, l.consent_note, l.updated_at,
                (SELECT COUNT(*) FROM mailing_list_members m WHERE m.list_id = l.id) AS members
             FROM mailing_lists l ORDER BY l.name, l.id'
        );
        $stmt->execute();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'consent_note' => (string) ($r['consent_note'] ?? ''),
            'members' => (int) $r['members'],
            'updated_at' => (string) $r['updated_at'],
        ], $stmt->fetchAll());
    }

    /** @return array{id: int, name: string, consent_note: string}|null */
    public function findList(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, consent_note FROM mailing_lists WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'consent_note' => (string) ($row['consent_note'] ?? ''),
        ];
    }

    /** @return array<string, string> email => nome */
    public function members(int $listId): array
    {
        $stmt = $this->pdo->prepare('SELECT email, name FROM mailing_list_members WHERE list_id = ? ORDER BY id');
        $stmt->execute([$listId]);
        $members = [];
        foreach ($stmt->fetchAll() as $row) {
            $members[(string) $row['email']] = (string) ($row['name'] ?? '');
        }

        return $members;
    }

    /**
     * Crea ($id null) o riscrive una lista coi suoi indirizzi.
     *
     * @param array<string, string> $members email => nome
     */
    public function saveList(?int $id, string $name, string $consentNote, array $members): int
    {
        $now = date('Y-m-d H:i:s');
        $note = $consentNote !== '' ? $consentNote : null;
        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                $stmt = $this->pdo->prepare('INSERT INTO mailing_lists (name, consent_note, created_at, updated_at) VALUES (?, ?, ?, ?)');
                $stmt->execute([$name, $note, $now, $now]);
                $id = (int) $this->pdo->lastInsertId();
            } else {
                $stmt = $this->pdo->prepare('UPDATE mailing_lists SET name = ?, consent_note = ?, updated_at = ? WHERE id = ?');
                $stmt->execute([$name, $note, $now, $id]);
                $this->pdo->prepare('DELETE FROM mailing_list_members WHERE list_id = ?')->execute([$id]);
            }
            $insert = $this->pdo->prepare('INSERT INTO mailing_list_members (list_id, email, name) VALUES (?, ?, ?)');
            foreach ($members as $email => $memberName) {
                $insert->execute([$id, $email, $memberName !== '' ? $memberName : null]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $id;
    }

    public function deleteList(int $id): bool
    {
        // esplicito: SQLite (sviluppo) non applica ON DELETE CASCADE
        $this->pdo->prepare('DELETE FROM mailing_list_members WHERE list_id = ?')->execute([$id]);
        $stmt = $this->pdo->prepare('DELETE FROM mailing_lists WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    // ── Clienti ──────────────────────────────────────────────────────

    /**
     * Tutti gli account, anche disattivati: un indirizzo incollato può essere
     * di un cliente, e allora valgono le sue scelte sulla newsletter.
     *
     * @return list<array{id: int, email: string, name: string, company: string, locale: string, active: bool, subscribed: bool, opted_out: bool}>
     */
    public function customers(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, email, name, company, locale, is_active, newsletter_opt_in, newsletter_opt_out_at FROM users ORDER BY name, id'
        );
        $stmt->execute();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'name' => (string) $r['name'],
            'company' => (string) ($r['company'] ?? ''),
            'locale' => (string) $r['locale'],
            'active' => (bool) $r['is_active'],
            'subscribed' => (bool) $r['newsletter_opt_in'],
            'opted_out' => !(bool) $r['newsletter_opt_in'] && $r['newsletter_opt_out_at'] !== null,
        ], $stmt->fetchAll());
    }

    // ── Contatti che non sono clienti ────────────────────────────────

    /** @return array<string, true> indirizzi che si sono disiscritti */
    public function optedOut(): array
    {
        $stmt = $this->pdo->prepare('SELECT email FROM mailing_contacts WHERE opted_out_at IS NOT NULL');
        $stmt->execute();

        return array_fill_keys(array_map(static fn (array $r): string => (string) $r['email'], $stmt->fetchAll()), true);
    }

    /** @return array{id: int, email: string, token: string, opted_out_at: string|null}|null */
    public function findContact(string $email): ?array
    {
        return $this->contactWhere('email', $email);
    }

    /** @return array{id: int, email: string, token: string, opted_out_at: string|null}|null */
    public function findContactByToken(string $token): ?array
    {
        return preg_match('/^[a-f0-9]{32}$/', $token) === 1 ? $this->contactWhere('token', $token) : null;
    }

    /** Registra il consenso dichiarato dal titolare; una disiscrizione già arrivata resta. */
    public function saveConsent(string $email, string $note): void
    {
        $now = date('Y-m-d H:i:s');
        if ($this->findContact($email) === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO mailing_contacts (email, token, consent_note, consent_at, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$email, bin2hex(random_bytes(16)), $note, $now, $now]);

            return;
        }
        $stmt = $this->pdo->prepare('UPDATE mailing_contacts SET consent_note = ?, consent_at = ? WHERE email = ? AND opted_out_at IS NULL');
        $stmt->execute([$note, $now, $email]);
    }

    public function optOut(int $contactId): void
    {
        $stmt = $this->pdo->prepare('UPDATE mailing_contacts SET opted_out_at = ? WHERE id = ? AND opted_out_at IS NULL');
        $stmt->execute([date('Y-m-d H:i:s'), $contactId]);
    }

    /** @return array{id: int, email: string, token: string, opted_out_at: string|null}|null */
    private function contactWhere(string $column, string $value): ?array
    {
        $stmt = $this->pdo->prepare("SELECT id, email, token, opted_out_at FROM mailing_contacts WHERE {$column} = ?");
        $stmt->execute([$value]);
        $row = $stmt->fetch();

        return $row === false ? null : [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'token' => (string) $row['token'],
            'opted_out_at' => $row['opted_out_at'] !== null ? (string) $row['opted_out_at'] : null,
        ];
    }
}
