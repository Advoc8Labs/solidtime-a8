<?php

declare(strict_types=1);

namespace App\Console\Commands\Utilization;

use App\Enums\Role;
use App\Mail\UtilizationDigestMail;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Models\UtilizationDigestDelivery;
use App\Service\Utilization\UtilizationDigestService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Weekly utilization digest (U-D11). Scheduled every hour: an organization gets its digest in the first run on monday
 * from 08:00 on in the organization timezone. A run that was missed at 08:xx is caught up later that monday.
 *
 * Idempotent (A8): before queuing any email the command claims the week in utilization_digest_deliveries, which has a
 * unique key on (organization_id, period_start). A repeated, manual (--force) or concurrent run finds the week claimed
 * and sends nothing. A claim is released again only if queuing the emails fails, so the next run retries.
 */
class UtilizationSendDigestCommand extends Command
{
    /** Local hour (on mondays) from which the digest is sent */
    public const int SEND_HOUR = 8;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'utilization:send-digest'.
        ' { --force : Send to every organization with the digest turned on, whatever its local time (never twice for one week) }'.
        ' { --dry-run : Do not send emails, just output what would happen }';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sends the weekly utilization email to owners and admins of organizations that turned it on, on mondays at 08:00 in the organization timezone.';

    public function handle(UtilizationDigestService $digestService): int
    {
        $this->comment('Sending weekly utilization emails...');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->comment('Running in dry-run mode. No emails will be sent.');
        }

        $sentMails = 0;
        Organization::query()
            ->where('utilization_digest_enabled', '=', true)
            ->orderBy('created_at', 'asc')
            ->chunk(100, function (Collection $organizations) use ($digestService, $force, $dryRun, &$sentMails): void {
                /** @var Collection<int, Organization> $organizations */
                foreach ($organizations as $organization) {
                    $sentMails += $this->sendDigest($organization, $digestService, $force, $dryRun);
                }
            });

        $this->comment('Finished sending '.$sentMails.' weekly utilization emails...');

        return self::SUCCESS;
    }

    /**
     * Sends the digest of one organization, unless it is not due or was already sent this week.
     *
     * @return int Emails queued (or that would be queued in a dry run)
     */
    private function sendDigest(Organization $organization, UtilizationDigestService $digestService, bool $force, bool $dryRun): int
    {
        $today = Carbon::now($organization->timezone);
        if (! $force && ! ($today->isMonday() && $today->hour >= self::SEND_HOUR)) {
            return 0;
        }
        $periodStart = $today->copy()->startOfWeek(Carbon::MONDAY)->toDateString();

        if ($this->alreadySent($organization, $periodStart)) {
            $this->info('Already sent for organization "'.$organization->name.'" ('.$organization->getKey().') in the week of '.$periodStart);

            return 0;
        }

        $recipients = $this->recipients($organization);
        $viewer = $recipients->first();
        if ($viewer === null) {
            return 0;
        }

        $digest = $digestService->digest($organization, $viewer, $today);
        $recipientCount = $digest->isEmpty() ? 0 : $recipients->count();
        if (! $dryRun && ! $this->claim($organization, $periodStart, $recipientCount)) {
            // Another run claimed the week in the meantime
            return 0;
        }

        if ($digest->isEmpty()) {
            $this->info('Nothing to report for organization "'.$organization->name.'" ('.$organization->getKey().')');

            return 0;
        }

        try {
            foreach ($recipients as $recipient) {
                $user = $recipient->user;
                $this->info('Sending weekly utilization email to user "'.$user->email.'" ('.$user->getKey().') for organization '.$organization->getKey());
                if (! $dryRun) {
                    Mail::to($user->email)
                        ->queue(new UtilizationDigestMail($digest, $user));
                }
            }
        } catch (Throwable $exception) {
            // Release the week so the next run retries; emails already queued may go out twice in that case
            UtilizationDigestDelivery::query()
                ->whereBelongsTo($organization, 'organization')
                ->whereDate('period_start', '=', $periodStart)
                ->delete();

            throw $exception;
        }

        return $recipients->count();
    }

    private function alreadySent(Organization $organization, string $periodStart): bool
    {
        return UtilizationDigestDelivery::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereDate('period_start', '=', $periodStart)
            ->exists();
    }

    /**
     * Claims the week for the organization. False if it was already claimed, also by a concurrent run.
     */
    private function claim(Organization $organization, string $periodStart, int $recipientCount): bool
    {
        $inserted = UtilizationDigestDelivery::query()->insertOrIgnore([
            'id' => (new UtilizationDigestDelivery)->newUniqueId(),
            'organization_id' => $organization->getKey(),
            'period_start' => $periodStart,
            'sent_at' => Carbon::now(),
            'recipient_count' => $recipientCount,
        ]);

        return $inserted === 1;
    }

    /**
     * Owners and admins of the organization that are real users, owners first.
     *
     * @return Collection<int, Member>
     */
    private function recipients(Organization $organization): Collection
    {
        return Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('role', [Role::Owner->value, Role::Admin->value])
            ->whereHas('user', function (Builder|Relation $query): void {
                /** @var Builder<User> $query */
                $query->where('is_placeholder', '=', false);
            })
            ->with('user')
            ->orderByRaw('case when role = ? then 0 else 1 end', [Role::Owner->value])
            ->orderBy('created_at', 'asc')
            ->get();
    }
}
