<?php

declare(strict_types=1);

namespace App\Filament\Resources\MemberSettingsResource\Pages;

use App\Filament\Resources\MemberSettingsResource;
use Filament\Resources\Pages\ListRecords;

class ListMemberSettings extends ListRecords
{
    protected static string $resource = MemberSettingsResource::class;

    public function getSubheading(): ?string
    {
        return 'Edit a cell to save it, or select rows and use "Set fields for selected". Capacity is in hours per week, rates in the organization\'s currency per hour.';
    }
}
