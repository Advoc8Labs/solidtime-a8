<?php

declare(strict_types=1);

namespace Tests\Unit\Service\TimeSuggestions;

use App\Service\TimeSuggestions\CalendarEventSignature;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(CalendarEventSignature::class)]
class CalendarEventSignatureTest extends TestCase
{
    public function test_titles_that_only_differ_in_case_punctuation_numbers_and_filler_words_are_the_same(): void
    {
        $a = CalendarEventSignature::fromEvent('Acme – Weekly Sync #41 (16.12.)', []);
        $b = CalendarEventSignature::fromEvent('acme weekly sync with the team', []);
        $c = CalendarEventSignature::fromEvent('ACME: weekly sync', []);

        $this->assertSame($a->titleHash(), $c->titleHash());
        $this->assertSame(1.0, $a->titleSimilarity($c->titleTokens));
        $this->assertSame(0.75, $a->titleSimilarity($b->titleTokens));
    }

    public function test_unrelated_titles_are_not_similar(): void
    {
        $a = CalendarEventSignature::fromEvent('Acme weekly sync', []);
        $b = CalendarEventSignature::fromEvent('Globex weekly sync review', []);

        $this->assertLessThan(0.5, CalendarEventSignature::fromEvent('Dentist', [])->titleSimilarity($a->titleTokens));
        $this->assertSame(0.4, $a->titleSimilarity($b->titleTokens));
        $this->assertSame(0.0, CalendarEventSignature::fromEvent('1:1', [])->titleSimilarity($a->titleTokens));
    }

    public function test_attendees_ignore_order_case_duplicates_and_the_user(): void
    {
        $a = CalendarEventSignature::fromEvent('x', ['Jane@Client.test', 'joe@client.test', 'me@advoc8.test'], 'ME@advoc8.test');
        $b = CalendarEventSignature::fromEvent('y', ['joe@client.test', 'jane@client.test', 'jane@client.test']);

        $this->assertSame($a->attendeesHash, $b->attendeesHash);
        $this->assertSame('', CalendarEventSignature::fromEvent('x', ['me@advoc8.test', 'not-an-email'], 'me@advoc8.test')->attendeesHash);
    }

    public function test_only_hashes_are_kept_and_the_encoded_form_round_trips(): void
    {
        $signature = CalendarEventSignature::fromEvent('Secret codename review', ['vip@client.test']);
        $encoded = $signature->encode();

        $this->assertStringNotContainsStringIgnoringCase('codename', (string) base64_decode(strtr($encoded, '-_', '+/'), true));
        $this->assertStringNotContainsStringIgnoringCase('vip@', (string) base64_decode(strtr($encoded, '-_', '+/'), true));
        $this->assertSame($signature->toArray(), CalendarEventSignature::decode($encoded)?->toArray());
        $this->assertNull(CalendarEventSignature::decode('garbage!'));
        $this->assertNull(CalendarEventSignature::fromArray(['t' => ['<script>'], 'a' => 'not-a-hash']));
    }

    public function test_an_event_without_words_or_attendees_is_empty(): void
    {
        $this->assertTrue(CalendarEventSignature::fromEvent('#1 - 2', [])->isEmpty());
        $this->assertFalse(CalendarEventSignature::fromEvent('#1 - 2', ['a@b.test'])->isEmpty());
    }
}
