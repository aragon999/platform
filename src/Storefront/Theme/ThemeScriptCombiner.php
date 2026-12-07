<?php declare(strict_types=1);

namespace Shopware\Storefront\Theme;

use Shopware\Core\Framework\Log\Package;

/**
 * Combines the entry scripts of extensions into one file, so the Storefront loads one script instead of one per extension.
 *
 * Only scripts wrapped completely in a function expression, like the Webpack builds of extensions, are combined,
 * as their variables do not leak into the global scope and can not clash with each other.
 * Every other script is kept as a separate file at its position, so the execution order of all scripts stays the same.
 *
 * @internal
 */
#[Package('discovery')]
class ThemeScriptCombiner
{
    /**
     * Asset names of extensions never contain an underscore, so the directory can not clash with the scripts of an extension.
     * The combined files have to be in a directory at the same depth as the extension scripts,
     * as Webpack resolves the path of lazy loaded chunks relative to the currently executed script.
     */
    final public const COMBINED_SCRIPT_DIRECTORY = 'js/combined_scripts/';

    private const CORE_SCRIPT_DIRECTORY = 'js/storefront/';

    private const FUNCTION_START_PATTERN = '/^\s*(?:\/\*.*?\*\/\s*)*\((?:\(\)\s*=>\s*|function\s*\(\)\s*)\{/s';

    private const FUNCTION_END_PATTERN = '/\}\s*(?:\)\s*\(\s*\)|\(\s*\)\s*\))\s*;?\s*$/D';

    private const SOURCE_MAP_PATTERN = '/\s*\/\/[#@] sourceMappingURL=\S*\s*$/D';

    /**
     * Errors are reported without stopping the execution of the following scripts, like with separate script files.
     */
    private const ERROR_HANDLER = 'catch(e){if(typeof reportError==="function"){reportError(e)}else{setTimeout(function(){throw e})}}';

    /**
     * @param list<string> $scriptFiles theme script paths in loading order, e.g. `js/swag-paypal/swag-paypal.js`
     * @param \Closure(string): ?string $readScript returns the content of a theme script path, or null if it is not readable
     *
     * @return array{scriptFiles: list<string>, combinedScripts: array<string, string>} the script paths to load
     *                                                                                  and the content of the combined scripts by their path
     */
    public function combine(array $scriptFiles, \Closure $readScript): array
    {
        $groups = [];
        $combinableScripts = [];

        foreach ($scriptFiles as $scriptFile) {
            $script = $this->getCombinableScript($scriptFile, $readScript);

            if ($script !== null) {
                $combinableScripts[$scriptFile] = $script;

                continue;
            }

            if ($combinableScripts !== []) {
                $groups[] = $combinableScripts;
                $combinableScripts = [];
            }

            $groups[] = $scriptFile;
        }

        if ($combinableScripts !== []) {
            $groups[] = $combinableScripts;
        }

        $result = ['scriptFiles' => [], 'combinedScripts' => []];

        foreach ($groups as $group) {
            if (\is_string($group)) {
                $result['scriptFiles'][] = $group;

                continue;
            }

            if (\count($group) === 1) {
                $result['scriptFiles'][] = (string) array_key_first($group);

                continue;
            }

            $combinedScriptFile = self::COMBINED_SCRIPT_DIRECTORY . 'scripts-' . (\count($result['combinedScripts']) + 1) . '.js';

            $result['scriptFiles'][] = $combinedScriptFile;
            $result['combinedScripts'][$combinedScriptFile] = $this->buildCombinedScript($group);
        }

        return $result;
    }

    public static function isCombinedScriptFile(string $scriptFile): bool
    {
        return str_starts_with($scriptFile, self::COMBINED_SCRIPT_DIRECTORY);
    }

    /**
     * @param \Closure(string): ?string $readScript
     */
    private function getCombinableScript(string $scriptFile, \Closure $readScript): ?string
    {
        // The Storefront script is large and does not benefit from being combined with the small extension scripts
        if (str_starts_with($scriptFile, self::CORE_SCRIPT_DIRECTORY)) {
            return null;
        }

        $script = $readScript($scriptFile);

        if ($script === null) {
            return null;
        }

        // The source maps only fit the separate script files
        $script = rtrim((string) preg_replace(self::SOURCE_MAP_PATTERN, '', $script));

        // Extensions without own scripts, like most themes, build an empty script
        if ($script === '') {
            return $script;
        }

        if (!preg_match(self::FUNCTION_START_PATTERN, $script)) {
            return null;
        }

        // Only the end of the script is checked, to not run the pattern over the whole script
        if (!preg_match(self::FUNCTION_END_PATTERN, substr($script, -32))) {
            return null;
        }

        return $script;
    }

    /**
     * @param array<string, string> $scripts
     */
    private function buildCombinedScript(array $scripts): string
    {
        $combinedScript = '';

        foreach ($scripts as $scriptFile => $script) {
            if ($script === '') {
                continue;
            }

            $combinedScript .= '/* ' . str_replace('*/', '*\/', $scriptFile) . ' */' . \PHP_EOL
                . 'try{' . \PHP_EOL
                . $script . \PHP_EOL
                . '}' . self::ERROR_HANDLER . \PHP_EOL;
        }

        return $combinedScript;
    }
}
