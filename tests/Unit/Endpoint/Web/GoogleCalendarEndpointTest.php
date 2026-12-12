<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Web;

use App\Enums\Role;
use App\Http\Controllers\Web\GoogleCalendarController;
use App\Models\CalendarEventMapping;
use App\Models\GoogleCalendarConnection;
use App\Models\Project;
use App\Models\User;
use App\Service\GoogleCalendar\GoogleCalendarService;
use App\Service\TimeSuggestions\CalendarEventSignature;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use STS\FilamentImpersonate\ImpersonateManager;

#[CoversClass(GoogleCalendarController::class)]
#[CoversClass(GoogleCalendarService::class)]
class GoogleCalendarEndpointTest extends EndpointTestAbstract
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_calendar.enabled' => true, 'services.google_calendar.client_id' => 'test-client', 'services.google_calendar.client_secret' => 'test-secret']);
        Http::preventStrayRequests();
    }

    private function connection(User $user): GoogleCalendarConnection
    {
        return GoogleCalendarConnection::query()->create([
            'user_id' => $user->id, 'access_token' => 'private-access-token',
            'refresh_token' => 'private-refresh-token', 'expires_at' => now()->addHour(),
        ]);
    }

    private function eventsUrl(): string
    {
        return '/integrations/google-calendar/events?'.http_build_query([
            'calendar_id' => 'primary', 'start' => '2026-12-01T00:00:00Z', 'end' => '2026-12-08T00:00:00Z',
        ]);
    }

    public function test_credentials_are_encrypted_and_never_serialized(): void
    {
        $user = User::factory()->create();
        $connection = $this->connection($user);
        $raw = DB::table('google_calendar_connections')->where('user_id', $user->id)->first();
        $this->assertNotSame('private-access-token', $raw->access_token);
        $this->assertNotSame('private-refresh-token', $raw->refresh_token);
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
        $this->assertSame('private-access-token', $connection->fresh()->access_token);
    }

    public function test_calendar_access_requires_authentication_and_can_be_disabled(): void
    {
        $this->getJson('/integrations/google-calendar/status')->assertUnauthorized();
        $user = User::factory()->create();
        config(['services.google_calendar.enabled' => false]);
        $this->actingAs($user)->getJson('/integrations/google-calendar/status')->assertNotFound();
    }

    public function test_managers_cannot_read_another_users_connection_or_events(): void
    {
        $team = $this->createUserWithRole(Role::Employee);
        $this->connection($team->user);
        $this->actingAs($team->owner)->getJson('/integrations/google-calendar/status?user_id='.$team->user->id)
            ->assertExactJson(['connected' => false]);
        $this->getJson($this->eventsUrl().'&user_id='.$team->user->id)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_calendar_access_is_blocked_during_impersonation(): void
    {
        $this->mock(ImpersonateManager::class)->shouldReceive('isImpersonating')->andReturn(true);
        $this->actingAs(User::factory()->create())->getJson('/integrations/google-calendar/status')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_oauth_rejects_missing_wrong_expired_and_replayed_state(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/integrations/google-calendar/callback?code=secret&state=wrong')->assertRedirect('/calendar?google_calendar=failed');
        $this->get('/integrations/google-calendar/connect')->assertRedirect();
        $pending = session('google_calendar_oauth');
        $this->assertSame($user->id, $pending['user_id']);
        $this->get('/integrations/google-calendar/callback?code=secret&state=wrong')->assertRedirect('/calendar?google_calendar=failed');
        $this->get('/integrations/google-calendar/callback?code=secret&state='.$pending['state'])->assertRedirect('/calendar?google_calendar=failed');
        $this->withSession(['google_calendar_oauth' => $pending]);
        $this->travel(11)->minutes();
        $this->get('/integrations/google-calendar/callback?code=secret&state='.$pending['state'])->assertRedirect('/calendar?google_calendar=failed');
        Http::assertNothingSent();
    }

    public function test_oauth_connects_with_pkce_and_requires_both_scopes(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->get('/integrations/google-calendar/connect');
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $pending = session('google_calendar_oauth');
        Http::fake(['oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 3600, 'scope' => GoogleCalendarService::SCOPES,
        ])]);
        $this->get('/integrations/google-calendar/callback?code=code&state='.$pending['state'])->assertRedirect('/calendar?google_calendar=connected');
        Http::assertSent(fn ($request) => $request['code_verifier'] === $pending['verifier']);
        $this->assertSame('refresh', GoogleCalendarConnection::findOrFail($user->id)->refresh_token);
        $this->get('/integrations/google-calendar/callback?code=code&state='.$pending['state'])->assertRedirect('/calendar?google_calendar=failed');
    }

    public function test_missing_scope_does_not_create_connection(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/integrations/google-calendar/connect');
        $pending = session('google_calendar_oauth');
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'scope' => 'unrelated'])]);
        $this->get('/integrations/google-calendar/callback?code=code&state='.$pending['state'])->assertRedirect('/calendar?google_calendar=failed');
        $this->assertDatabaseMissing('google_calendar_connections', ['user_id' => $user->id]);
    }

    public function test_events_are_private_paginated_and_filter_unloggable_meetings(): void
    {
        $user = User::factory()->create();
        $this->connection($user);
        $event = ['id' => 'meeting', 'iCalUID' => 'uid', 'summary' => 'Private meeting', 'start' => ['dateTime' => '2026-12-02T09:00:00-07:00'], 'end' => ['dateTime' => '2026-12-02T10:00:00-07:00']];
        Http::fake(['www.googleapis.com/calendar/v3/*' => Http::sequence()
            ->push(['items' => [$event, array_replace($event, ['id' => 'cancelled', 'status' => 'cancelled']), array_replace($event, ['id' => 'declined', 'attendees' => [['self' => true, 'responseStatus' => 'declined']]]), ['id' => 'all-day', 'start' => ['date' => '2026-12-02'], 'end' => ['date' => '2026-12-03']]], 'nextPageToken' => 'next'])
            ->push(['items' => [array_replace($event, ['id' => 'recurring', 'originalStartTime' => ['dateTime' => '2026-12-03T09:00:00-07:00']])]])]);
        $response = $this->actingAs($user)->getJson($this->eventsUrl())->assertOk()->assertJsonCount(2, 'events')
            ->assertJsonPath('events.0.start', '2026-12-02T16:00:00Z')->assertJsonPath('events.0.imported', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotSame($response->json('events.0.key'), $response->json('events.1.key'));
        $this->assertArrayNotHasKey('attendees', $response->json('events.0'));
        $this->assertNotNull(CalendarEventSignature::decode($response->json('events.0.match_signature')));
        $this->assertDatabaseCount('time_entries', 0);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer private-access-token') && ($request['pageToken'] ?? null) === 'next');
    }

    public function test_expired_access_token_refreshes_and_disconnect_removes_credentials(): void
    {
        $user = User::factory()->create();
        $this->connection($user)->update(['expires_at' => now()->subMinute()]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'new-token', 'expires_in' => 3600]),
            'www.googleapis.com/calendar/v3/*' => Http::response(['items' => []]),
        ]);
        $this->actingAs($user)->getJson($this->eventsUrl())->assertOk();
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer new-token'));
        $this->deleteJson('/integrations/google-calendar/connection')->assertOk();
        $this->assertDatabaseMissing('google_calendar_connections', ['user_id' => $user->id]);
    }

    public function test_google_failures_do_not_expose_provider_response_or_tokens(): void
    {
        $user = User::factory()->create();
        $this->connection($user);
        Http::fake(['www.googleapis.com/calendar/v3/*' => Http::response(['error' => 'sensitive-provider-detail'], 403)]);
        $this->actingAs($user)->getJson($this->eventsUrl())->assertUnprocessable()->assertDontSee('sensitive-provider-detail')->assertDontSee('private-access-token');
    }

    public function test_import_uses_normal_permissions_and_prevents_duplicates(): void
    {
        $team = $this->createUserWithRole(Role::Employee);
        $this->connection($team->user);
        $token = Crypt::encryptString(json_encode(['user_id' => $team->user->id, 'key' => hash('sha256', 'event'), 'expires' => now()->timestamp + 3600]));
        $body = ['event_token' => $token, 'member_id' => $team->member->id, 'start' => '2026-12-02T16:00:00Z', 'end' => '2026-12-02T17:00:00Z', 'description' => 'Approved meeting title', 'billable' => false, 'type' => 'work', 'tags' => []];
        $url = '/integrations/google-calendar/organizations/'.$team->organization->id.'/import';
        $this->actingAs($team->user)->postJson($url, $body)->assertCreated();
        $this->postJson($url, $body)->assertConflict();
        $this->assertDatabaseCount('time_entries', 1);
        $this->assertDatabaseHas('time_entries', ['user_id' => $team->user->id, 'description' => 'Approved meeting title']);
        $this->actingAs($team->owner)->postJson($url, array_replace($body, ['member_id' => $team->ownerMember->id]))->assertForbidden();
        $this->assertDatabaseCount('time_entries', 1);
    }

    public function test_import_cannot_create_entries_for_other_members_or_bypass_overlap_rules(): void
    {
        $team = $this->createUserWithRole(Role::Owner);
        $this->connection($team->user);
        $team->organization->update(['prevent_overlapping_time_entries' => true]);
        $url = '/integrations/google-calendar/organizations/'.$team->organization->id.'/import';
        $body = ['member_id' => $team->member->id, 'start' => '2026-12-02T16:00:00Z', 'end' => '2026-12-02T17:00:00Z', 'description' => 'Meeting', 'billable' => false, 'type' => 'work'];
        $token = fn (string $key): string => Crypt::encryptString(json_encode(['user_id' => $team->user->id, 'key' => hash('sha256', $key), 'expires' => now()->timestamp + 3600]));
        $this->actingAs($team->user)->postJson($url, $body + ['event_token' => $token('one')])->assertCreated();
        $this->postJson($url, $body + ['event_token' => $token('two')])->assertStatus(400);
        $this->assertDatabaseCount('google_calendar_imports', 1);
        $this->postJson($url, $body + ['event_token' => 'forged'])->assertUnprocessable();
        $this->assertDatabaseCount('time_entries', 1);
    }

    public function test_import_rejects_missing_permission_other_members_and_expired_tokens(): void
    {
        $team = $this->createUserWithPermission();
        $this->connection($team->user);
        $url = '/integrations/google-calendar/organizations/'.$team->organization->id.'/import';
        $payload = ['user_id' => $team->user->id, 'key' => hash('sha256', 'event'), 'expires' => now()->timestamp + 3600];
        $body = ['event_token' => Crypt::encryptString(json_encode($payload)), 'member_id' => $team->member->id, 'start' => '2026-12-02T16:00:00Z', 'end' => '2026-12-02T17:00:00Z', 'description' => 'Meeting', 'billable' => false, 'type' => 'work'];
        $this->actingAs($team->user)->postJson($url, $body)->assertForbidden();
        $this->postJson($url, array_replace($body, ['member_id' => $team->ownerMember->id]))->assertForbidden();
        $this->postJson($url, array_replace($body, ['event_token' => Crypt::encryptString(json_encode(array_replace($payload, ['expires' => now()->timestamp - 60])))]))->assertForbidden();
        $this->assertDatabaseCount('time_entries', 0);
        $this->assertDatabaseCount('google_calendar_imports', 0);
    }

    public function test_event_date_range_is_bounded_before_contacting_google(): void
    {
        $user = User::factory()->create();
        $this->connection($user);
        $this->actingAs($user)->getJson(str_replace('2026-12-08', '2027-02-08', $this->eventsUrl()))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_oauth_callback_cannot_link_another_logged_in_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/integrations/google-calendar/connect');
        $pending = session('google_calendar_oauth');
        $this->actingAs(User::factory()->create())->get('/integrations/google-calendar/callback?code=secret&state='.$pending['state'])->assertRedirect('/calendar?google_calendar=failed');
        Http::assertNothingSent();
        $this->assertDatabaseCount('google_calendar_connections', 0);
    }

    public function test_events_carry_a_match_signature_without_attendee_emails(): void
    {
        $user = User::factory()->create(['email' => 'me@advoc8.test']);
        $this->connection($user);
        $event = ['id' => 'meeting', 'iCalUID' => 'uid', 'summary' => 'Acme kickoff', 'start' => ['dateTime' => '2026-12-02T09:00:00Z'], 'end' => ['dateTime' => '2026-12-02T10:00:00Z'],
            'attendees' => [['email' => 'me@advoc8.test', 'self' => true, 'responseStatus' => 'accepted'], ['email' => 'client@acme.test'], ['email' => 'room@resource.test', 'resource' => true]]];
        Http::fake(['www.googleapis.com/calendar/v3/*' => Http::response(['items' => [$event]])]);
        $response = $this->actingAs($user)->getJson($this->eventsUrl())->assertOk();
        $response->assertDontSee('client@acme.test')->assertDontSee('room@resource.test');
        $signature = CalendarEventSignature::decode($response->json('events.0.match_signature'));
        // The user and rooms are not attendees for matching
        $this->assertSame(CalendarEventSignature::fromEvent('Acme kickoff', ['client@acme.test'])->toArray(), $signature?->toArray());
    }

    public function test_import_teaches_the_calendar_matcher_the_project_and_task(): void
    {
        $team = $this->createUserWithRole(Role::Employee);
        $this->connection($team->user);
        $project = Project::factory()->forOrganization($team->organization)->isPublic()->create();
        $signature = CalendarEventSignature::fromEvent('Acme kickoff', ['client@acme.test']);
        $token = Crypt::encryptString(json_encode(['user_id' => $team->user->id, 'key' => hash('sha256', 'event'), 'expires' => now()->timestamp + 3600, 'sig' => $signature->toArray()]));
        $body = ['event_token' => $token, 'member_id' => $team->member->id, 'project_id' => $project->id, 'start' => '2026-12-02T16:00:00Z', 'end' => '2026-12-02T17:00:00Z', 'description' => 'Renamed entry', 'billable' => false, 'type' => 'work', 'tags' => []];
        $this->actingAs($team->user)->postJson('/integrations/google-calendar/organizations/'.$team->organization->id.'/import', $body)->assertCreated();
        $mapping = CalendarEventMapping::query()->sole();
        $this->assertSame($team->member->id, $mapping->member_id);
        $this->assertSame($project->id, $mapping->project_id);
        $this->assertNull($mapping->task_id);
        $this->assertSame($signature->titleHash(), $mapping->title_hash);
        $this->assertSame($signature->attendeesHash, $mapping->attendees_hash);
    }

    public function test_import_without_a_project_teaches_nothing(): void
    {
        $team = $this->createUserWithRole(Role::Employee);
        $this->connection($team->user);
        $token = Crypt::encryptString(json_encode(['user_id' => $team->user->id, 'key' => hash('sha256', 'event'), 'expires' => now()->timestamp + 3600, 'sig' => CalendarEventSignature::fromEvent('Acme kickoff', [])->toArray()]));
        $body = ['event_token' => $token, 'member_id' => $team->member->id, 'start' => '2026-12-02T16:00:00Z', 'end' => '2026-12-02T17:00:00Z', 'description' => 'Meeting', 'billable' => false, 'type' => 'work', 'tags' => []];
        $this->actingAs($team->user)->postJson('/integrations/google-calendar/organizations/'.$team->organization->id.'/import', $body)->assertCreated();
        $this->assertDatabaseCount('calendar_event_mappings', 0);
    }
}
