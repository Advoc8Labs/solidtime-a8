<?php

declare(strict_types=1);

namespace App\Console\Commands\Utilization;

use App\Enums\Role;
use App\Mail\UtilizationDigestMail;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Service\TimezoneService;
use App\Service\Utilization\UtilizationDigestService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Weekly utilization digest (U-D11). Scheduled every hour: an organization gets its digest in the hour in which it is
 * monday 08:xx in the timezone of its owner (organizations have no timezone of their own).
 */
class UtilizationSendDigestCommand extends Command
{
    /** Local hour (on mondays) in which the digest is sent */
    public const int SEND_HOUR = 8;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'utilization:send-digest'.
        ' { --force : Send to every organization with the digest turned on, whatever its local time }'.
        ' { --dry-run : Do not send emails, just output what would happen }';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sends the weekly utilization email to owners and admins of organizations that turned it on, on mondays at 08:00 in the organization timezone.';

    public function handle(UtilizationDigestService $digestService, TimezoneService $timezoneService): int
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
            ->with('owner')
            ->orderBy('created_at', 'asc')
            ->chunk(100, function (Collection $organizations) use ($digestService, $timezoneService, $force, $dryRun, &$sentMails): void {
                /** @var Collection<int, Organization> $organizations */
                foreach ($organizations as $organization) {
                    $today = Carbon::now($timezoneService->getTimezoneFromUser($organization->owner));
                    if (! $force && ! ($today->isMonday() && $today->hour === self::SEND_HOUR)) {
                        continue;
                    }

                    $recipients = $this->recipients($organization);
                    $viewer = $recipients->first();
                    if ($viewer === null) {
                        continue;
                    }

                    $digest = $digestService->digest($organization, $viewer, $today);
                    if ($digest->isEmpty()) {
                        $this->info('Nothing to report for organization "'.$organization->name.'" ('.$organization->getKey().')');

                        continue;
                    }

                    foreach ($recipients as $recipient) {
                        $user = $recipient->user;
                        $this->info('Sending weekly utilization email to user "'.$user->email.'" ('.$user->getKey().') for organization '.$organization->getKey());
                        $sentMails++;
                        if (! $dryRun) {
                            Mail::to($user->email)
                                ->queue(new UtilizationDigestMail($digest, $user));
                        }
                    }
                }
            });

        $this->comment('Finished sending '.$sentMails.' weekly utilization emails...');

        return self::SUCCESS;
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
