<?php
declare(strict_types=1);

namespace CloudPrint;

final class Languages
{
    public const NAMES = [
        'ru' => 'Русский', 'en' => 'English', 'pl' => 'Polski', 'de' => 'Deutsch',
        'es' => 'Español', 'fr' => 'Français', 'it' => 'Italiano', 'uk' => 'Українська',
        'lt' => 'Lietuvių', 'tr' => 'Türkçe', 'ar' => 'العربية', 'zh' => '简体中文',
        'ja' => '日本語', 'ko' => '한국어',
    ];

    public readonly string $preference;
    public readonly string $current;
    public readonly array $labels;

    public function __construct(mixed $preference, string $browser, string $admin)
    {
        $manual = $this->supported($preference);
        $this->preference = $manual ?? 'auto';
        $this->current = $manual ?? $this->browserLanguage($browser) ?? $this->supported($admin) ?? 'en';
        $this->labels = $this->messages($this->current);
    }

    public function supported(mixed $tag): ?string
    {
        if (!is_string($tag) || !preg_match('/^([a-z]{2})(?:[-_][a-z0-9]{1,8})*$/iD', trim($tag), $match)) {
            return null;
        }
        $code = strtolower($match[1]);
        return isset(self::NAMES[$code]) ? $code : null;
    }

    private function browserLanguage(string $accept): ?string
    {
        $best = null;
        $weight = 0;
        foreach (explode(',', $accept) as $entry) {
            if (!preg_match('/^\s*([^;\s]+)\s*(?:;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$/iD', $entry, $match)) {
                continue;
            }

            $code = $this->supported($match[1]);
            $quality = (float) ($match[2] ?? 1);
            if ($code !== null && $quality > $weight) {
                $best = $code;
                $weight = $quality;
            }
        }
        return $best;
    }

    public function packs(): array
    {
        $packs = [];
        foreach (glob(DIR_LANGUAGE . '*/sale/order.php') as $file) {
            $code = basename(dirname($file, 2));
            $language = $this->supported($code);
            $packs[$code] = $language ? self::NAMES[$language] . ' · ' . $code : $code;
        }
        return $packs;
    }

    public function paper(string $configured, string $store): string
    {
        $code = $configured ?: $store;
        return isset($this->packs()[$code]) ? $code : 'en-gb';
    }

    public function testLabel(string $code): string
    {
        return $this->messages($this->supported($code) ?? 'en')['testPage'];
    }

    private function messages(string $language): array
    {
        $json = file_get_contents(__DIR__ . '/languages/' . $language . '.json');
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
