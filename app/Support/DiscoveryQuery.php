<?php

namespace App\Support;

use Illuminate\Support\Str;

final class DiscoveryQuery
{
    // Aliases expand a term, not the entire query: "cste teachers" must still match both.
    private const GROUPS = [
        ['teacher', 'teachers', 'faculty', 'people', 'শিক্ষক'],
        ['admission', 'admissions', 'apply', 'ভর্তি'],
        ['program', 'programs', 'programme', 'programmes', 'degree', 'degrees', 'প্রোগ্রাম'],
        ['notice', 'notices', 'বিজ্ঞপ্তি', 'নোটিশ'],
        ['news', 'খবর', 'সংবাদ'],
        ['event', 'events', 'অনুষ্ঠান'],
        ['research', 'গবেষণা'],
        ['scholarship', 'scholarships', 'বৃত্তি'],
        ['department', 'departments', 'বিভাগ'],
        ['bsc', 'bachelor', 'undergraduate'],
        ['msc', 'master', 'masters'],
        ['phd', 'doctoral', 'doctorate'],
        ['nstu', 'নোবিপ্রবি'],
        ['directory', 'directories'],
        ['contact', 'contacts', 'যোগাযোগ'],
        ['hall', 'halls', 'residence', 'আবাসিক'],
    ];

    public readonly string $phrase;

    public readonly array $terms;

    private array $words;

    private array $dictionary = [];

    public function __construct(string $query)
    {
        $text = preg_replace_callback('/\b(?:[bm]\.\s*sc|ph\.\s*d)\b/iu', fn ($m) => preg_replace('/[.\s]/', '', $m[0]), $query);
        $this->words = preg_split('/[^\pL\pM\pN]+/u', Str::lower($text), -1, PREG_SPLIT_NO_EMPTY);
        $this->phrase = implode(' ', $this->words);
        $words = array_diff(array_unique($this->words), ['a', 'an', 'of', 'the', 'in', 'at', 'and', 'for']);
        $terms = [];
        foreach (self::GROUPS as $group) {
            foreach ($group as $term) {
                $this->dictionary[$term] = $group;
            }
        }
        foreach ($words as $word) {
            $terms[$word] = $this->dictionary[$word] ?? [$word];
        }
        $this->terms = $terms;
    }

    public function learn(string $label): void
    {
        foreach (preg_split('/[^a-z]+/', strtolower($label)) as $word) {
            if (strlen($word) >= 4 && strlen($word) <= 32 && count($this->dictionary) < 2000) {
                $this->dictionary[$word] ??= [$word];
            }
        }
    }

    public function correction(): ?string
    {
        $words = $this->words;
        foreach ($words as &$word) {
            if (! preg_match('/^[a-z]{4,32}$/', $word) || isset($this->dictionary[$word])) {
                continue;
            }
            $best = strlen($word) >= 8 ? 3 : 2;
            $choice = $word;
            foreach ($this->dictionary as $candidate => $_) {
                if (abs(strlen($candidate) - strlen($word)) >= $best) {
                    continue;
                }
                $distance = levenshtein($word, $candidate);
                if ($distance < $best) {
                    $best = $distance;
                    $choice = $candidate;
                }
            }
            $word = $choice;
        }
        $replacement = implode(' ', $words);

        return $replacement !== $this->phrase ? $replacement : null;
    }
}
