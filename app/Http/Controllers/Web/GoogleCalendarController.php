<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\V1\TimeEntryController;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\TimeEntry\TimeEntryStoreRequest;
use App\Models\GoogleCalendarConnection;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\GoogleCalendar\GoogleCalendarService;
use App\Service\TimeSuggestions\CalendarEventMatcher;
use App\Service\TimeSuggestions\CalendarEventSignature;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GoogleCalendarController extends Controller
{
    public function status(): JsonResponse
    {
        return response()->json(['connected' => GoogleCalendarConnection::query()->whereKey($this->user()->id)->exists()]);
    }

    public function connect(Request $request): RedirectResponse
    {
        abort_unless(config('services.google_calendar.client_id') && config('services.google_calendar.client_secret'), 503, 'Google Calendar has not been configured yet.');
        $state = Str::random(64);
        $verifier = Str::random(96);
        $request->session()->put('google_calendar_oauth', [
            'state' => $state, 'verifier' => $verifier, 'user_id' => $this->user()->id, 'expires' => now()->getTimestamp() + 600,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_calendar.client_id'),
            'redirect_uri' => route('google-calendar.callback'),
            'response_type' => 'code', 'scope' => GoogleCalendarService::SCOPES,
            'access_type' => 'offline', 'prompt' => 'consent select_account', 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]));
    }

    public function callback(Request $request, GoogleCalendarService $google): RedirectResponse
    {
        $pending = $request->session()->pull('google_calendar_oauth');
        if (! is_array($pending) || ! is_string($request->query('state')) ||
            ! hash_equals($pending['state'], $request->query('state')) ||
            $pending['user_id'] !== $this->user()->id || $pending['expires'] < now()->getTimestamp()) {
            return redirect('/calendar?google_calendar=failed');
        }
        if ($request->has('error') || ! is_string($request->query('code'))) {
            return redirect('/calendar?google_calendar=cancelled');
        }
        try {
            $tokens = $google->token([
                'grant_type' => 'authorization_code', 'code' => $request->query('code'),
                'redirect_uri' => route('google-calendar.callback'), 'code_verifier' => $pending['verifier'],
            ]);
            $granted = explode(' ', $tokens['scope'] ?? '');
            if (! empty(array_diff(explode(' ', GoogleCalendarService::SCOPES), $granted)) || empty($tokens['refresh_token'])) {
                return redirect('/calendar?google_calendar=failed');
            }
            GoogleCalendarConnection::query()->updateOrCreate(['user_id' => $this->user()->id], [
                'access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token'],
                'expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
            ]);
        } catch (ValidationException) {
            return redirect('/calendar?google_calendar=failed');
        }

        return redirect('/calendar?google_calendar=connected');
    }

    public function disconnect(Request $request): JsonResponse
    {
        // Remove credentials locally. Google grants can also be revoked in Google Account settings.
        GoogleCalendarConnection::query()->whereKey($this->user()->id)->delete();
        $request->session()->forget('google_calendar_oauth');

        return response()->json(['connected' => false]);
    }

    public function calendars(GoogleCalendarService $google): JsonResponse
    {
        $items = $google->items($this->user()->id, 'users/me/calendarList', ['maxResults' => 250]);

        return response()->json(['calendars' => array_values(array_map(fn (array $item): array => [
            'id' => $item['id'], 'name' => $item['summary'] ?? 'Calendar', 'primary' => $item['primary'] ?? false,
        ], array_filter($items, fn (array $item): bool => in_array($item['accessRole'] ?? '', ['owner', 'writer', 'reader'], true))))]);
    }

    public function events(Request $request, GoogleCalendarService $google): JsonResponse
    {
        $data = $request->validate([
            'calendar_id' => ['required', 'string', 'max:1024'],
            'start' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'end' => ['required', 'date_format:Y-m-d\TH:i:s\Z', 'after:start'],
        ]);
        if (Carbon::parse($data['start'])->diffInDays(Carbon::parse($data['end'])) > 32) {
            throw ValidationException::withMessages(['end' => 'Choose a range of at most 32 days.']);
        }
        $userId = $this->user()->id;
        $items = $google->items($userId, 'calendars/'.rawurlencode($data['calendar_id']).'/events', [
            'timeMin' => $data['start'], 'timeMax' => $data['end'], 'singleEvents' => 'true',
            'orderBy' => 'startTime', 'maxResults' => 250, 'showDeleted' => 'false',
            'fields' => 'nextPageToken,items(id,iCalUID,summary,status,start,end,originalStartTime,attendees(self,responseStatus,email,resource))',
        ]);
        $events = [];
        foreach ($items as $item) {
            if (($item['status'] ?? '') === 'cancelled' || empty($item['start']['dateTime']) || empty($item['end']['dateTime'])) {
                continue;
            }
            $attendees = [];
            foreach ($item['attendees'] ?? [] as $attendee) {
                if (($attendee['self'] ?? false) && ($attendee['responseStatus'] ?? '') === 'declined') {
                    continue 2;
                }
                // Other people only: not the user, and not rooms or other resources
                if (! ($attendee['self'] ?? false) && ! ($attendee['resource'] ?? false) && is_string($attendee['email'] ?? null)) {
                    $attendees[] = mb_strtolower($attendee['email']);
                }
            }
            $attendees = array_slice(array_values(array_unique($attendees)), 0, 100);
            $start = Carbon::parse($item['start']['dateTime'])->utc();
            $end = Carbon::parse($item['end']['dateTime'])->utc();
            if ($end->lte($start)) {
                continue;
            }
            // The UID is shared by copies on different calendars. Recurring instances stay distinct.
            $key = hash('sha256', ($item['iCalUID'] ?? $data['calendar_id'].'/'.$item['id']).'|'.(isset($item['originalStartTime']['dateTime']) ? Carbon::parse($item['originalStartTime']['dateTime'])->utc()->toIso8601String() : 'single'));
            $title = Str::limit($item['summary'] ?? '(Untitled event)', 5000, '');
            // A8 time suggestions: what the import teaches the calendar matcher (hashes only, see CalendarEventSignature)
            $signature = CalendarEventSignature::fromEvent($item['summary'] ?? '', $attendees, $this->user()->email);
            $events[] = [
                'key' => $key, 'title' => $title,
                'start' => $start->format('Y-m-d\TH:i:s\Z'), 'end' => $end->format('Y-m-d\TH:i:s\Z'),
                // Hashes of the title words and attendees, to find a matching project (time suggestions).
                // Attendee emails never leave the server.
                'match_signature' => $signature->encode(),
                'token' => Crypt::encryptString(json_encode(['user_id' => $userId, 'key' => $key, 'expires' => now()->getTimestamp() + 3600, 'sig' => $signature->toArray()], JSON_THROW_ON_ERROR)),
            ];
        }
        $imported = DB::table('google_calendar_imports')->where('user_id', $userId)->whereIn('event_key', array_column($events, 'key'))->pluck('event_key')->all();
        foreach ($events as &$event) {
            $event['imported'] = in_array($event['key'], $imported, true);
        }

        return response()->json(['events' => $events]);
    }

    public function import(Organization $organization, TimeEntryStoreRequest $request, TimeEntryController $entries, CalendarEventMatcher $matcher): JsonResponse
    {
        $data = $request->validate(['event_token' => ['required', 'string', 'max:4096'], 'end' => ['required']]);
        try {
            $event = json_decode(Crypt::decryptString($data['event_token']), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(422, 'Invalid calendar event. Refresh your calendar.');
        }
        abort_unless(is_array($event) && ($event['user_id'] ?? null) === $this->user()->id && ($event['expires'] ?? 0) > now()->getTimestamp() && is_string($event['key'] ?? null), 403);
        abort_unless($request->input('member_id') === $this->member($organization)->id, 403);

        return DB::transaction(function () use ($event, $organization, $request, $entries, $matcher): JsonResponse {
            // Serialize imports for this user, including across organizations and browser tabs.
            User::query()->whereKey($this->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless(GoogleCalendarConnection::query()->whereKey($this->user()->id)->exists(), 409, 'Reconnect Google Calendar before importing.');
            if (DB::table('google_calendar_imports')->where('user_id', $this->user()->id)->where('event_key', $event['key'])->exists()) {
                abort(409, 'This meeting has already been logged.');
            }
            $resource = $entries->store($organization, $request);
            /** @var TimeEntry $entry */
            $entry = $resource->resource;
            DB::table('google_calendar_imports')->insert([
                'user_id' => $this->user()->id, 'event_key' => $event['key'], 'time_entry_id' => $entry->id,
            ]);
            // A8 time suggestions: preselect this project and task for similar events next time
            $signature = CalendarEventSignature::fromArray($event['sig'] ?? null);
            if ($signature !== null && $entry->project !== null) {
                $matcher->remember($this->member($organization), $signature, $entry->project, $entry->task);
            }

            return response()->json(['id' => $entry->id], 201);
        });
    }
}
