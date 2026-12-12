<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\ClientSignoff;
use App\Enums\EmploymentType;
use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\UtilizationTargetDefault;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\PlanVersionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

/**
 * A8 R13: query counts of the read endpoints behind the resourcing and utilization pages.
 *
 * Builds the same organization at two sizes (the big one is the R13 target: 30 plan lines × 26 weeks, 30 people (two of them track time without a plan line) with
 * leave and tracked time) and checks that every endpoint needs the same number of queries for both, and stays under a
 * fixed budget. Set A8_QUERY_COUNT_REPORT=1 to print the counts and the response times of the big organization.
 */
#[CoversNothing]
class QueryCountTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    /** Most queries any of these endpoints may need, whatever the size of the organization */
    private const int QUERY_BUDGET = 40;

    protected function setUp(): void
    {
        parent::setUp();
        // A wednesday, the current week starts on 2026-12-14
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_read_endpoints_need_the_same_number_of_queries_for_small_and_big_organizations(): void
    {
        // Arrange
        $small = $this->organizationWith(people: 3, lines: 3, weeks: 10);
        $big = $this->organizationWith(people: 30, lines: 30, weeks: 26);

        // Act
        [$smallCounts] = $this->queryCounts($small);
        [$bigCounts, $bigMilliseconds] = $this->queryCounts($big);

        // Assert
        if (getenv('A8_QUERY_COUNT_REPORT')) {
            foreach ($smallCounts as $endpoint => $count) {
                fwrite(STDERR, sprintf("%-26s queries small %3d  big %3d  big %4d ms\n", $endpoint, $count, $bigCounts[$endpoint], $bigMilliseconds[$endpoint]));
            }
        }
        foreach ($bigCounts as $endpoint => $count) {
            $this->assertSame($smallCounts[$endpoint], $count, 'Query count of '.$endpoint.' grows with the organization');
            $this->assertLessThanOrEqual(self::QUERY_BUDGET, $count, 'Query count of '.$endpoint.' is over budget');
        }
    }

    /**
     * @return object{user: User, organization: Organization, project: Project, version: PlanVersion, person: Member}
     */
    private function organizationWith(int $people, int $lines, int $weeks): object
    {
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        $firstWeek = Carbon::parse('2026-11-02');
        $project = Project::factory()->forOrganization($organization)->billable(10000)->create([
            'starts_on' => $firstWeek->toDateString(),
            'ends_on' => $firstWeek->copy()->addWeeks($weeks)->subDay()->toDateString(),
            'plan_status' => PlanStatus::Estimate,
        ]);
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-11-26'))->create();
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forDepartment('Studio', 70)->create();

        $members = [];
        for ($i = 0; $i < $people; $i++) {
            $user = User::factory()->create(['name' => 'Person '.$i]);
            $member = Member::factory()->forOrganization($organization)->forUser($user)->role(Role::Employee)->create([
                'job_title' => $i % 2 === 0 ? 'Designer' : 'Producer',
                'department' => $i % 3 === 0 ? 'Studio' : 'Accounts',
                'employment_type' => $i % 4 === 0 ? EmploymentType::Freelance : EmploymentType::Fte,
                'weekly_capacity' => 40 * self::HOUR,
                'cost_rate' => 5000,
            ]);
            MemberLeave::factory()->forMember($member)
                ->between(Carbon::parse('2026-12-08'), Carbon::parse('2026-12-09'))
                ->create();
            foreach (['2026-11-10', '2026-11-24', '2026-12-08', '2026-12-15'] as $day) {
                TimeEntry::factory()->forMember($member)->forProject($project)
                    ->startWithDuration(Carbon::parse($day.' 09:00:00', 'UTC'), 2 * self::HOUR)->create();
            }
            $members[] = $member;
        }

        // The viewer is on the plan too, for "my plan"
        ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks($firstWeek, $weeks, 4 * self::HOUR)->create();
        for ($i = 0; $i < $lines - 2; $i++) {
            ProjectAllocation::factory()->forProject($project)->forMember($members[$i % $people])
                ->withWeeks($firstWeek, $weeks, 10 * self::HOUR)->create();
        }
        ProjectAllocation::factory()->forProject($project)->roleOnly()
            ->withWeeks($firstWeek, $weeks, 5 * self::HOUR)->create();

        app(PlanVersionService::class)->approve($project->refresh(), $data->member);
        $line = ProjectAllocation::query()->whereBelongsTo($project)->whereNotNull('member_id')->firstOrFail();
        app(AllocationService::class)->upsertCells($project, [[
            'allocation_id' => $line->getKey(),
            'week_start' => '2026-12-21',
            'seconds' => 20 * self::HOUR,
        ]]);
        $version = app(PlanVersionService::class)->saveChange($project->refresh(), $data->member, 'More edits', ClientSignoff::Pending);
        // One more unsaved change, so the plan shows a diff
        app(AllocationService::class)->upsertCells($project, [[
            'allocation_id' => $line->getKey(),
            'week_start' => '2026-12-28',
            'seconds' => 20 * self::HOUR,
        ]]);

        return (object) [
            'user' => $data->user,
            'organization' => $organization,
            'project' => $project,
            'version' => $version,
            'person' => $members[0],
        ];
    }

    /**
     * @param  object{user: User, organization: Organization, project: Project, version: PlanVersion, person: Member}  $data
     * @return array{array<string, int>, array<string, int>} query count and milliseconds per endpoint
     */
    private function queryCounts(object $data): array
    {
        $organizationId = $data->organization->getKey();
        $projectId = $data->project->getKey();
        $urls = [
            'plan' => route('api.v1.resourcing.plan.show', [$organizationId, $projectId]),
            'plan tracking' => route('api.v1.resourcing.plan.tracking', [$organizationId, $projectId]),
            'plan versions' => route('api.v1.resourcing.plan-versions.index', [$organizationId, $projectId]),
            'plan version' => route('api.v1.resourcing.plan-versions.show', [$organizationId, $projectId, $data->version->getKey()]),
            'team' => route('api.v1.resourcing.team.index', [$organizationId, 'from' => '2026-11-02', 'to' => '2027-04-26']),
            'my plan' => route('api.v1.resourcing.me', [$organizationId]),
            'utilization' => route('api.v1.utilization.index', [$organizationId, 'from' => '2026-07', 'to' => '2026-12']),
            'utilization (dashboard)' => route('api.v1.utilization.index', [$organizationId]),
            'utilization member' => route('api.v1.utilization.members.show', [$organizationId, $data->person->getKey(), 'month' => '2026-12']),
            'leaves' => route('api.v1.resourcing-people.leaves.index', [$organizationId, $data->person->getKey()]),
            'holidays' => route('api.v1.resourcing-people.holidays.index', [$organizationId]),
        ];
        Passport::actingAs($data->user);
        // Warm up caches of the first request (permissions, membership)
        $this->getJson($urls['holidays']);

        $counts = [];
        $milliseconds = [];
        foreach ($urls as $endpoint => $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);
            $response = $this->getJson($url);
            $milliseconds[$endpoint] = (int) round((hrtime(true) - $start) / 1_000_000);
            $counts[$endpoint] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertResponseCode($response, 200);
        }

        return [$counts, $milliseconds];
    }
}
