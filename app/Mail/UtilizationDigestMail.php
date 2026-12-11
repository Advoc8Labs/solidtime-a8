<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use App\Service\Dto\Utilization\UtilizationDigestDto;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Weekly utilization digest for owners and admins of an organization (U-D11).
 */
class UtilizationDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    public UtilizationDigestDto $digest;

    public User $user;

    public function __construct(UtilizationDigestDto $digest, User $user)
    {
        $this->digest = $digest;
        $this->user = $user;
    }

    /**
     * Build the message.
     */
    public function build(): self
    {
        $digest = $this->digest;

        $people = [];
        foreach ($digest->people as $person) {
            $people[] = [
                'name' => $this->cell($person->name),
                'billable' => $this->hours($person->billableSeconds),
                'capacity' => $this->hours($person->capacitySeconds),
                'utilization' => $this->percent($person->utilization),
                'target' => $this->percent($person->target),
                'variance' => $person->variance !== null ? sprintf('%+d', $person->variance) : '–',
            ];
        }
        $underTarget = [];
        foreach ($digest->underTarget as $person) {
            $underTarget[] = $this->cell($person->name).': '.$this->percent($person->utilization).' utilized, target '.$this->percent($person->target);
        }
        $bench = [];
        foreach ($digest->bench as $person) {
            $bench[] = $this->cell($person->name).': '.$this->hours($person->plannedBillableSeconds).' billable planned of '
                .$this->hours($person->capacitySeconds).' capacity ('.$this->percent($person->plannedUtilization).', target '.$this->percent($person->target).')';
        }
        $caps = [];
        foreach ($digest->caps as $cap) {
            $caps[] = $this->cell($cap->name).': '.$this->hours($cap->usedSeconds).' of '.$this->hours($cap->capSeconds)
                .' per '.($cap->period === 'month' ? 'month' : 'contract').' ('.$cap->usedPercent.'%'.($cap->isOver ? ', over the cap' : '').')';
        }

        return $this->markdown('emails.utilization-digest', [
            'organizationName' => $digest->organizationName,
            'weekLabel' => $this->dateRange($digest->weekStart, $digest->weekEnd),
            'benchLabel' => $this->dateRange($digest->benchStart, $digest->benchEnd),
            'monthLabel' => Carbon::parse($digest->month.'-01', 'UTC')->format('F Y'),
            'teamUtilization' => $this->percent($digest->teamUtilization),
            'teamTarget' => $this->percent($digest->teamTarget),
            'teamBillable' => $this->hours($digest->teamBillableSeconds),
            'teamCapacity' => $this->hours($digest->teamCapacitySeconds),
            'people' => $people,
            'underTarget' => $underTarget,
            'bench' => $bench,
            'caps' => $caps,
            'reportUrl' => URL::to('/reporting/utilization'),
        ])->subject(__('Weekly utilization for :organization: :week', [
            'organization' => $digest->organizationName,
            'week' => $this->dateRange($digest->weekStart, $digest->weekEnd),
        ]));
    }

    private function hours(int $seconds): string
    {
        return number_format($seconds / 3600, 1).' h';
    }

    private function percent(?int $percent): string
    {
        return $percent !== null ? $percent.'%' : '–';
    }

    private function dateRange(string $from, string $to): string
    {
        return Carbon::parse($from, 'UTC')->format('M j').' – '.Carbon::parse($to, 'UTC')->format('M j, Y');
    }

    /**
     * Text that is safe inside a markdown table cell or list item.
     */
    private function cell(string $text): string
    {
        return str_replace(['|', "\n", "\r"], ['/', ' ', ' '], $text);
    }
}
