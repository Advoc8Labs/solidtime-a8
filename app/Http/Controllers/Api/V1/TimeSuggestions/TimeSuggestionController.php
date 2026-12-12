<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\TimeSuggestions;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\TimeSuggestions\CalendarEventMappingStoreRequest;
use App\Http\Requests\V1\TimeSuggestions\CalendarEventMatchRequest;
use App\Http\Requests\V1\TimeSuggestions\TimeSuggestionIndexRequest;
use App\Http\Requests\V1\TimeSuggestions\TimeSuggestionPinStoreRequest;
use App\Http\Resources\V1\TimeSuggestions\CalendarEventMatchesResource;
use App\Http\Resources\V1\TimeSuggestions\TimeSuggestionPinResource;
use App\Http\Resources\V1\TimeSuggestions\TimeSuggestionsResource;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeSuggestionPin;
use App\Service\Resourcing\WeekService;
use App\Service\TimeSuggestions\CalendarEventMatcher;
use App\Service\TimeSuggestions\CalendarEventMatches;
use App\Service\TimeSuggestions\CalendarEventSignature;
use App\Service\TimeSuggestions\TimeSuggestionService;
use App\Service\TimezoneService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A8: suggestions panel of the calendar and timesheet. Only ever about the current member.
 */
class TimeSuggestionController extends Controller
{
    /**
     * Get my time suggestions
     *
     * Project + task combinations for the current member to track time to: pinned ones, plan lines with planned time
     * in the week (scheduled) and combinations tracked in the last 30 days (recent). A pinned combination is not
     * repeated under scheduled or recent. Each suggestion carries the client of its project.
     *
     * @throws AuthorizationException
     *
     * @operationId getTimeSuggestions
     */
    public function index(
        Organization $organization,
        TimeSuggestionIndexRequest $request,
        TimeSuggestionService $service,
        WeekService $weekService,
        TimezoneService $timezoneService,
    ): TimeSuggestionsResource {
        $this->checkPermission($organization, 'time-suggestions:use');
        $day = $request->getWeek() ?? Carbon::now($timezoneService->getTimezoneFromUser($this->user()));

        return new TimeSuggestionsResource($service->forMember(
            $this->member($organization),
            $this->canUseAllProjects($organization),
            $weekService->weekKey($day),
        ));
    }

    /**
     * Pin a time suggestion
     *
     * Pins a project, or a project and task, for the current member. Pinning a combination that is already pinned
     * returns the existing pin.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId pinTimeSuggestion
     */
    public function storePin(Organization $organization, TimeSuggestionPinStoreRequest $request): JsonResponse
    {
        $this->checkPermission($organization, 'time-suggestions:use');
        $member = $this->member($organization);

        return DB::transaction(function () use ($member, $request): JsonResponse {
            // Serialize the pins of a member, for the limit and the duplicate check
            $member->newQuery()->whereKey($member->getKey())->lockForUpdate()->first();
            $existing = TimeSuggestionPin::query()
                ->whereBelongsTo($member, 'member')
                ->where('project_id', '=', $request->getProjectId())
                ->where('task_id', $request->getTaskId())
                ->first();
            if ($existing !== null) {
                return (new TimeSuggestionPinResource($existing))->response()->setStatusCode(200);
            }
            if (TimeSuggestionPin::query()->whereBelongsTo($member, 'member')->count() >= TimeSuggestionService::MAX_PINS) {
                throw ValidationException::withMessages(['project_id' => 'You can pin at most '.TimeSuggestionService::MAX_PINS.' suggestions. Unpin one first.']);
            }
            $pin = new TimeSuggestionPin;
            $pin->organization_id = $member->organization_id;
            $pin->member_id = $member->getKey();
            $pin->project_id = $request->getProjectId();
            $pin->task_id = $request->getTaskId();
            $pin->save();

            return (new TimeSuggestionPinResource($pin))->response()->setStatusCode(201);
        });
    }

    /**
     * Unpin a time suggestion
     *
     * @throws AuthorizationException
     *
     * @operationId unpinTimeSuggestion
     */
    public function destroyPin(Organization $organization, TimeSuggestionPin $timeSuggestionPin): JsonResponse
    {
        $this->checkPermission($organization, 'time-suggestions:use');
        if ($timeSuggestionPin->organization_id !== $organization->getKey()
            || $timeSuggestionPin->member_id !== $this->member($organization)->getKey()) {
            throw new AuthorizationException('Pin does not belong to the current member');
        }
        $timeSuggestionPin->delete();

        return response()->json(null, 204);
    }

    /**
     * Match calendar events
     *
     * For each calendar event, the project and task the current member most recently logged an event with a similar
     * title, or with the same attendees, to. No AI is involved. Send either the title and attendee emails, or the
     * opaque match signature of the Google Calendar integration. Titles and attendees are not stored by this endpoint.
     * Uses POST so that titles and attendee emails stay out of URLs and access logs.
     *
     * @throws AuthorizationException
     *
     * @operationId matchCalendarEvents
     */
    public function matchCalendarEvents(
        Organization $organization,
        CalendarEventMatchRequest $request,
        CalendarEventMatcher $matcher,
        TimeSuggestionService $service,
    ): CalendarEventMatchesResource {
        $this->checkPermission($organization, 'time-suggestions:use');
        $member = $this->member($organization);
        $email = $this->user()->email;
        $signatures = [];
        foreach ($request->getEvents() as $event) {
            $signature = $event['signature'] !== null ? CalendarEventSignature::decode($event['signature']) : null;
            $signatures[$event['key']] = $signature ?? CalendarEventSignature::fromEvent($event['title'], $event['attendees'], $email);
        }
        $canUseAllProjects = $this->canUseAllProjects($organization);
        $matches = $matcher->match(
            $member,
            $signatures,
            fn (array $projectIds): array => $service->usableProjectIds($member, $canUseAllProjects, $projectIds),
        );

        return new CalendarEventMatchesResource(new CalendarEventMatches($matches));
    }

    /**
     * Remember a calendar event mapping
     *
     * Records that the current member logged a calendar event with this title and these attendees to the project and
     * task, so that similar events are matched to them. Logging a Google Calendar event in the calendar does this
     * automatically. Only keyed hashes of the title words and attendees are stored.
     *
     * @throws AuthorizationException
     *
     * @operationId rememberCalendarEventMapping
     */
    public function storeCalendarMapping(
        Organization $organization,
        CalendarEventMappingStoreRequest $request,
        CalendarEventMatcher $matcher,
    ): JsonResponse {
        $this->checkPermission($organization, 'time-suggestions:use');
        $project = Project::query()->findOrFail($request->getProjectId());
        $task = $request->getTaskId() === null ? null : Task::query()->findOrFail($request->getTaskId());
        $matcher->remember(
            $this->member($organization),
            CalendarEventSignature::fromEvent($request->getTitle(), $request->getAttendees(), $this->user()->email),
            $project,
            $task,
        );

        return response()->json(null, 204);
    }

    /**
     * Same rule as for the projects a time entry can be created for.
     */
    private function canUseAllProjects(Organization $organization): bool
    {
        return $this->hasPermission($organization, 'time-entries:create:all')
            || $this->hasPermission($organization, 'projects:view:all');
    }
}
