<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Theme\ThemeScriptCombiner;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeScriptCombiner::class)]
class ThemeScriptCombinerTest extends TestCase
{
    private ThemeScriptCombiner $combiner;

    protected function setUp(): void
    {
        $this->combiner = new ThemeScriptCombiner();
    }

    public function testCombinesExtensionScriptsInLoadingOrder(): void
    {
        $result = $this->combiner->combine(
            ['js/storefront/storefront.js', 'js/first-plugin/first-plugin.js', 'js/second-plugin/second-plugin.js'],
            $this->createScriptReader([
                'js/storefront/storefront.js' => '(()=>{window.core=1})();',
                'js/first-plugin/first-plugin.js' => "(()=>{window.first=1})();\n//# sourceMappingURL=first-plugin.js.map\n",
                'js/second-plugin/second-plugin.js' => '/*! For license information please see second-plugin.js.LICENSE.txt */' . "\n" . '(()=>{"use strict";window.second=2})();',
            ])
        );

        static::assertSame(['js/storefront/storefront.js', 'js/combined_scripts/scripts-1.js'], $result['scriptFiles']);
        static::assertSame(
            [
                'js/combined_scripts/scripts-1.js' => <<<'JS'
                    /* js/first-plugin/first-plugin.js */
                    try{
                    (()=>{window.first=1})();
                    }catch(e){if(typeof reportError==="function"){reportError(e)}else{setTimeout(function(){throw e})}}
                    /* js/second-plugin/second-plugin.js */
                    try{
                    /*! For license information please see second-plugin.js.LICENSE.txt */
                    (()=>{"use strict";window.second=2})();
                    }catch(e){if(typeof reportError==="function"){reportError(e)}else{setTimeout(function(){throw e})}}

                    JS,
            ],
            $result['combinedScripts']
        );
    }

    public function testKeepsScriptsWhichAreNotWrappedInAFunctionAtTheirPosition(): void
    {
        $result = $this->combiner->combine(
            [
                'js/first-plugin/first-plugin.js',
                'js/second-plugin/second-plugin.js',
                'js/global-plugin/global-plugin.js',
                'js/third-plugin/third-plugin.js',
                'js/fourth-plugin/fourth-plugin.js',
            ],
            $this->createScriptReader([
                'js/first-plugin/first-plugin.js' => '(()=>{window.first=1})();',
                'js/second-plugin/second-plugin.js' => '(()=>{window.second=2})();',
                'js/global-plugin/global-plugin.js' => 'const globalPlugin = 3;',
                'js/third-plugin/third-plugin.js' => '(()=>{window.third=3})();',
                'js/fourth-plugin/fourth-plugin.js' => '(()=>{window.fourth=4})();',
            ])
        );

        static::assertSame(
            ['js/combined_scripts/scripts-1.js', 'js/global-plugin/global-plugin.js', 'js/combined_scripts/scripts-2.js'],
            $result['scriptFiles']
        );
        static::assertStringContainsString('window.first=1', $result['combinedScripts']['js/combined_scripts/scripts-1.js']);
        static::assertStringContainsString('window.second=2', $result['combinedScripts']['js/combined_scripts/scripts-1.js']);
        static::assertStringContainsString('window.third=3', $result['combinedScripts']['js/combined_scripts/scripts-2.js']);
        static::assertStringContainsString('window.fourth=4', $result['combinedScripts']['js/combined_scripts/scripts-2.js']);
    }

    public function testKeepsASingleCombinableScriptAsItIs(): void
    {
        $result = $this->combiner->combine(
            ['js/storefront/storefront.js', 'js/first-plugin/first-plugin.js'],
            $this->createScriptReader([
                'js/storefront/storefront.js' => '(()=>{window.core=1})();',
                'js/first-plugin/first-plugin.js' => '(()=>{window.first=1})();',
            ])
        );

        static::assertSame(['js/storefront/storefront.js', 'js/first-plugin/first-plugin.js'], $result['scriptFiles']);
        static::assertSame([], $result['combinedScripts']);
    }

    public function testKeepsUnreadableScriptsSeparate(): void
    {
        $result = $this->combiner->combine(
            ['js/first-plugin/first-plugin.js', 'js/missing-plugin/missing-plugin.js', 'js/second-plugin/second-plugin.js'],
            $this->createScriptReader([
                'js/first-plugin/first-plugin.js' => '(()=>{window.first=1})();',
                'js/second-plugin/second-plugin.js' => '(()=>{window.second=2})();',
            ])
        );

        static::assertSame(
            ['js/first-plugin/first-plugin.js', 'js/missing-plugin/missing-plugin.js', 'js/second-plugin/second-plugin.js'],
            $result['scriptFiles']
        );
        static::assertSame([], $result['combinedScripts']);
    }

    public function testCombinesEmptyScriptsWithoutLoadingThem(): void
    {
        $result = $this->combiner->combine(
            ['js/first-plugin/first-plugin.js', 'js/my-theme/my-theme.js', 'js/second-plugin/second-plugin.js'],
            $this->createScriptReader([
                'js/first-plugin/first-plugin.js' => '(()=>{window.first=1})();',
                'js/my-theme/my-theme.js' => "\n",
                'js/second-plugin/second-plugin.js' => '(()=>{window.second=2})();',
            ])
        );

        static::assertSame(['js/combined_scripts/scripts-1.js'], $result['scriptFiles']);
        static::assertStringNotContainsString('js/my-theme/my-theme.js', $result['combinedScripts']['js/combined_scripts/scripts-1.js']);
    }

    #[DataProvider('scriptProvider')]
    public function testCombinesOnlyScriptsWrappedInAFunction(string $script, bool $combinable): void
    {
        $result = $this->combiner->combine(
            ['js/first-plugin/first-plugin.js', 'js/second-plugin/second-plugin.js'],
            $this->createScriptReader([
                'js/first-plugin/first-plugin.js' => '(()=>{window.first=1})();',
                'js/second-plugin/second-plugin.js' => $script,
            ])
        );

        static::assertSame($combinable, $result['combinedScripts'] !== []);
    }

    public static function scriptProvider(): \Generator
    {
        yield 'minified arrow function of a Webpack production build' => ['(()=>{"use strict";window.second=2})();', true];
        yield 'formatted arrow function of a Webpack development build' => ["(() => { // webpackBootstrap\n    window.second = 2;\n})()\n;\n", true];
        yield 'function expression of a Webpack build for ES5' => ['(function(){"use strict";window.second=2})();', true];
        yield 'function expression called inside the parentheses' => ['(function () { window.second = 2; }());', true];
        yield 'function with license comments in front' => ["/*! license */\n/* more */\n(()=>{window.second=2})();", true];
        yield 'global variable declaration' => ['var second = 2;', false];
        yield 'global code after the function' => ['(()=>{window.second=2})();let second=2;', false];
        yield 'global code in front of the function' => ['let second=2;(()=>{window.second=2})();', false];
        yield 'function called with arguments' => ['(function(w){w.second=2})(window);', false];
    }

    public function testDetectsCombinedScriptFiles(): void
    {
        static::assertTrue(ThemeScriptCombiner::isCombinedScriptFile('js/combined_scripts/scripts-1.js'));
        static::assertFalse(ThemeScriptCombiner::isCombinedScriptFile('js/combined-scripts/combined-scripts.js'));
    }

    /**
     * @param array<string, string> $scripts
     *
     * @return \Closure(string): ?string
     */
    private function createScriptReader(array $scripts): \Closure
    {
        return static fn (string $scriptFile): ?string => $scripts[$scriptFile] ?? null;
    }
}
