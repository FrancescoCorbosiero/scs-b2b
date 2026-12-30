<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** bin/env-set.sh: cambia solo le chiavi chieste, con copia, e non tocca i segreti. */
final class EnvSetScriptTest extends TestCase
{
    private const ENV = "# note\nADMIN_PASSWORD_HASH='\$argon2id\$a/b&c\\1'\nCONTACT_VAT=\"vecchia\"\n#CONTACT_VAT=no\nLEGAL_REA=   # vuoto";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/env-set-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bin', 0777, true);
        copy(dirname(__DIR__, 2) . '/bin/env-set.sh', $this->root . '/bin/env-set.sh');
        file_put_contents($this->root . '/.env', self::ENV);
        chmod($this->root . '/.env', 0640);
    }

    protected function tearDown(): void
    {
        foreach ([...$this->backups(), $this->root . '/.env', $this->root . '/bin/env-set.sh'] as $file) {
            unlink($file);
        }
        rmdir($this->root . '/bin');
        rmdir($this->root);
    }

    /** @return list<string> */
    private function backups(): array
    {
        return glob($this->root . '/.env.backup-*') ?: [];
    }

    private function env(): string
    {
        return (string) file_get_contents($this->root . '/.env');
    }

    /** @return array{int, string} codice di uscita e testo stampato */
    private function script(string ...$args): array
    {
        exec('bash ' . escapeshellarg($this->root . '/bin/env-set.sh') . ' ' . implode(' ', array_map(escapeshellarg(...), $args)) . ' 2>&1 </dev/null', $output, $code);

        return [$code, implode("\n", $output)];
    }

    public function testOnlyTheRequestedKeysChangeAndABackupIsKept(): void
    {
        $args = ['CONTACT_VAT=P.IVA 1 & /2', 'LEGAL_REA=BA-1', 'CONTACT_OWNER_NAME=Anna Neri'];
        [$code, $output] = $this->script('--yes', ...$args);
        self::assertSame(0, $code, $output);
        self::assertSame(
            "# note\nADMIN_PASSWORD_HASH='\$argon2id\$a/b&c\\1'\nCONTACT_VAT=\"P.IVA 1 & /2\"\n#CONTACT_VAT=no\nLEGAL_REA=\"BA-1\"\nCONTACT_OWNER_NAME=\"Anna Neri\"\n",
            $this->env(),
        );
        self::assertStringNotContainsString('argon', $output);
        self::assertCount(1, $this->backups());
        self::assertSame(self::ENV, file_get_contents($this->backups()[0]));
        self::assertSame(0640, fileperms($this->backups()[0]) & 0777);
        self::assertSame(0640, fileperms($this->root . '/.env') & 0777);

        // rilanciato: niente da cambiare, nessuna altra copia
        self::assertSame(0, $this->script('--yes', ...$args)[0]);
        self::assertCount(1, $this->backups());
    }

    public function testNothingIsWrittenWithoutConfirmationOrWithBadInput(): void
    {
        self::assertSame(0, $this->script('--dry-run', 'LEGAL_REA=BA-1')[0]);
        foreach ([['LEGAL_REA=BA-1'], ['--yes', 'DB_PASSWORD=x'], ['--yes', 'LEGAL_REA=$(id)'], ['--yes', 'LEGAL_REA=a"b'], ['--yes', "LEGAL_REA=a\nb"], ['--yes', '--show', 'ADMIN_PASSWORD_HASH'], []] as $args) {
            self::assertSame(1, $this->script(...$args)[0], implode(' ', $args));
        }
        self::assertSame(self::ENV, $this->env());
        self::assertSame([], $this->backups());
    }
}
