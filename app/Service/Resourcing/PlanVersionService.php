<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\ClientSignoff;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionKind;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Service\Dto\Resourcing\PlanDiffDto;
use App\Service\Dto\Resourcing\PlanLineDiffDto;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Saved versions of a project's plan (D6): the approved baseline (number 0) and numbered changes after approval.
 * A version stores a snapshot of all plan lines with their weeks; snapshots are never changed after saving.
 * "Unsaved changes" are not stored, they are the diff between the live plan and the latest version.
 *
 * @phpstan-type SnapshotLine array{id: string, member_id: string|null, role_label: string|null, is_tentative: bool, note: string|null, sort_order: int, weeks: array<string, int>}
 */
class PlanVersionService
{
    /**
     * Role label of a restored line whose member was removed from the organization since the version was saved.
     */
    public const string FORMER_MEMBER_ROLE_LABEL = 'Former member';

    /**
     * Fields of a line that count as a change when they differ. The sort order does not count.
     */
    private const array COMPARED_FIELDS = ['member_id', 'role_label', 'is_tentative', 'note'];

    private const int INSERT_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly AllocationService $allocationService,
    ) {}

    /**
     * Approves the plan: saves the live plan as the baseline (version 0) and sets the plan status to approved.
     *
     * @throws ValidationException If the plan is already approved
     */
    public function approve(Project $project, Member $by, ClientSignoff $clientSignoff = ClientSignoff::NotNeeded): PlanVersion
    {
        return DB::transaction(function () use ($project, $by, $clientSignoff): PlanVersion {
            $this->lockProject($project);
            $hasVersion = PlanVersion::query()->whereBelongsTo($project, 'project')->exists();
            if ($project->plan_status === PlanStatus::Approved || $hasVersion) {
                throw ValidationException::withMessages(['plan_status' => ['The plan is already approved.']]);
            }

            $version = $this->createVersion($project, $by, 0, PlanVersionKind::Baseline, null, $clientSignoff);

            $project->plan_status = PlanStatus::Approved;
            $project->approved_at = Carbon::now();
            $project->save();

            return $version;
        });
    }

    /**
     * Saves the unsaved changes of an approved plan as the next numbered change.
     *
     * @throws ValidationException If the plan is not approved or has no unsaved changes
     */
    public function saveChange(Project $project, Member $by, string $reason, ClientSignoff $clientSignoff): PlanVersion
    {
        return DB::transaction(function () use ($project, $by, $reason, $clientSignoff): PlanVersion {
            $this->lockProject($project);
            $latest = $this->latestVersion($project);
            if ($project->plan_status !== PlanStatus::Approved || $latest === null) {
                throw ValidationException::withMessages(['plan_status' => ['Only an approved plan can have changes. Approve the plan first.']]);
            }
            $lines = $this->linesForSnapshot($project);
            $diff = $this->diff($this->snapshot($latest), $this->snapshotOfLines($lines));
            if ($diff->changeCount() === 0) {
                throw ValidationException::withMessages(['plan' => ['The plan has no unsaved changes.']]);
            }

            return $this->createVersion($project, $by, $latest->number + 1, PlanVersionKind::Change, $reason, $clientSignoff, $lines);
        });
    }

    /**
     * Sets the live plan back to the latest version: lines that were added since are removed, removed lines come back
     * (with their old IDs), and every line gets the fields and weeks of the snapshot. Lines keep their IDs.
     * A line whose member was removed from the organization comes back as a role line.
     *
     * @return PlanVersion The version the plan was set back to
     *
     * @throws ValidationException If the plan has no saved version
     */
    public function revert(Project $project): PlanVersion
    {
        return DB::transaction(function () use ($project): PlanVersion {
            $this->lockProject($project);
            $version = $this->latestVersion($project);
            if ($version === null) {
                throw ValidationException::withMessages(['plan' => ['The plan has no saved version to go back to.']]);
            }
            $snapshot = $this->snapshot($version);

            /** @var Collection<string, ProjectAllocation> $current */
            $current = ProjectAllocation::query()
                ->whereBelongsTo($project, 'project')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $snapshotMemberIds = array_values(array_unique(array_filter(array_column($snapshot, 'member_id'), fn (?string $id): bool => $id !== null)));
            /** @var Collection<string, Member> $members */
            $members = count($snapshotMemberIds) === 0 ? new Collection : Member::query()
                ->where('organization_id', '=', $project->organization_id)
                ->whereIn('id', $snapshotMemberIds)
                ->with('user')
                ->get()
                ->keyBy('id');

            // Target state of every line, with members that no longer exist turned into role lines
            $targets = [];
            foreach ($snapshot as $line) {
                if ($line['member_id'] !== null && ! $members->has($line['member_id'])) {
                    $line['role_label'] ??= self::FORMER_MEMBER_ROLE_LABEL;
                    $line['member_id'] = null;
                }
                $targets[$line['id']] = $line;
            }

            // 1. Lines that are not in the snapshot are removed
            foreach ($current as $id => $line) {
                if (! array_key_exists((string) $id, $targets)) {
                    $line->delete();
                    $current->forget($id);
                }
            }

            // 2. A line that keeps a person another line gets back gives that person up first (one line per person and project)
            $targetMemberIds = [];
            foreach ($targets as $id => $target) {
                if ($target['member_id'] !== null) {
                    $targetMemberIds[$target['member_id']] = $id;
                }
            }
            foreach ($current as $id => $line) {
                $memberId = $line->member_id;
                if ($memberId !== null && isset($targetMemberIds[$memberId]) && $targetMemberIds[$memberId] !== $id) {
                    $line->member_id = null;
                    $line->role_label ??= self::FORMER_MEMBER_ROLE_LABEL;
                    $line->save();
                }
            }

            // 3. Lines are updated or created with their old ID
            $newPersonLines = [];
            foreach ($targets as $id => $target) {
                $line = $current->get($id);
                if ($line === null) {
                    $line = new ProjectAllocation;
                    $line->id = (string) $id;
                    $line->organization_id = $project->organization_id;
                    $line->project_id = $project->getKey();
                }
                if ($target['member_id'] !== null && ($line->member_id !== $target['member_id'] || ! $line->exists)) {
                    $newPersonLines[] = $target['member_id'];
                }
                $line->member_id = $target['member_id'];
                $line->role_label = $target['role_label'];
                $line->is_tentative = $target['is_tentative'];
                $line->note = $target['note'];
                $line->sort_order = $target['sort_order'];
                $line->save();
            }

            // 4. A person who gets a line back becomes a member of the project again, like when adding a line
            foreach ($newPersonLines as $memberId) {
                $member = $members->get($memberId);
                if ($member !== null) {
                    $this->allocationService->ensureProjectMember($project, $member);
                }
            }

            // 5. Weeks of all lines are replaced with the weeks of the snapshot
            $lineIds = array_map('strval', array_keys($targets));
            if (count($lineIds) > 0) {
                AllocationWeek::query()->whereIn('allocation_id', $lineIds)->delete();
            }
            $now = Carbon::now()->toDateTimeString();
            $rows = [];
            foreach ($targets as $id => $target) {
                foreach ($target['weeks'] as $weekKey => $seconds) {
                    if ($seconds <= 0) {
                        continue;
                    }
                    $rows[] = [
                        'id' => (string) Uuid::uuid4(),
                        'allocation_id' => (string) $id,
                        'week_start' => (string) $weekKey,
                        'seconds' => $seconds,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
                AllocationWeek::query()->insert($chunk);
            }

            return $version;
        });
    }

    /**
     * The version with the highest number, null if the plan was never approved.
     */
    public function latestVersion(Project $project): ?PlanVersion
    {
        return PlanVersion::query()
            ->whereBelongsTo($project, 'project')
            ->orderByDesc('number')
            ->first();
    }

    /**
     * The version saved before the given one, null for the baseline.
     */
    public function previousVersion(PlanVersion $version): ?PlanVersion
    {
        return PlanVersion::query()
            ->where('project_id', '=', $version->project_id)
            ->where('number', '<', $version->number)
            ->orderByDesc('number')
            ->first();
    }

    /**
     * Differences between the live plan and the latest version, null if the plan was never approved.
     * Needs 3 queries.
     */
    public function unsavedChanges(Project $project): ?PlanDiffDto
    {
        $latest = $this->latestVersion($project);
        if ($latest === null) {
            return null;
        }

        return $this->diff($this->snapshot($latest), $this->snapshotOf($project));
    }

    /**
     * The live plan of the project in the snapshot format. Needs 2 queries.
     *
     * @return list<SnapshotLine>
     */
    public function snapshotOf(Project $project): array
    {
        return $this->snapshotOfLines($this->linesForSnapshot($project, false));
    }

    /**
     * Lines in the snapshot format, sorted by the given order. Uses the loaded weeks of the lines.
     *
     * @param  iterable<ProjectAllocation>  $lines  With weeks loaded
     * @return list<SnapshotLine>
     */
    public function snapshotOfLines(iterable $lines): array
    {
        $snapshot = [];
        foreach ($lines as $line) {
            $weeks = [];
            foreach ($line->weeks as $week) {
                /** @var AllocationWeek $week */
                if ($week->seconds > 0) {
                    $weeks[$week->week_start->format(WeekService::DATE_FORMAT)] = $week->seconds;
                }
            }
            ksort($weeks);
            $snapshot[] = [
                'id' => $line->id,
                'member_id' => $line->member_id,
                'role_label' => $line->role_label,
                'is_tentative' => $line->is_tentative,
                'note' => $line->note,
                'sort_order' => $line->sort_order,
                'weeks' => $weeks,
            ];
        }

        return $snapshot;
    }

    /**
     * Snapshot of a saved version, normalized (types and sorted weeks).
     *
     * @return list<SnapshotLine>
     */
    public function snapshot(PlanVersion $version): array
    {
        $snapshot = [];
        foreach ($version->snapshot as $line) {
            $weeks = [];
            foreach ($line['weeks'] as $weekKey => $seconds) {
                $weeks[(string) $weekKey] = (int) $seconds;
            }
            ksort($weeks);
            $snapshot[] = [
                'id' => (string) $line['id'],
                'member_id' => $line['member_id'] === null ? null : (string) $line['member_id'],
                'role_label' => $line['role_label'] === null ? null : (string) $line['role_label'],
                'is_tentative' => (bool) $line['is_tentative'],
                'note' => $line['note'] === null ? null : (string) $line['note'],
                'sort_order' => (int) $line['sort_order'],
                'weeks' => $weeks,
            ];
        }

        return $snapshot;
    }

    /**
     * Differences from an older to a newer snapshot. Lines are matched by ID. A line counts as changed when its member,
     * role, tentative flag, note or any week differs; the sort order does not count.
     *
     * @param  list<SnapshotLine>  $before  Older snapshot (an empty list for "no plan")
     * @param  list<SnapshotLine>  $after  Newer snapshot
     */
    public function diff(array $before, array $after): PlanDiffDto
    {
        $beforeById = [];
        $totalBefore = 0;
        foreach ($before as $line) {
            $beforeById[$line['id']] = $line;
            $totalBefore += array_sum($line['weeks']);
        }
        $afterIds = [];
        $totalAfter = 0;

        $lines = [];
        $added = 0;
        $removed = 0;
        $changed = 0;
        foreach ($after as $line) {
            $afterIds[$line['id']] = true;
            $secondsAfter = array_sum($line['weeks']);
            $totalAfter += $secondsAfter;
            $old = $beforeById[$line['id']] ?? null;
            if ($old === null) {
                $added++;
                $lines[] = new PlanLineDiffDto(
                    $line['id'],
                    PlanLineDiffDto::ADDED,
                    null,
                    $line,
                    [...self::COMPARED_FIELDS, 'weeks'],
                    0,
                    $secondsAfter,
                    $this->weekDeltas([], $line['weeks']),
                );

                continue;
            }

            $changedFields = [];
            foreach (self::COMPARED_FIELDS as $field) {
                if ($old[$field] !== $line[$field]) {
                    $changedFields[] = $field;
                }
            }
            $weekDeltas = $this->weekDeltas($old['weeks'], $line['weeks']);
            if (count($weekDeltas) > 0) {
                $changedFields[] = 'weeks';
            }
            if (count($changedFields) === 0) {
                continue;
            }
            $changed++;
            $lines[] = new PlanLineDiffDto(
                $line['id'],
                PlanLineDiffDto::CHANGED,
                $old,
                $line,
                $changedFields,
                array_sum($old['weeks']),
                $secondsAfter,
                $weekDeltas,
            );
        }

        foreach ($before as $line) {
            if (isset($afterIds[$line['id']])) {
                continue;
            }
            $removed++;
            $lines[] = new PlanLineDiffDto(
                $line['id'],
                PlanLineDiffDto::REMOVED,
                $line,
                null,
                [...self::COMPARED_FIELDS, 'weeks'],
                array_sum($line['weeks']),
                0,
                $this->weekDeltas($line['weeks'], []),
            );
        }

        return new PlanDiffDto($lines, $added, $removed, $changed, $totalBefore, $totalAfter);
    }

    /**
     * @param  array<string, int>  $before
     * @param  array<string, int>  $after
     * @return array<string, int> Newer minus older seconds per week, sorted by week, weeks without change left out
     */
    private function weekDeltas(array $before, array $after): array
    {
        $deltas = [];
        foreach ($after as $weekKey => $seconds) {
            $deltas[(string) $weekKey] = $seconds - ($before[$weekKey] ?? 0);
        }
        foreach ($before as $weekKey => $seconds) {
            if (! array_key_exists($weekKey, $after)) {
                $deltas[(string) $weekKey] = -$seconds;
            }
        }
        $deltas = array_filter($deltas, fn (int $delta): bool => $delta !== 0);
        ksort($deltas);

        return $deltas;
    }

    /**
     * Saves a version of the live plan with cached totals.
     *
     * @param  Collection<int, ProjectAllocation>|null  $lines  Lines with weeks and member, loaded if null
     */
    private function createVersion(
        Project $project,
        Member $by,
        int $number,
        PlanVersionKind $kind,
        ?string $reason,
        ClientSignoff $clientSignoff,
        ?Collection $lines = null,
    ): PlanVersion {
        $lines ??= $this->linesForSnapshot($project);
        $totals = $this->totals($project, $lines);

        $version = new PlanVersion;
        $version->organization_id = $project->organization_id;
        $version->project_id = $project->getKey();
        $version->number = $number;
        $version->kind = $kind;
        $version->reason = $reason;
        $version->client_signoff = $clientSignoff;
        $version->snapshot = $this->snapshotOfLines($lines);
        $version->total_seconds = $totals['seconds'];
        $version->total_billable = $totals['billable'];
        $version->total_cost = $totals['cost'];
        $version->created_by_member_id = $by->getKey();
        $version->save();

        return $version;
    }

    /**
     * Planned seconds, billable amount and cost of the lines, with the rates of the plan (see PlanLineResource).
     * A money total is null when no line has a rate for it (e.g. the project is not billable).
     *
     * @param  Collection<int, ProjectAllocation>  $lines  With weeks and member loaded
     * @return array{seconds: int, billable: int|null, cost: int|null}
     */
    private function totals(Project $project, Collection $lines): array
    {
        $billRates = $this->allocationService->billRates($project->organization, $project, $lines);
        $seconds = 0;
        $billable = null;
        $cost = null;
        foreach ($lines as $line) {
            $lineSeconds = (int) $line->weeks->sum('seconds');
            $seconds += $lineSeconds;
            $billRate = $billRates[$line->getKey()] ?? null;
            if ($billRate !== null) {
                $billable = ($billable ?? 0) + (int) round($lineSeconds * $billRate / 3600);
            }
            $costRate = $line->member?->cost_rate;
            if ($costRate !== null) {
                $cost = ($cost ?? 0) + (int) round($lineSeconds * $costRate / 3600);
            }
        }

        return ['seconds' => $seconds, 'billable' => $billable, 'cost' => $cost];
    }

    /**
     * Lines of the project with their weeks, sorted like in the plan.
     *
     * @return Collection<int, ProjectAllocation>
     */
    private function linesForSnapshot(Project $project, bool $withMember = true): Collection
    {
        return ProjectAllocation::query()
            ->whereBelongsTo($project, 'project')
            ->with($withMember ? ['weeks', 'member'] : ['weeks'])
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Locks the project row, so versions of the same project are saved one after the other,
     * and refreshes the plan fields of the given model.
     */
    private function lockProject(Project $project): void
    {
        $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
        $project->plan_status = $locked->plan_status;
        $project->approved_at = $locked->approved_at;
        $project->syncOriginalAttributes(['plan_status', 'approved_at']);
    }
}
