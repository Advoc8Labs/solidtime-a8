<?php

declare(strict_types=1);

namespace App\Console\Commands\Timesheet;

use App\Enums\TimesheetDayStatus;
use App\Enums\Weekday;
use App\Models\Member;
use App\Models\TimesheetDay;
use App\Notifications\Timesheet\TimesheetApprovalReminderNotification;
use App\Notifications\Timesheet\TimesheetSubmitReminderNotification;
use App\Service\Timesheet\TimesheetService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Runs every hour. Reminders go out at a fixed local time of each user, so every reminder is sent once:
 * - Friday 16:00: members with an approver whose working days of this week (up to today) are not submitted yet
 * - Monday 09:00: members with an approver whose working days of last week are not submitted yet
 * - Monday 09:00: approvers with submitted days waiting for their review
 */
class TimesheetSendRemindersCommand extends Command
{
    public const int FRIDAY_HOUR = 16;

    public const int MONDAY_HOUR = 9;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'timesheet:send-reminders '.
        ' { --dry-run : Do not send anything, just output what would happen }';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reminds members to submit their timesheet and approvers to review submitted days.';

    public function handle(TimesheetService $timesheetService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $submitReminders = 0;
        $approvalReminders = 0;

        Member::query()
            ->whereNotNull('timesheet_approver_member_id')
            ->with('user')
            ->chunkById(200, function ($members) use ($timesheetService, $dryRun, &$submitReminders): void {
                /** @var Member $member */
                foreach ($members as $member) {
                    if ($member->user->is_placeholder) {
                        continue;
                    }
                    $dates = $this->unsubmittedDates($member, $timesheetService);
                    if ($dates === []) {
                        continue;
                    }
                    $this->line('Submit reminder: '.$member->user->email.' ('.implode(', ', $dates).')');
                    $submitReminders++;
                    if (! $dryRun) {
                        $member->user->notify(new TimesheetSubmitReminderNotification($member->organization_id, $dates));
                    }
                }
            });

        $approverIds = Member::query()
            ->whereNotNull('timesheet_approver_member_id')
            ->distinct()
            ->pluck('timesheet_approver_member_id');
        Member::query()
            ->whereIn('id', $approverIds)
            ->with('user')
            ->chunkById(200, function ($approvers) use ($timesheetService, $dryRun, &$approvalReminders): void {
                /** @var Member $approver */
                foreach ($approvers as $approver) {
                    if ($approver->user->is_placeholder) {
                        continue;
                    }
                    $local = Carbon::now($timesheetService->timezone($approver));
                    if (! $local->isMonday() || $local->hour !== self::MONDAY_HOUR) {
                        continue;
                    }
                    $pending = TimesheetDay::query()
                        ->where('organization_id', $approver->organization_id)
                        ->where('status', TimesheetDayStatus::Submitted->value)
                        ->where('member_id', '!=', $approver->getKey())
                        ->whereHas('member', fn ($query) => $query->where('timesheet_approver_member_id', $approver->getKey()))
                        ->get(['member_id']);
                    if ($pending->isEmpty()) {
                        continue;
                    }
                    $this->line('Approval reminder: '.$approver->user->email.' ('.$pending->count().' days)');
                    $approvalReminders++;
                    if (! $dryRun) {
                        $approver->user->notify(new TimesheetApprovalReminderNotification(
                            $approver->organization_id,
                            $pending->count(),
                            $pending->pluck('member_id')->unique()->count(),
                        ));
                    }
                }
            });

        $this->comment('Submit reminders: '.$submitReminders.', approval reminders: '.$approvalReminders);

        return self::SUCCESS;
    }

    /**
     * The working days to remind the member about, if this hour is a reminder hour in their timezone
     *
     * @return array<int, string>
     */
    private function unsubmittedDates(Member $member, TimesheetService $timesheetService): array
    {
        $local = Carbon::now($timesheetService->timezone($member));
        if ($local->isFriday() && $local->hour === self::FRIDAY_HOUR) {
            $weekStart = $local->copy()->startOfWeek(Carbon::MONDAY);
            $until = $local->copy()->startOfDay();
        } elseif ($local->isMonday() && $local->hour === self::MONDAY_HOUR) {
            $weekStart = $local->copy()->subWeek()->startOfWeek(Carbon::MONDAY);
            $until = $weekStart->copy()->addDays(6);
        } else {
            return [];
        }

        $workingDays = array_map(fn (Weekday $day): int => $day->carbonWeekDay(), $member->effectiveWorkingDays());
        $dates = [];
        for ($day = $weekStart->copy(); $day->lte($until); $day->addDay()) {
            if (in_array($day->dayOfWeek, $workingDays, true)) {
                $dates[] = $day->toDateString();
            }
        }
        if ($dates === []) {
            return [];
        }

        $done = TimesheetDay::query()
            ->where('member_id', $member->getKey())
            ->whereIn('date', $dates)
            ->whereIn('status', [TimesheetDayStatus::Submitted->value, TimesheetDayStatus::Approved->value])
            ->pluck('date')
            ->map(fn ($date): string => Carbon::parse($date)->toDateString())
            ->all();

        return array_values(array_diff($dates, $done));
    }
}
