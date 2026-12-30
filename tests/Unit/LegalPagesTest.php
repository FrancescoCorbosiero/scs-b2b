<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\LegalPages;
use App\Service\ShippingService;
use App\Support\Config;
use App\Support\Lang;
use PHPUnit\Framework\TestCase;

/** Pagine legali (docs/13): dati mancanti solo per l'admin, IT ed EN allineati. */
final class LegalPagesTest extends TestCase
{
    /** @param array<string, string> $env */
    private function pages(array $env = [], string $locale = 'it'): LegalPages
    {
        $root = dirname(__DIR__, 2);
        $config = new Config(['ROOT_PATH' => $root] + $env);
        $lang = new Lang($root);
        $lang->setLocale($locale);

        return new LegalPages($config, $lang, new ShippingService($config));
    }

    public function testItalianVatNumberCheckDigit(): void
    {
        self::assertTrue(LegalPages::isItalianVatNumber('00743110157'));
        self::assertFalse(LegalPages::isItalianVatNumber('00743110158'));
        self::assertFalse(LegalPages::isItalianVatNumber('091460600729'), '12 cifre');
        self::assertTrue(LegalPages::isItalianVatNumber('09146060729'), 'quella della visura');
    }

    /** Pagine pubbliche: il dato mancante sparisce, l'avviso è solo per l'admin. */
    public function testMissingDataAreOmittedAndReportedToTheAdminOnly(): void
    {
        $pages = $this->pages(['CONTACT_VAT' => 'P.IVA 091460600729']);
        $seller = $pages->document('terms')['sections'][0]['text'][0];
        self::assertStringContainsString('partita IVA 091460600729.', $seller, 'mostrata come configurata');
        self::assertStringNotContainsString('REA', $seller);
        self::assertSame(['vat', 'rea'], $pages->missing());

        $empty = $this->pages()->document('terms')['sections'][0]['text'][0];
        self::assertStringNotContainsString('IVA', $empty);

        $complete = $this->pages(['CONTACT_VAT' => 'P.IVA 00743110157', 'LEGAL_REA' => 'BA-1']);
        self::assertSame([], $complete->missing());
        self::assertStringContainsString(
            'partita IVA 00743110157, numero REA BA-1.',
            $complete->document('terms')['sections'][0]['text'][0],
        );
    }

    public function testBothLocalesHaveTheSameStructureAndNoLeftoverTokens(): void
    {
        foreach (array_keys(LegalPages::PATHS) as $name) {
            $it = $this->pages()->document($name);
            $en = $this->pages([], 'en')->document($name);
            self::assertCount(count($it['sections']), $en['sections'], $name);
            foreach ($it['sections'] as $i => $section) {
                self::assertCount(count($section['text']), $en['sections'][$i]['text'], "{$name} § {$i}");
                self::assertCount(count($section['list']), $en['sections'][$i]['list'], "{$name} § {$i}");
            }
            foreach ([$it, $en] as $doc) {
                $json = (string) json_encode($doc, JSON_UNESCAPED_UNICODE);
                self::assertStringNotContainsString('[[', $json);
                self::assertDoesNotMatchRegularExpression('/(?<!scs):[a-z_]{3,}/', $json, 'dato non sostituito');
                self::assertStringNotContainsString('legal.', $json);
            }
        }
    }
}
