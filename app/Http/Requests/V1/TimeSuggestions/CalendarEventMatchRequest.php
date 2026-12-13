<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\TimeSuggestions;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;

/**
 * @property Organization $organization Organization from model binding
 */
class CalendarEventMatchRequest extends BaseFormRequest
{
    public const int MAX_EVENTS = 250;

    /**
     * @return array<string, array<string>>
     */
    public function rules(): array
    {
        return [
            // Calendar events to find a project and task for
            'events' => ['required', 'array', 'max:'.self::MAX_EVENTS],
            // Your own identifier of the event, returned with its match
            'events.*.key' => ['required', 'string', 'max:255', 'distinct'],
            // Title of the event. Not needed with a signature.
            'events.*.title' => ['required_without:events.*.signature', 'nullable', 'string', 'max:5000'],
            // Match signature of the event as returned by the Google Calendar integration, instead of title and attendees
            'events.*.signature' => ['nullable', 'string', 'max:2048'],
            // Emails of the attendees. Your own email is ignored.
            'events.*.attendees' => ['nullable', 'array', 'max:100'],
            'events.*.attendees.*' => ['string', 'max:320'],
        ];
    }

    /**
     * @return list<array{key: string, title: string, attendees: list<string>, signature: string|null}>
     */
    public function getEvents(): array
    {
        $events = [];
        foreach ((array) $this->input('events', []) as $event) {
            $events[] = [
                'key' => (string) $event['key'],
                'title' => (string) ($event['title'] ?? ''),
                'attendees' => array_values(array_map('strval', (array) ($event['attendees'] ?? []))),
                'signature' => isset($event['signature']) && is_string($event['signature']) ? $event['signature'] : null,
            ];
        }

        return $events;
    }
}
