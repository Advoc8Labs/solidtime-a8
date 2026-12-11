<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Resourcing;

use App\Enums\ClientSignoff;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionKind;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Service\Dto\Resourcing\PlanDiffDto;
use App\Service\Dto\Resourcing\PlanLineDiffDto;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\PlanVersionService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(PlanVersionService::class)]
#[CoversClass(PlanDiffDto::class)]
#[CoversClass(PlanLineDiffDto::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(WeekService::class)]
class PlanVersionServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private PlanVersionService $service;

    private AllocationService $allocationService;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
        $this->service = app(PlanVersionService::class);
        $this->allocationService = app(AllocationService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return object{organization: Organization, project: Project, by: Member}
     */
    private function setUpPlan(PlanStatus $status = PlanStatus::Estimate): object
    {
        $organization = Organization::factory()->create();
        $project = Project::factory()->forOrganization($organization)->create([
            'starts_on' => '2026-12-07',
            'ends_on' => '2027-01-03',
            'plan_status' => $status,
        ]);
        $by = Member::factory()->forOrganization($organization)->create();

        return (object) [
            'organization' => $organization,
            'project' => $project,
            'by' => $by,
        ];
    }

    private function line(Project $project, ?Member $member, int $weeks = 2, int $secondsPerWeek = 10 * self::HOUR, int $sortOrder = 0): ProjectAllocation
    {
        $factory = ProjectAllocation::factory()->forProject($project);
        $factory = $member !== null ? $factory->forMember($member) : $factory->roleOnly();

        return $factory->withWeeks(Carbon::parse('2026-12-07'), $weeks, $secondsPerWeek)->create(['sort_order' => $sortOrder]);
    }

    /**
     * @param  array<string, int>  $weeks
     * @return array{id: string, member_id: string|null, role_label: string|null, is_tentative: bool, note: string|null, sort_order: int, weeks: array<string, int>}
     */
    private function snapshotLine(string $id, array $weeks, ?string $memberId = 'member-a', ?string $note = null, int $sortOrder = 0): array
    {
        return [
            'id' => $id,
            'member_id' => $memberId,
            'role_label' => $memberId === null ? 'Designer' : null,
            'is_tentative' => false,
            'note' => $note,
            'sort_order' => $sortOrder,
            'weeks' => $weeks,
        ];
    }

    public function test_approve_saves_the_baseline_and_sets_the_plan_to_approved(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $alice = Member::factory()->forOrganization($plan->organization)->create();
        $aliceLine = $this->line($plan->project, $alice, 2, 10 * self::HOUR, 0);
        $roleLine = $this->line($plan->project, null, 1, 5 * self::HOUR, 1);

        // Act
        $version = $this->service->approve($plan->project, $plan->by);

        // Assert
        $this->assertSame(0, $version->number);
        $this->assertSame(PlanVersionKind::Baseline, $version->kind);
        $this->assertNull($version->reason);
        $this->assertSame(ClientSignoff::NotNeeded, $version->client_signoff);
        $this->assertSame($plan->by->getKey(), $version->created_by_member_id);
        $this->assertSame(25 * self::HOUR, $version->total_seconds);
        $version->refresh();
        $this->assertSame([
            [
                'id' => $aliceLine->getKey(),
                'member_id' => $alice->getKey(),
                'role_label' => null,
                'is_tentative' => false,
                'note' => null,
                'sort_order' => 0,
                'weeks' => ['2026-12-07' => 10 * self::HOUR, '2026-12-14' => 10 * self::HOUR],
            ],
            [
                'id' => $roleLine->getKey(),
                'member_id' => null,
                'role_label' => 'Designer',
                'is_tentative' => false,
                'note' => null,
                'sort_order' => 1,
                'weeks' => ['2026-12-07' => 5 * self::HOUR],
            ],
        ], $this->service->snapshot($version));
        $plan->project->refresh();
        $this->assertSame(PlanStatus::Approved, $plan->project->plan_status);
        $this->assertSame('2026-12-16 12:00:00', $plan->project->approved_at?->toDateTimeString());
    }

    public function test_approve_caches_money_totals_with_the_rates_of_the_plan(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $plan->project->is_billable = true;
        $plan->project->billable_rate = 10000;
        $plan->project->save();
        $alice = Member::factory()->forOrganization($plan->organization)->create(['cost_rate' => 5000]);
        $bob = Member::factory()->forOrganization($plan->organization)->create(['cost_rate' => null]);
        $this->line($plan->project, $alice, 1, 10 * self::HOUR, 0);
        $this->line($plan->project, $bob, 1, 2 * self::HOUR, 1);
        $this->line($plan->project, null, 1, 4 * self::HOUR, 2);

        // Act
        $version = $this->service->approve($plan->project, $plan->by);

        // Assert
        $this->assertSame(16 * self::HOUR, $version->total_seconds);
        // Role lines have no bill rate, bob has no cost rate
        $this->assertSame(120000, $version->total_billable);
        $this->assertSame(50000, $version->total_cost);
    }

    public function test_approve_has_no_money_totals_without_rates(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $alice = Member::factory()->forOrganization($plan->organization)->create(['cost_rate' => null]);
        $this->line($plan->project, $alice);

        // Act
        $version = $this->service->approve($plan->project, $plan->by);

        // Assert
        $this->assertNull($version->total_billable);
        $this->assertNull($version->total_cost);
    }

    public function test_approve_fails_if_the_plan_is_already_approved(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $this->service->approve($plan->project, $plan->by);

        // Act
        try {
            $this->service->approve($plan->project, $plan->by);
            $this->fail('Approving twice has to fail');
        } catch (ValidationException $exception) {
            // Assert
            $this->assertArrayHasKey('plan_status', $exception->errors());
        }
        $this->assertSame(1, PlanVersion::query()->whereBelongsTo($plan->project, 'project')->count());
    }

    public function test_save_change_numbers_changes_after_the_baseline(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $line = $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());
        $this->service->approve($plan->project, $plan->by);

        // Act
        $this->allocationService->upsertCells($plan->project, [['allocation_id' => $line->getKey(), 'week_start' => '2026-12-21', 'seconds' => 4 * self::HOUR]]);
        $first = $this->service->saveChange($plan->project, $plan->by, 'Client added a deliverable', ClientSignoff::Pending);
        $this->allocationService->setTotal($line, 30 * self::HOUR);
        $second = $this->service->saveChange($plan->project, $plan->by, 'More edits', ClientSignoff::Approved);

        // Assert
        $this->assertSame(1, $first->number);
        $this->assertSame(PlanVersionKind::Change, $first->kind);
        $this->assertSame('Client added a deliverable', $first->reason);
        $this->assertSame(ClientSignoff::Pending, $first->client_signoff);
        $this->assertSame(24 * self::HOUR, $first->total_seconds);
        $this->assertSame(2, $second->number);
        $this->assertSame(30 * self::HOUR, $second->total_seconds);
        $this->assertSame(0, $this->service->unsavedChanges($plan->project)?->changeCount());
    }

    public function test_save_change_fails_without_unsaved_changes(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());
        $this->service->approve($plan->project, $plan->by);

        // Act
        try {
            $this->service->saveChange($plan->project, $plan->by, 'Nothing changed', ClientSignoff::NotNeeded);
            $this->fail('Saving a change without changes has to fail');
        } catch (ValidationException $exception) {
            // Assert
            $this->assertArrayHasKey('plan', $exception->errors());
        }
        $this->assertSame(1, PlanVersion::query()->whereBelongsTo($plan->project, 'project')->count());
    }

    public function test_save_change_fails_if_the_plan_is_not_approved(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());

        // Act
        try {
            $this->service->saveChange($plan->project, $plan->by, 'Too early', ClientSignoff::NotNeeded);
            $this->fail('Saving a change before approval has to fail');
        } catch (ValidationException $exception) {
            // Assert
            $this->assertArrayHasKey('plan_status', $exception->errors());
        }
        $this->assertSame(0, PlanVersion::query()->whereBelongsTo($plan->project, 'project')->count());
    }

    public function test_diff_counts_added_removed_and_changed_lines_with_week_deltas(): void
    {
        // Arrange
        $before = [
            $this->snapshotLine('unchanged', ['2026-12-07' => 3600], 'member-a'),
            $this->snapshotLine('weeks', ['2026-12-07' => 7200, '2026-12-14' => 3600], 'member-b'),
            $this->snapshotLine('note', ['2026-12-07' => 3600], 'member-c', 'old note'),
            $this->snapshotLine('removed', ['2026-12-14' => 1800], null),
            $this->snapshotLine('moved-in-list', ['2026-12-07' => 3600], 'member-d', null, 4),
        ];
        $after = [
            $this->snapshotLine('moved-in-list', ['2026-12-07' => 3600], 'member-d', null, 0),
            $this->snapshotLine('unchanged', ['2026-12-07' => 3600], 'member-a'),
            $this->snapshotLine('weeks', ['2026-12-07' => 3600, '2026-12-21' => 5400], 'member-b'),
            $this->snapshotLine('note', ['2026-12-07' => 3600], 'member-c', 'new note'),
            $this->snapshotLine('added', ['2026-12-28' => 7200], 'member-e'),
        ];

        // Act
        $diff = $this->service->diff($before, $after);

        // Assert
        $this->assertSame(1, $diff->addedCount);
        $this->assertSame(1, $diff->removedCount);
        $this->assertSame(2, $diff->changedCount);
        $this->assertSame(4, $diff->changeCount());
        $this->assertSame(23400, $diff->totalSecondsBefore);
        $this->assertSame(27000, $diff->totalSecondsAfter);
        $this->assertSame(3600, $diff->totalSecondsDelta());
        $this->assertSame(['weeks', 'note', 'added', 'removed'], array_map(fn (PlanLineDiffDto $line): string => $line->id, $diff->lines));

        [$weeks, $note, $added, $removed] = $diff->lines;
        $this->assertSame(PlanLineDiffDto::CHANGED, $weeks->change);
        $this->assertSame(['weeks'], $weeks->changedFields);
        $this->assertSame(['2026-12-07' => -3600, '2026-12-14' => -3600, '2026-12-21' => 5400], $weeks->weekDeltas);
        $this->assertSame(-1800, $weeks->secondsDelta());
        $this->assertSame(PlanLineDiffDto::CHANGED, $note->change);
        $this->assertSame(['note'], $note->changedFields);
        $this->assertSame([], $note->weekDeltas);
        $this->assertSame(PlanLineDiffDto::ADDED, $added->change);
        $this->assertNull($added->before);
        $this->assertSame(['2026-12-28' => 7200], $added->weekDeltas);
        $this->assertSame(PlanLineDiffDto::REMOVED, $removed->change);
        $this->assertNull($removed->after);
        $this->assertSame(['2026-12-14' => -1800], $removed->weekDeltas);
        $this->assertSame(-1800, $removed->secondsDelta());
    }

    public function test_diff_of_equal_snapshots_is_empty(): void
    {
        // Arrange
        $snapshot = [
            $this->snapshotLine('a', ['2026-12-07' => 3600, '2026-12-14' => 3600]),
            $this->snapshotLine('b', [], null),
        ];

        // Act
        $diff = $this->service->diff($snapshot, $snapshot);

        // Assert
        $this->assertSame(0, $diff->changeCount());
        $this->assertSame([], $diff->lines);
        $this->assertSame(0, $diff->totalSecondsDelta());
    }

    public function test_diff_against_an_empty_plan_lists_every_line_as_added(): void
    {
        // Arrange
        $snapshot = [
            $this->snapshotLine('a', ['2026-12-07' => 3600]),
            $this->snapshotLine('b', ['2026-12-14' => 1800], null),
        ];

        // Act
        $diff = $this->service->diff([], $snapshot);

        // Assert
        $this->assertSame(2, $diff->addedCount);
        $this->assertSame(2, $diff->changeCount());
        $this->assertSame(5400, $diff->totalSecondsDelta());
    }

    public function test_unsaved_changes_are_null_before_approval_and_count_live_edits_after(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $alice = Member::factory()->forOrganization($plan->organization)->create();
        $bob = Member::factory()->forOrganization($plan->organization)->create();
        $aliceLine = $this->line($plan->project, $alice, 2, 10 * self::HOUR, 0);
        $bobLine = $this->line($plan->project, $bob, 2, 10 * self::HOUR, 1);
        $this->assertNull($this->service->unsavedChanges($plan->project));
        $this->service->approve($plan->project, $plan->by);

        // Act
        $this->allocationService->upsertCells($plan->project, [['allocation_id' => $aliceLine->getKey(), 'week_start' => '2026-12-07', 'seconds' => 12 * self::HOUR]]);
        $this->allocationService->removeLine($bobLine);
        $this->allocationService->addLine($plan->project, null, 'Editor', false, null, 8 * self::HOUR);
        $diff = $this->service->unsavedChanges($plan->project);

        // Assert
        $this->assertNotNull($diff);
        $this->assertSame(1, $diff->changedCount);
        $this->assertSame(1, $diff->removedCount);
        $this->assertSame(1, $diff->addedCount);
        $this->assertSame(3, $diff->changeCount());
        $this->assertSame(2 * self::HOUR - 20 * self::HOUR + 8 * self::HOUR, $diff->totalSecondsDelta());
    }

    public function test_revert_restores_the_latest_version_exactly_and_keeps_line_ids(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $alice = Member::factory()->forOrganization($plan->organization)->create();
        $bob = Member::factory()->forOrganization($plan->organization)->create();
        $carol = Member::factory()->forOrganization($plan->organization)->create();
        $aliceLine = $this->line($plan->project, $alice, 2, 10 * self::HOUR, 0);
        $bobLine = $this->line($plan->project, $bob, 3, 5 * self::HOUR, 1);
        $roleLine = $this->line($plan->project, null, 1, 4 * self::HOUR, 2);
        $roleLine->note = 'Needs a senior';
        $roleLine->save();
        $version = $this->service->approve($plan->project, $plan->by);
        $baseline = $this->service->snapshot($version);

        // Change everything: weeks, note, tentative flag, removed line, added line, swapped people
        $this->allocationService->upsertCells($plan->project, [
            ['allocation_id' => $aliceLine->getKey(), 'week_start' => '2026-12-07', 'seconds' => 0],
            ['allocation_id' => $aliceLine->getKey(), 'week_start' => '2026-12-28', 'seconds' => 6 * self::HOUR],
        ]);
        $this->allocationService->shift($bobLine, 1);
        $bobLine->refresh();
        $bobLine->is_tentative = true;
        $bobLine->note = 'Maybe';
        $bobLine->save();
        $this->allocationService->removeLine($roleLine);
        $this->allocationService->addLine($plan->project, $carol, null, false, null, 8 * self::HOUR);
        // Alice and bob swap lines
        $aliceLine->refresh();
        $aliceLine->member_id = null;
        $aliceLine->role_label = 'Swap';
        $aliceLine->save();
        $bobLine->member_id = $alice->getKey();
        $bobLine->save();
        $aliceLine->member_id = $bob->getKey();
        $aliceLine->role_label = null;
        $aliceLine->save();
        $this->assertGreaterThan(0, $this->service->unsavedChanges($plan->project)?->changeCount());

        // Act
        $revertedTo = $this->service->revert($plan->project);

        // Assert
        $this->assertSame($version->getKey(), $revertedTo->getKey());
        $this->assertSame($baseline, $this->service->snapshotOf($plan->project));
        $this->assertSame(0, $this->service->unsavedChanges($plan->project)?->changeCount());
        $this->assertSame(3, ProjectAllocation::query()->whereBelongsTo($plan->project, 'project')->count());
        $this->assertSame($alice->getKey(), ProjectAllocation::query()->findOrFail($aliceLine->getKey())->member_id);
        $this->assertSame('Needs a senior', ProjectAllocation::query()->findOrFail($roleLine->getKey())->note);
        $this->assertSame(1, PlanVersion::query()->whereBelongsTo($plan->project, 'project')->count());
        $this->assertSame(PlanStatus::Approved, $plan->project->refresh()->plan_status);
    }

    public function test_revert_restores_the_latest_change_not_the_baseline(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $line = $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());
        $this->service->approve($plan->project, $plan->by);
        $this->allocationService->setTotal($line, 30 * self::HOUR);
        $change = $this->service->saveChange($plan->project, $plan->by, 'Bigger', ClientSignoff::Pending);
        $this->allocationService->setTotal($line, 2 * self::HOUR);

        // Act
        $revertedTo = $this->service->revert($plan->project);

        // Assert
        $this->assertSame($change->getKey(), $revertedTo->getKey());
        $this->assertSame(30 * self::HOUR, (int) AllocationWeek::query()->where('allocation_id', '=', $line->getKey())->sum('seconds'));
    }

    public function test_revert_makes_a_restored_person_a_project_member_again(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $alice = Member::factory()->forOrganization($plan->organization)->create();
        $line = $this->allocationService->addLine($plan->project, $alice, null, false, null, 10 * self::HOUR);
        $this->service->approve($plan->project, $plan->by);
        $this->allocationService->removeLine($line);
        ProjectMember::query()->whereBelongsTo($plan->project, 'project')->delete();

        // Act
        $this->service->revert($plan->project);

        // Assert
        $this->assertTrue(ProjectAllocation::query()->whereKey($line->getKey())->exists());
        $this->assertTrue(ProjectMember::query()->whereBelongsTo($plan->project, 'project')->where('member_id', '=', $alice->getKey())->exists());
    }

    public function test_revert_turns_the_line_of_a_removed_member_into_a_role_line(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $alice = Member::factory()->forOrganization($plan->organization)->create();
        $line = $this->line($plan->project, $alice);
        $this->service->approve($plan->project, $plan->by);
        $line->delete();
        $alice->delete();

        // Act
        $this->service->revert($plan->project);

        // Assert
        $restored = ProjectAllocation::query()->findOrFail($line->getKey());
        $this->assertNull($restored->member_id);
        $this->assertSame(PlanVersionService::FORMER_MEMBER_ROLE_LABEL, $restored->role_label);
        $this->assertSame(20 * self::HOUR, (int) AllocationWeek::query()->where('allocation_id', '=', $line->getKey())->sum('seconds'));
    }

    public function test_revert_fails_without_a_saved_version(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());

        // Act
        try {
            $this->service->revert($plan->project);
            $this->fail('Reverting without a version has to fail');
        } catch (ValidationException $exception) {
            // Assert
            $this->assertArrayHasKey('plan', $exception->errors());
        }
    }

    public function test_the_snapshot_does_not_change_when_the_live_plan_changes(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $line = $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());
        $version = $this->service->approve($plan->project, $plan->by);
        $before = $this->service->snapshot($version->fresh() ?? $version);

        // Act
        $this->allocationService->setTotal($line, 50 * self::HOUR);
        $line->refresh();
        $line->note = 'Changed';
        $line->save();

        // Assert
        $stored = PlanVersion::query()->findOrFail($version->getKey());
        $this->assertSame($before, $this->service->snapshot($stored));
        $this->assertSame(20 * self::HOUR, $stored->total_seconds);
    }

    public function test_a_saved_version_can_not_be_changed_except_for_the_client_signoff(): void
    {
        // Arrange
        $plan = $this->setUpPlan();
        $this->line($plan->project, Member::factory()->forOrganization($plan->organization)->create());
        $version = $this->service->approve($plan->project, $plan->by);

        // Act
        $version->client_signoff = ClientSignoff::Approved;
        $version->save();
        $version->snapshot = [];
        $failed = false;
        try {
            $version->save();
        } catch (\LogicException) {
            $failed = true;
        }

        // Assert
        $this->assertTrue($failed);
        $stored = PlanVersion::query()->findOrFail($version->getKey());
        $this->assertSame(ClientSignoff::Approved, $stored->client_signoff);
        $this->assertCount(1, $stored->snapshot);
    }
}
