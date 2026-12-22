<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\LegalPages;
use App\Service\ShippingService;
use App\Support\Config;
use App\Support\Lang;
use PHPUnit\Framework\TestCase;

/** Pagine legali (docs/12): bozza di default, segnaposto, IT ed EN allineati. */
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

    public function testNotPublishedByDefault(): void
    {
        self::assertFalse(LegalPages::isPublished(new Config([])));
        self::assertTrue(LegalPages::isPublished(new Config(['LEGAL_PUBLISHED' => '1'])));
    }

    public function testItalianVatNumberCheckDigit(): void
    {
        self::assertTrue(LegalPages::isItalianVatNumber('00743110157'));
        self::assertFalse(LegalPages::isItalianVatNumber('00743110158'));
        self::assertFalse(LegalPages::isItalianVatNumber('091460600729'), '12 cifre');
    }

    public function testMissingAndMalformedDataBecomePlaceholders(): void
    {
        $doc = $this->pages(['CONTACT_VAT' => 'P.IVA 091460600729'])->document('terms');
        $json = (string) json_encode($doc);
        self::assertStringNotContainsString('091460600729', $json);
        self::assertStringContainsString('partita IVA da verificare', $json);

        $complete = $this->pages([
            'CONTACT_VAT' => 'P.IVA 00743110157', 'CONTACT_OWNER_NAME' => 'Rossi Mario', 'CONTACT_EMAIL' => 'a@example.com',
            'LEGAL_REA' => 'BA-1', 'LEGAL_REGISTERED_OFFICE' => 'Via Prova 1',
        ])->document('terms');
        self::assertLessThan($doc['missing'], $complete['missing']);
        self::assertStringContainsString('00743110157', (string) json_encode($complete));
    }

    public function testBothLocalesHaveTheSameStructureAndNoLeftoverTokens(): void
    {
        foreach (array_keys(LegalPages::PATHS) as $name) {
            $it = $this->pages()->document($name);
            $en = $this->pages([], 'en')->document($name);
            self::assertSame($it['missing'], $en['missing'], $name);
            self::assertCount(count($it['sections']), $en['sections'], $name);
            foreach ($it['sections'] as $i => $section) {
                self::assertCount(count($section['text']), $en['sections'][$i]['text'], "{$name} § {$i}");
                self::assertCount(count($section['list']), $en['sections'][$i]['list'], "{$name} § {$i}");
            }
            foreach ([$it, $en] as $doc) {
                $json = (string) json_encode($doc, JSON_UNESCAPED_UNICODE);
                self::assertStringNotContainsString('[[', str_replace(['":[[{', '],[{'], '', $json));
                self::assertDoesNotMatchRegularExpression('/[ (]:[a-z_]+/', $json, 'dato non sostituito');
                self::assertStringNotContainsString('legal.missing_', $json);
            }
        }
    }
}
