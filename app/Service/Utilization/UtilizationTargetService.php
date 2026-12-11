<?php

declare(strict_types=1);

namespace App\Service\Utilization;

use App\Enums\UtilizationTargetKind;
use App\Models\Member;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use App\Service\Dto\Utilization\UtilizationTargetDto;

/**
 * Resolves the billable utilization target of members (U-D4): the member's own target, then the organization default
 * for their job title, then for their department, then for their employment type, else no target.
 * Matching ignores case and surrounding whitespace.
 */
class UtilizationTargetService
{
    /**
     * Targets of many members with one query for the defaults of the organization.
     *
     * @param  iterable<Member>  $members
     * @return array<string, UtilizationTargetDto> Keyed by member ID
     */
    public function targetsFor(Organization $organization, iterable $members): array
    {
        $memberList = [];
        foreach ($members as $member) {
            $memberList[] = $member;
        }
        if (count($memberList) === 0) {
            return [];
        }

        $defaults = [];
        $rows = UtilizationTargetDefault::query()
            ->whereBelongsTo($organization, 'organization')
            ->get(['kind', 'value', 'target']);
        foreach ($rows as $row) {
            $defaults[$row->kind->value][$this->normalize($row->value)] = $row->target;
        }

        $result = [];
        foreach ($memberList as $member) {
            $result[$member->getKey()] = $this->resolve($member, $defaults);
        }

        return $result;
    }

    /**
     * @param  array<string, array<string, int>>  $defaults  Keyed by kind, then by normalized value
     */
    private function resolve(Member $member, array $defaults): UtilizationTargetDto
    {
        if ($member->utilization_target !== null) {
            return new UtilizationTargetDto($member->utilization_target, UtilizationTargetDto::SOURCE_MEMBER);
        }

        $candidates = [
            UtilizationTargetKind::JobTitle->value => $member->job_title,
            UtilizationTargetKind::Department->value => $member->department,
            UtilizationTargetKind::EmploymentType->value => $member->employment_type->value,
        ];
        foreach ($candidates as $kind => $value) {
            if ($value === null) {
                continue;
            }
            $key = $this->normalize($value);
            if ($key !== '' && isset($defaults[$kind][$key])) {
                return new UtilizationTargetDto($defaults[$kind][$key], $kind);
            }
        }

        return new UtilizationTargetDto(null, null);
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
