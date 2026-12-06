<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Icons;
use App\Services\Translator;
use PHPUnit\Framework\TestCase;

final class IconsTest extends TestCase
{
    public function testEveryIconHasANameInEveryLanguage(): void
    {
        $t = new Translator(__DIR__ . '/../../lang', 'en');
        foreach (['en', 'es'] as $locale) {
            $t->use($locale);
            foreach (array_keys(Icons::PATHS) as $key) {
                // A missing text comes back as its key
                $this->assertNotSame("icons.$key", $t->t("icons.$key"), $locale);
            }
        }
        // The column holds the key: VARCHAR(20)
        $this->assertLessThanOrEqual(20, max(array_map('strlen', array_keys(Icons::PATHS))));
    }

    public function testMarkupIsDecorativeAndOnlyForKnownIcons(): void
    {
        $html = Icons::html('house', 'small');
        $this->assertStringStartsWith('<span class="icon small" aria-hidden="true"><svg viewBox="0 0 24 24"', $html);
        $this->assertStringContainsString('d="' . Icons::PATHS['house'] . '"', $html);
        $this->assertSame('', Icons::html(null));
        $this->assertSame('', Icons::html('"><script>'));
    }
}
