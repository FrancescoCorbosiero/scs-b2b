<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\NewsletterTemplates;
use PDO;

/**
 * Newsletter (docs/11): campagne, coda di invio per destinatario, consenso
 * dei clienti e prodotti da mettere in evidenza.
 *
 * I prodotti si leggono con colonne SCELTE una per una: mai offer_price né
 * prezzi di listino, perché le email escono dal login (Regole d'oro 1 e 2).
 */
final class NewsletterRepository
{
    public const KIND_NEWSLETTER = 'newsletter';
    public const KIND_INVITE = 'invite';
    /** Email libere di /admin/email (docs/14): stessa coda, ma mai visibili alla newsletter. */
    public const KIND_FREE = 'free';

    /** Da dove viene il consenso (users.newsletter_opt_in_source, docs/11). */
    public const SOURCE_SIGNUP = 'signup';
    public const SOURCE_ACCOUNT = 'account';
    public const SOURCE_LINK = 'link';
    public const SOURCE_ADMIN = 'admin';

    /** Migrazione che ha introdotto la newsletter: la sua data separa i clienti "di prima". */
    private const FIRST_MIGRATION = '0022_newsletter.sql';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_CANCELLED = 'cancelled';

    /** Colonne della campagna scritte da insert/update (dati validati da NewsletterService). */
    private const FIELDS = [
        'subject_it', 'body_it', 'subject_en', 'body_en', 'product_skus',
        'button_label_it', 'button_label_en', 'button_url', 'template', 'params',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    // ── Campagne ─────────────────────────────────────────────────────

    /** @param array<string, string|null> $data */
    public function insertCampaign(array $data, string $kind = self::KIND_NEWSLETTER): int
    {
        $now = date('Y-m-d H:i:s');
        $columns = implode(', ', self::FIELDS);
        $placeholders = implode(', ', array_fill(0, count(self::FIELDS), '?'));
        $stmt = $this->pdo->prepare(
            "INSERT INTO newsletter_campaigns (kind, status, {$columns}, created_at, updated_at)
             VALUES (?, ?, {$placeholders}, ?, ?)"
        );
        $stmt->execute([$kind, self::STATUS_DRAFT, ...$this->values($data), $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Si modifica solo una bozza: una volta inviata la campagna resta com'è.
     *
     * @param array<string, string|null> $data
     */
    public function updateCampaign(int $id, array $data): bool
    {
        $assignments = implode(', ', array_map(static fn (string $f): string => "{$f} = ?", self::FIELDS));
        $stmt = $this->pdo->prepare(
            "UPDATE newsletter_campaigns SET {$assignments}, updated_at = ? WHERE id = ? AND status = ?"
        );
        $stmt->execute([...$this->values($data), date('Y-m-d H:i:s'), $id, self::STATUS_DRAFT]);

        return $stmt->rowCount() > 0;
    }

    public function deleteDraft(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM newsletter_campaigns WHERE id = ? AND status = ?');
        $stmt->execute([$id, self::STATUS_DRAFT]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Una newsletter o un invito. Le email libere hanno altri destinatari e
     * altre regole: si leggono solo con findFree().
     *
     * @return array<string, mixed>|null
     */
    public function findCampaign(int $id): ?array
    {
        $campaign = $this->findAny($id);

        return $campaign === null || $campaign['kind'] === self::KIND_FREE ? null : $campaign;
    }

    /** @return array<string, mixed>|null */
    public function findFree(int $id): ?array
    {
        $campaign = $this->findAny($id);

        return $campaign === null || $campaign['kind'] !== self::KIND_FREE ? null : $campaign;
    }

    /** @return array<string, mixed>|null */
    private function findAny(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM newsletter_campaigns WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->castCampaign($row);
    }

    /**
     * Elenco per /admin/newsletter (o /admin/email con $free), con i conteggi della coda.
     *
     * @return list<array<string, mixed>>
     */
    public function listCampaigns(bool $free = false): array
    {
        $kind = $free ? '=' : '<>';
        $stmt = $this->pdo->prepare(
            "SELECT c.*,
                (SELECT COUNT(*) FROM newsletter_sends s WHERE s.campaign_id = c.id AND s.status = 'sent') AS sent_count,
                (SELECT COUNT(*) FROM newsletter_sends s WHERE s.campaign_id = c.id AND s.status = 'failed') AS failed_count
             FROM newsletter_campaigns c
             WHERE c.kind {$kind} ?
             ORDER BY c.created_at DESC, c.id DESC"
        );
        $stmt->execute([self::KIND_FREE]);
        $rows = $stmt->fetchAll();

        return array_map(function (array $row): array {
            $row = $this->castCampaign($row);
            $row['sent_count'] = (int) $row['sent_count'];
            $row['failed_count'] = (int) $row['failed_count'];

            return $row;
        }, $rows);
    }

    /** @return array{pending: int, sending: int, sent: int, failed: int, skipped: int} */
    public function sendStats(int $campaignId): array
    {
        $stats = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS n FROM newsletter_sends WHERE campaign_id = ? GROUP BY status');
        $stmt->execute([$campaignId]);
        foreach ($stmt->fetchAll() as $row) {
            if (array_key_exists($row['status'], $stats)) {
                $stats[$row['status']] = (int) $row['n'];
            }
        }

        return $stats;
    }

    /**
     * Destinatari con un problema (falliti o saltati), per la sezione tecnica.
     *
     * @return list<array<string, mixed>>
     */
    public function problemSends(int $campaignId, int $limit = 200): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, email, locale, status, error, created_at, sent_at FROM newsletter_sends
             WHERE campaign_id = ? AND status IN ('failed', 'skipped') ORDER BY id LIMIT " . max(1, $limit)
        );
        $stmt->execute([$campaignId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /**
     * "Invia": fotografa i destinatari nella coda e passa la campagna in
     * invio. Tutto o niente, e solo da bozza (un doppio click non la
     * accoda due volte).
     *
     * @param list<array{id: int|null, email: string, locale: string, name?: string}> $recipients id null = non è un cliente
     */
    public function queue(int $campaignId, array $recipients): bool
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE newsletter_campaigns SET status = ?, recipients_total = ?, queued_at = ?, updated_at = ?
                 WHERE id = ? AND status = ?'
            );
            $stmt->execute([self::STATUS_SENDING, count($recipients), $now, $now, $campaignId, self::STATUS_DRAFT]);
            if ($stmt->rowCount() === 0) {
                $this->pdo->rollBack();

                return false;
            }
            $insert = $this->pdo->prepare(
                'INSERT INTO newsletter_sends (campaign_id, user_id, email, name, locale, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($recipients as $r) {
                $insert->execute([$campaignId, $r['id'], $r['email'], $r['name'] ?? null, $r['locale'], 'pending', $now]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return true;
    }

    /** Ferma l'invio: chi non l'ha ancora ricevuta non la riceverà. */
    public function cancel(int $campaignId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE newsletter_campaigns SET status = ?, finished_at = ?, updated_at = ? WHERE id = ? AND status = ?'
        );
        $now = date('Y-m-d H:i:s');
        $stmt->execute([self::STATUS_CANCELLED, $now, $now, $campaignId, self::STATUS_SENDING]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        $skip = $this->pdo->prepare(
            "UPDATE newsletter_sends SET status = 'skipped', error = ? WHERE campaign_id = ? AND status = 'pending'"
        );
        $skip->execute(['Invio fermato dall\'admin', $campaignId]);

        return true;
    }

    /** Rimette in coda i destinatari falliti. @return int quanti */
    public function retryFailed(int $campaignId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE newsletter_sends SET status = 'pending', error = NULL WHERE campaign_id = ? AND status = 'failed'"
        );
        $stmt->execute([$campaignId]);
        $count = $stmt->rowCount();
        if ($count > 0) {
            $reopen = $this->pdo->prepare(
                'UPDATE newsletter_campaigns SET status = ?, finished_at = NULL, updated_at = ? WHERE id = ? AND status IN (?, ?)'
            );
            $reopen->execute([self::STATUS_SENDING, date('Y-m-d H:i:s'), $campaignId, self::STATUS_SENT, self::STATUS_SENDING]);
        }

        return $count;
    }

    // ── Coda di invio (cron) ─────────────────────────────────────────

    /**
     * Righe lasciate "in invio" da un giro interrotto (crash, container
     * riavviato): non si sa se l'email è partita, quindi si segnano fallite
     * invece di rispedirle da sole. L'admin decide con "Riprova".
     */
    public function failInterrupted(): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE newsletter_sends SET status = 'failed', error = ? WHERE status = 'sending'"
        );
        $stmt->execute(['Invio interrotto: forse non è partita. Usa "Riprova" per rispedirla.']);

        return $stmt->rowCount();
    }

    /** @return list<array{id: int, campaign_id: int, user_id: int|null, email: string, name: string, locale: string}> */
    public function nextPending(int $limit, bool $free = false): array
    {
        $kind = $free ? '=' : '<>';
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.campaign_id, s.user_id, s.email, s.name, s.locale
             FROM newsletter_sends s JOIN newsletter_campaigns c ON c.id = s.campaign_id
             WHERE s.status = 'pending' AND c.status = 'sending' AND c.kind {$kind} ?
             ORDER BY s.id LIMIT " . max(1, $limit)
        );
        $stmt->execute([self::KIND_FREE]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'campaign_id' => (int) $r['campaign_id'],
            'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            'email' => (string) $r['email'],
            'name' => (string) ($r['name'] ?? ''),
            'locale' => (string) $r['locale'],
        ], $stmt->fetchAll());
    }

    /** Prende in carico una riga: false se un altro giro l'ha già presa. */
    public function claim(int $sendId): bool
    {
        $stmt = $this->pdo->prepare("UPDATE newsletter_sends SET status = 'sending' WHERE id = ? AND status = 'pending'");
        $stmt->execute([$sendId]);

        return $stmt->rowCount() > 0;
    }

    public function markSent(int $sendId): void
    {
        $stmt = $this->pdo->prepare("UPDATE newsletter_sends SET status = 'sent', error = NULL, sent_at = ? WHERE id = ?");
        $stmt->execute([date('Y-m-d H:i:s'), $sendId]);
    }

    public function markFailed(int $sendId, string $error): void
    {
        $stmt = $this->pdo->prepare("UPDATE newsletter_sends SET status = 'failed', error = ? WHERE id = ?");
        $stmt->execute([mb_substr($error, 0, 500), $sendId]);
    }

    public function markSkipped(int $sendId, string $reason): void
    {
        $stmt = $this->pdo->prepare("UPDATE newsletter_sends SET status = 'skipped', error = ? WHERE id = ?");
        $stmt->execute([mb_substr($reason, 0, 500), $sendId]);
    }

    /** Le campagne in invio senza più nulla in coda diventano "inviate". */
    public function finishCompleted(): int
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "UPDATE newsletter_campaigns SET status = ?, finished_at = ?, updated_at = ?
             WHERE status = ? AND NOT EXISTS (
                SELECT 1 FROM newsletter_sends s WHERE s.campaign_id = newsletter_campaigns.id AND s.status IN ('pending', 'sending')
             )"
        );
        $stmt->execute([self::STATUS_SENT, $now, $now, self::STATUS_SENDING]);

        return $stmt->rowCount();
    }

    // ── Destinatari e consenso ───────────────────────────────────────

    /**
     * Iscritti: account attivi con consenso dato.
     *
     * @return list<array{id: int, email: string, locale: string}>
     */
    public function subscribers(): array
    {
        return $this->recipients('u.newsletter_opt_in = 1');
    }

    /**
     * Destinatari dell'invito una tantum: account attivi non iscritti, che
     * non si sono mai disiscritti e non sono già stati invitati.
     *
     * @return list<array{id: int, email: string, locale: string}>
     */
    public function inviteAudience(): array
    {
        return $this->recipients(
            'u.newsletter_opt_in = 0 AND u.newsletter_opt_out_at IS NULL AND u.newsletter_invited_at IS NULL'
        );
    }

    /** @return array{active: int, subscribed: int, invitable: int} */
    public function audienceCounts(): array
    {
        $stmt = $this->pdo->query(
            'SELECT
                COUNT(*) AS active,
                SUM(CASE WHEN newsletter_opt_in = 1 THEN 1 ELSE 0 END) AS subscribed,
                SUM(CASE WHEN newsletter_opt_in = 0 AND newsletter_opt_out_at IS NULL AND newsletter_invited_at IS NULL THEN 1 ELSE 0 END) AS invitable
             FROM users WHERE is_active = 1'
        );
        $row = $stmt === false ? false : $stmt->fetch();

        return [
            'active' => (int) ($row['active'] ?? 0),
            'subscribed' => (int) ($row['subscribed'] ?? 0),
            'invitable' => (int) ($row['invitable'] ?? 0),
        ];
    }

    /** @return array<string, mixed>|null */
    public function findUserByToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE newsletter_token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** Token dei link nelle email: generato una volta e poi sempre lo stesso. */
    public function tokenFor(int $userId): string
    {
        $stmt = $this->pdo->prepare('SELECT newsletter_token FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $token = $stmt->fetchColumn();
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $token = bin2hex(random_bytes(16));
        $update = $this->pdo->prepare('UPDATE users SET newsletter_token = ? WHERE id = ? AND newsletter_token IS NULL');
        $update->execute([$token, $userId]);
        if ($update->rowCount() === 0) {
            // generato nel frattempo da un altro giro: vale quello
            $stmt->execute([$userId]);

            return (string) $stmt->fetchColumn();
        }

        return $token;
    }

    /**
     * Scelta fatta dal cliente. $at: quando ha dato il consenso (default adesso).
     * Il "no" si registra anche se non era iscritto: così non viene più
     * invitato né iscritto dall'admin.
     */
    public function setOptIn(int $userId, bool $optIn, ?string $at = null, ?string $source = null): void
    {
        $now = date('Y-m-d H:i:s');
        if ($optIn) {
            $stmt = $this->pdo->prepare(
                'UPDATE users SET newsletter_opt_in = 1, newsletter_opt_in_at = ?, newsletter_opt_in_source = ?,
                    newsletter_opt_in_note = NULL, newsletter_opt_out_at = NULL, updated_at = ?
                 WHERE id = ? AND newsletter_opt_in = 0'
            );
            $stmt->execute([$at !== null && $at !== '' ? $at : $now, $source, $now, $userId]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE users SET newsletter_opt_in = 0, newsletter_opt_out_at = ?, updated_at = ?
                 WHERE id = ? AND (newsletter_opt_in = 1 OR newsletter_opt_out_at IS NULL)'
            );
            $stmt->execute([$now, $now, $userId]);
        }
    }

    /** Da quando esiste la newsletter in questa installazione (null = non si sa). */
    public function startedAt(): ?string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT applied_at FROM migrations WHERE filename = ?');
            $stmt->execute([self::FIRST_MIGRATION]);
        } catch (\PDOException) {
            return null; // database creato senza bin/migrate.php (sviluppo)
        }
        $at = $stmt->fetchColumn();

        return is_string($at) && $at !== '' ? $at : null;
    }

    /**
     * Clienti attivi registrati prima della newsletter e che non hanno mai
     * risposto: né iscritti, né disiscritti, né già invitati (chi ha ignorato
     * l'invito non viene iscritto). Per chi arriva dal form conta la data
     * della richiesta, non quella dell'approvazione.
     *
     * @return list<array{id: int, name: string, company: string, email: string, registered_at: string, from_signup: bool}>
     */
    public function customersBeforeNewsletter(): array
    {
        $startedAt = $this->startedAt();
        if ($startedAt === null) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.name, u.company, u.email, u.created_at,
                (SELECT MIN(r.created_at) FROM account_requests r WHERE r.user_id = u.id) AS requested_at
             FROM users u
             WHERE u.is_active = 1 AND u.newsletter_opt_in = 0
                AND u.newsletter_opt_out_at IS NULL AND u.newsletter_invited_at IS NULL
                AND COALESCE((SELECT MIN(r.created_at) FROM account_requests r WHERE r.user_id = u.id), u.created_at) < ?
             ORDER BY u.name, u.id'
        );
        $stmt->execute([$startedAt]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'company' => (string) ($r['company'] ?? ''),
            'email' => (string) $r['email'],
            'registered_at' => (string) ($r['requested_at'] ?? $r['created_at']),
            'from_signup' => $r['requested_at'] !== null,
        ], $stmt->fetchAll());
    }

    /**
     * Consenso raccolto fuori dal sito e dichiarato dal titolare: data di
     * adesso e origine "admin", mai spacciato per una casella del cliente.
     * Un "no" arrivato nel frattempo vince.
     */
    public function declareOptIn(int $userId, string $note): bool
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE users SET newsletter_opt_in = 1, newsletter_opt_in_at = ?, newsletter_opt_in_source = ?,
                newsletter_opt_in_note = ?, updated_at = ?
             WHERE id = ? AND is_active = 1 AND newsletter_opt_in = 0
                AND newsletter_opt_out_at IS NULL AND newsletter_invited_at IS NULL'
        );
        $stmt->execute([$now, self::SOURCE_ADMIN, $note, $now, $userId]);

        return $stmt->rowCount() > 0;
    }

    public function markInvited(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET newsletter_invited_at = ? WHERE id = ?');
        $stmt->execute([date('Y-m-d H:i:s'), $userId]);
    }

    // ── Prodotti in evidenza (MAI prezzi) ────────────────────────────

    /**
     * Ricerca per il selettore prodotti dell'editor: SKU, nome o brand.
     *
     * @return list<array{sku: string, name: string, brand: string, image_url: string, total_quantity: int}>
     */
    public function searchProducts(string $q, int $limit = 12): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        // "!" e non "\": in MySQL ESCAPE '\' è un errore di sintassi (in SQLite no)
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $stmt = $this->pdo->prepare(
            "SELECT sku, name, brand, image_url, total_quantity FROM products
             WHERE is_active = 1 AND (sku LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!' OR brand LIKE ? ESCAPE '!')
             ORDER BY (sku = ?) DESC, total_quantity DESC, name LIMIT " . max(1, $limit)
        );
        $stmt->execute([$like, $like, $like, $q]);

        return array_map(self::castProduct(...), $stmt->fetchAll());
    }

    /**
     * Prodotti più disponibili, per gli esempi dei modelli.
     *
     * @return list<array{sku: string, name: string, brand: string, image_url: string, total_quantity: int}>
     */
    public function topProducts(int $limit): array
    {
        $stmt = $this->pdo->query(
            'SELECT sku, name, brand, image_url, total_quantity FROM products
             WHERE is_active = 1 ORDER BY total_quantity DESC, sku LIMIT ' . max(1, $limit)
        );

        return array_map(self::castProduct(...), $stmt === false ? [] : $stmt->fetchAll());
    }

    /**
     * Prodotti attivi per SKU, nell'ordine dato (gli SKU non più a catalogo
     * spariscono dall'email invece di mostrare una scheda vuota).
     *
     * @param list<string> $skus
     * @return list<array{sku: string, name: string, brand: string, image_url: string, total_quantity: int}>
     */
    public function productsBySkus(array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($skus), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT sku, name, brand, image_url, total_quantity FROM products WHERE is_active = 1 AND sku IN ({$placeholders})"
        );
        $stmt->execute(array_values($skus));
        $bySku = [];
        foreach ($stmt->fetchAll() as $row) {
            $bySku[(string) $row['sku']] = self::castProduct($row);
        }
        $ordered = [];
        foreach ($skus as $sku) {
            if (isset($bySku[$sku])) {
                $ordered[] = $bySku[$sku];
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{sku: string, name: string, brand: string, image_url: string, total_quantity: int}
     */
    private static function castProduct(array $row): array
    {
        return [
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'brand' => (string) $row['brand'],
            'image_url' => (string) ($row['image_url'] ?? ''),
            'total_quantity' => (int) $row['total_quantity'],
        ];
    }

    /** @return list<array{id: int, email: string, locale: string}> */
    private function recipients(string $condition): array
    {
        $stmt = $this->pdo->query(
            "SELECT u.id, u.email, u.locale FROM users u WHERE u.is_active = 1 AND {$condition} ORDER BY u.id"
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'locale' => (string) $r['locale'],
        ], $stmt === false ? [] : $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function castCampaign(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['recipients_total'] = (int) $row['recipients_total'];

        return $row;
    }

    /**
     * @param array<string, string|null> $data
     * @return list<string|null>
     */
    private function values(array $data): array
    {
        $data['template'] ??= NewsletterTemplates::CUSTOM;

        return array_map(static fn (string $f): ?string => $data[$f] ?? null, self::FIELDS);
    }
}
