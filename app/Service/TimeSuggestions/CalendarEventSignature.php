<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

/**
 * What the calendar matcher knows about an event: keyed hashes of its title words and of its attendees.
 * The text of the title and the attendee emails are never kept, only these hashes.
 */
final readonly class CalendarEventSignature
{
    /**
     * Words that say little about what a meeting is about.
     */
    private const array STOPWORDS = [
        'a', 'an', 'and', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with', 'x', 'vs', 're', 'fw', 'fwd',
    ];

    private const int MAX_TOKENS = 20;

    private const int MAX_ATTENDEES = 100;

    /**
     * @param  list<string>  $titleTokens  Sorted, unique hashes of the title words
     * @param  string  $attendeesHash  Hash of the attendees, empty when there are no other attendees
     */
    public function __construct(
        public array $titleTokens,
        public string $attendeesHash,
    ) {}

    /**
     * @param  array<int, string>  $attendees  Attendee emails
     * @param  string|null  $selfEmail  Email of the user, left out of the attendees
     */
    public static function fromEvent(string $title, array $attendees, ?string $selfEmail = null): self
    {
        return new self(self::titleTokens($title), self::attendeesHash($attendees, $selfEmail));
    }

    /**
     * Rebuild a signature that was serialized with toArray(), null if the data is not a valid signature.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_array($data['t'] ?? null) || ! is_string($data['a'] ?? null)) {
            return null;
        }
        if (preg_match('/^([0-9a-f]{64})?$/', $data['a']) !== 1) {
            return null;
        }
        $tokens = [];
        foreach ($data['t'] as $token) {
            if (is_string($token) && preg_match('/^[0-9a-f]{32}$/', $token) === 1) {
                $tokens[$token] = true;
            }
        }
        $tokens = array_keys($tokens);
        sort($tokens);

        return new self(array_slice($tokens, 0, self::MAX_TOKENS), $data['a']);
    }

    /**
     * @return array{t: list<string>, a: string}
     */
    public function toArray(): array
    {
        return ['t' => $this->titleTokens, 'a' => $this->attendeesHash];
    }

    /**
     * Opaque string form, safe to hand to the user's browser: it only holds hashes.
     */
    public function encode(): string
    {
        return rtrim(strtr(base64_encode(json_encode($this->toArray(), JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * Read a signature made with encode(), null if the string is not a valid signature.
     */
    public static function decode(string $encoded): ?self
    {
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        try {
            return self::fromArray(json_decode($json, true, 4, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Identifies the title: events whose titles only differ in numbers, dates, case or punctuation share it.
     */
    public function titleHash(): string
    {
        return hash('sha256', implode(' ', $this->titleTokens));
    }

    public function hasTitle(): bool
    {
        return count($this->titleTokens) > 0;
    }

    public function hasAttendees(): bool
    {
        return $this->attendeesHash !== '';
    }

    /**
     * Whether there is anything to match on.
     */
    public function isEmpty(): bool
    {
        return ! $this->hasTitle() && ! $this->hasAttendees();
    }

    /**
     * Share of title words the two titles have in common (Jaccard index), 0 to 1.
     *
     * @param  array<int, string>  $otherTokens
     */
    public function titleSimilarity(array $otherTokens): float
    {
        if (! $this->hasTitle() || count($otherTokens) === 0) {
            return 0.0;
        }
        $common = count(array_intersect($this->titleTokens, $otherTokens));
        // Both sides have at least one word, so the union is never empty
        $all = count(array_unique([...$this->titleTokens, ...$otherTokens]));

        return $common / $all;
    }

    /**
     * @return list<string>
     */
    private static function titleTokens(string $title): array
    {
        $normalized = mb_strtolower($title);
        // Everything that is not a letter or a digit separates words
        $words = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return [];
        }
        $tokens = [];
        foreach ($words as $word) {
            // Numbers are usually dates, sprint or issue numbers, which differ between occurrences
            if (preg_match('/^\p{N}+$/u', $word) === 1 || mb_strlen($word) < 2 || in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            $tokens[] = self::hash('title', $word, 32);
        }
        $tokens = array_values(array_unique($tokens));
        sort($tokens);

        return array_slice($tokens, 0, self::MAX_TOKENS);
    }

    /**
     * @param  array<int, string>  $attendees
     */
    private static function attendeesHash(array $attendees, ?string $selfEmail): string
    {
        $self = $selfEmail === null ? null : mb_strtolower(trim($selfEmail));
        $emails = [];
        foreach (array_slice($attendees, 0, self::MAX_ATTENDEES) as $attendee) {
            $email = mb_strtolower(trim($attendee));
            if ($email === '' || ! str_contains($email, '@') || $email === $self) {
                continue;
            }
            $emails[$email] = true;
        }
        if (count($emails) === 0) {
            return '';
        }
        $emails = array_keys($emails);
        sort($emails);

        return self::hash('attendees', implode("\n", $emails), 64);
    }

    private static function hash(string $purpose, string $value, int $length): string
    {
        $key = config('app.key');

        return substr(hash_hmac('sha256', 'a8-calendar-'.$purpose.':'.$value, is_string($key) && $key !== '' ? $key : 'solidtime'), 0, $length);
    }
}
