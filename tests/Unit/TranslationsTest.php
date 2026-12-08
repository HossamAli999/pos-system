<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;

/**
 * Keeps lang/ar in step with lang/en, so a new English key can't ship
 * without its Arabic translation (it would show up in English, or as the
 * raw key, on an Arabic screen).
 */
class TranslationsTest extends TestCase
{
    /** Locales that must carry every key lang/en has. */
    private const LOCALES = ['ar'];

    private function langPath(string $locale = ''): string
    {
        return dirname(__DIR__, 2).'/lang'.($locale !== '' ? '/'.$locale : '');
    }

    /** @return array<string, string> dotted key => string */
    private function load(string $locale, string $file): array
    {
        $path = $this->langPath($locale)."/$file.php";

        return file_exists($path) ? Arr::dot(require $path) : [];
    }

    private function enFiles(): array
    {
        return array_map(fn ($f) => basename($f, '.php'), glob($this->langPath('en').'/*.php'));
    }

    /** @return string[] sorted :placeholders in a string */
    private function placeholders($text): array
    {
        preg_match_all('/:([a-z_]+)/', (string) $text, $m);
        $found = array_unique($m[1]);
        sort($found);

        return $found;
    }

    public function test_every_english_key_is_translated()
    {
        $problems = [];
        foreach (self::LOCALES as $locale) {
            foreach ($this->enFiles() as $file) {
                $translated = $this->load($locale, $file);
                foreach ($this->load('en', $file) as $key => $english) {
                    if ($english === []) {
                        continue; // an empty group, e.g. validation 'attributes' => []
                    }
                    if (! array_key_exists($key, $translated)) {
                        $problems[] = "$locale/$file.php is missing '$key'";
                    } elseif (is_string($english) && $this->placeholders($english) !== $this->placeholders($translated[$key])) {
                        $problems[] = "$locale/$file.php '$key' has different :placeholders than en";
                    }
                }
            }
        }

        $this->assertSame([], $problems, count($problems).' translation problems; add them to lang/<locale>/');
    }

    public function test_keys_used_in_code_exist()
    {
        $root = dirname(__DIR__, 2);
        $files = array_flip($this->enFiles());
        $sources = [];
        foreach (['app', 'resources/views'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir"));
            foreach ($it as $f) {
                if (substr($f, -4) === '.php') {
                    $sources[] = (string) $f;
                }
            }
        }

        $cache = [];
        $missing = [];
        foreach ($sources as $path) {
            preg_match_all(
                "/(?:__|@lang|trans|trans_choice|Lang::get)\(\s*['\"]([a-z_0-9]+)\.([A-Za-z0-9_.\-]+)['\"](\s*\.)?/",
                file_get_contents($path), $m, PREG_SET_ORDER
            );
            foreach ($m as $match) {
                [, $file, $key] = $match;
                // a key built at runtime ('crm.status_' . $x) can't be checked statically
                if (! isset($files[$file]) || ! empty($match[3])) {
                    continue;
                }
                $cache[$file] ??= $this->load('en', $file);
                if (! array_key_exists($key, $cache[$file]) && ! Arr::has(require $this->langPath('en')."/$file.php", $key)) {
                    $missing["$file.$key"] = str_replace("$root/", '', $path);
                }
            }
        }

        $this->assertSame([], $missing, 'translation keys used in code but not defined in lang/en');
    }
}
