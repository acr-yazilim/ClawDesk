<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Gemini Pro yasağı (25.10.2026, Aydın: "Gemini Pro modelini nerede kullanıyoruz, onu kullanmayalım").
 * Google faturasında son 30 günde Pro metin modelleri 604 TL tuttu; çıktının çoğu düşünme token'ıydı.
 * Log analizi modeli tek yerden seçilir: config/services.php → gemini.izleme_modeli.
 * Adında image ya da tts geçen Pro görsel ve ses modelleri ayrı karardır; bu bekçinin dışındadır.
 */
class GeminiProYasagiTest extends TestCase
{
    private const PRO_METIN_DESENI = '/gemini-(?:pro-latest|\d+(?:\.\d+)?-pro(?:-preview)?)(?![-\w]*(?:image|tts))/i';

    public function test_kodda_pro_metin_modeli_yok(): void
    {
        $kok = dirname(__DIR__, 2);
        $bulunan = [];

        foreach (['app', 'config', 'routes'] as $klasor) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator("{$kok}/{$klasor}", \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $dosya) {
                if (!$dosya->isFile() || !str_ends_with($dosya->getFilename(), '.php')) {
                    continue;
                }

                foreach (file($dosya->getPathname()) as $no => $satir) {
                    if (preg_match(self::PRO_METIN_DESENI, $satir)) {
                        $bulunan[] = substr($dosya->getPathname(), strlen($kok) + 1) . ':' . ($no + 1);
                    }
                }
            }
        }

        $this->assertSame([], $bulunan, "Pro metin modeli kodda. config('services.gemini.izleme_modeli') kullanın:\n" . implode("\n", $bulunan));
    }

    public function test_desen_pro_metin_modelini_yakalar_gorsel_ve_sesi_ayirir(): void
    {
        foreach (['gemini-3.1-pro-preview', 'gemini-pro-latest', 'gemini-2.5-pro'] as $ad) {
            $this->assertMatchesRegularExpression(self::PRO_METIN_DESENI, $ad, $ad);
        }

        foreach (['gemini-3-pro-image-preview', 'gemini-2.5-pro-preview-tts', 'gemini-flash-lite-latest'] as $ad) {
            $this->assertDoesNotMatchRegularExpression(self::PRO_METIN_DESENI, $ad, $ad);
        }
    }
}
