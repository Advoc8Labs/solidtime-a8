<?php

declare(strict_types=1);

namespace App\Service\GoogleCalendar;

use App\Models\GoogleCalendarConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class GoogleCalendarService
{
    public const SCOPES = 'https://www.googleapis.com/auth/calendar.events.readonly https://www.googleapis.com/auth/calendar.calendarlist.readonly';

    /** @param array<string, string> $parameters
     * @return array<string, mixed>
     */
    public function token(array $parameters): array
    {
        try {
            $response = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', $parameters + [
                'client_id' => config('services.google_calendar.client_id'),
                'client_secret' => config('services.google_calendar.client_secret'),
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['calendar' => 'Google is unavailable. Please try again.']);
        }
        // Do not throw HTTP client exceptions: their bodies can contain tokens.
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw ValidationException::withMessages(['calendar' => 'Please reconnect Google Calendar.']);
        }

        return $response->json();
    }

    /** @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function get(string $userId, string $path, array $query = []): array
    {
        $token = DB::transaction(function () use ($userId): string {
            $connection = GoogleCalendarConnection::query()->whereKey($userId)->lockForUpdate()->first();
            if ($connection === null) {
                throw ValidationException::withMessages(['calendar' => 'Connect Google Calendar first.']);
            }
            if ($connection->expires_at->lte(now()->addMinute())) {
                $tokens = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $connection->refresh_token]);
                $connection->access_token = $tokens['access_token'];
                $connection->expires_at = now()->addSeconds((int) ($tokens['expires_in'] ?? 3600));
                if (isset($tokens['refresh_token'])) {
                    $connection->refresh_token = $tokens['refresh_token'];
                }
                $connection->save();
            }

            return $connection->access_token;
        });
        try {
            $response = Http::withToken($token)->timeout(20)->get('https://www.googleapis.com/calendar/v3/'.$path, $query);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['calendar' => 'Google is unavailable. Please try again.']);
        }
        if ($response->status() === 401) {
            GoogleCalendarConnection::query()->whereKey($userId)->update(['expires_at' => now()->subMinute()]);
        }
        if (! $response->successful()) {
            throw ValidationException::withMessages(['calendar' => 'Could not load Google Calendar. Try again or reconnect your account.']);
        }

        return $response->json();
    }

    /** @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    public function items(string $userId, string $path, array $query = []): array
    {
        $items = [];
        for ($page = 0; $page < 20; $page++) {
            $data = $this->get($userId, $path, $query);
            foreach ($data['items'] ?? [] as $item) {
                if (! is_array($item)) {
                    throw ValidationException::withMessages(['calendar' => 'Google returned an invalid calendar response.']);
                }
                $record = [];
                foreach ($item as $key => $value) {
                    if (is_string($key)) {
                        $record[$key] = $value;
                    }
                }
                $items[] = $record;
            }
            if (empty($data['nextPageToken'])) {
                return $items;
            }
            $query['pageToken'] = $data['nextPageToken'];
        }
        throw ValidationException::withMessages(['calendar' => 'Too many events. Choose a shorter date range.']);
    }
}
