<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\EmploymentType;
use App\Filament\Resources\MemberSettingsResource\Pages\ListMemberSettings;
use App\Models\Member;
use App\Service\MemberSettingsService;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * A8: spreadsheet-style table to fill in the resourcing and utilization settings of members quickly: edit a cell and
 * it saves, or select rows and set a field for all of them. Hours and money are shown in hours and in the currency
 * of the organization; they are stored in seconds and cents. Saves go through MemberSettingsService, so a changed
 * billable rate also updates the member's time entries.
 */
class MemberSettingsResource extends Resource
{
    protected static ?string $model = Member::class;

    protected static ?string $slug = 'member-settings';

    protected static ?string $modelLabel = 'member settings';

    protected static ?string $pluralModelLabel = 'Member settings';

    protected static ?string $navigationLabel = 'Member settings';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static string|\UnitEnum|null $navigationGroup = 'Users';

    protected static ?int $navigationSort = 3;

    /** @var array<string, array<string, string>> Approver options per organization, for one request */
    private static array $approverOptions = [];

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'organization']))
            ->columns([
                TextColumn::make('user.name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('organization.name')
                    ->label('Organization')
                    ->toggleable(),
                TextColumn::make('role')
                    ->toggleable(isToggledHiddenByDefault: true),
                SelectColumn::make('employment_type')
                    ->label('Type')
                    ->options(self::employmentTypeOptions())
                    ->selectablePlaceholder(false)
                    ->rules(['required'])
                    ->updateStateUsing(fn (Member $record, ?string $state): mixed => self::save($record, 'employment_type', $state ?? EmploymentType::Fte->value)),
                TextInputColumn::make('department')
                    ->label('Department')
                    ->rules(['nullable', 'string', 'max:255'])
                    ->sortable()
                    ->updateStateUsing(fn (Member $record, ?string $state): mixed => self::save($record, 'department', $state)),
                TextInputColumn::make('weekly_capacity')
                    ->label('Capacity (h/week)')
                    ->type('number')
                    ->inputMode('decimal')
                    ->rules(['nullable', 'numeric', 'min:0', 'max:168'])
                    ->state(fn (Member $record): ?string => self::hoursOf($record->weekly_capacity))
                    ->updateStateUsing(fn (Member $record, mixed $state): mixed => self::save($record, 'weekly_capacity', self::secondsOf($state))),
                TextInputColumn::make('utilization_target')
                    ->label('Target %')
                    ->type('number')
                    ->rules(['nullable', 'integer', 'min:0', 'max:200'])
                    ->updateStateUsing(fn (Member $record, mixed $state): mixed => self::save($record, 'utilization_target', $state !== null ? (int) $state : null)),
                TextInputColumn::make('billable_rate')
                    ->label('Billable rate /h')
                    ->type('number')
                    ->inputMode('decimal')
                    ->rules(['nullable', 'numeric', 'min:0', 'max:21474836'])
                    ->state(fn (Member $record): ?string => self::moneyOf($record->billable_rate))
                    ->updateStateUsing(fn (Member $record, mixed $state): mixed => self::save($record, 'billable_rate', self::centsOf($state))),
                TextInputColumn::make('cost_rate')
                    ->label('Cost rate /h')
                    ->type('number')
                    ->inputMode('decimal')
                    ->rules(['nullable', 'numeric', 'min:0', 'max:21474836'])
                    ->state(fn (Member $record): ?string => self::moneyOf($record->cost_rate))
                    ->updateStateUsing(fn (Member $record, mixed $state): mixed => self::save($record, 'cost_rate', self::centsOf($state))),
                SelectColumn::make('timesheet_approver_member_id')
                    ->label('Approver')
                    ->options(fn (Member $record): array => self::approverOptions($record))
                    ->rules(fn (Member $record): array => ['nullable', 'uuid', 'in:'.implode(',', array_keys(self::approverOptions($record)))])
                    ->updateStateUsing(fn (Member $record, ?string $state): mixed => self::save($record, 'timesheet_approver_member_id', $state)),
            ])
            ->filters([
                SelectFilter::make('organization')
                    ->label('Organization')
                    ->relationship('organization', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('department')
                    ->label('Department')
                    ->options(fn (): array => Member::query()
                        ->whereNotNull('department')
                        ->distinct()
                        ->orderBy('department')
                        ->pluck('department', 'department')
                        ->all()),
                SelectFilter::make('employment_type')
                    ->label('Type')
                    ->options(self::employmentTypeOptions()),
                Filter::make('missing_settings')
                    ->label('Missing settings')
                    ->query(fn (Builder $query): Builder => self::withMissingSettings($query)),
                Filter::make('hide_placeholders')
                    ->label('Hide placeholders')
                    ->default()
                    ->query(fn (Builder $query): Builder => self::withoutPlaceholders($query)),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('set_fields')
                        ->label('Set fields for selected')
                        ->icon('heroicon-o-pencil-square')
                        ->modalDescription('Only the fields you fill in are changed. To clear a field, edit it in the table.')
                        ->schema([
                            Select::make('employment_type')
                                ->label('Type')
                                ->options(self::employmentTypeOptions()),
                            TextInput::make('department')
                                ->label('Department')
                                ->maxLength(255),
                            TextInput::make('weekly_capacity')
                                ->label('Capacity (hours per week)')
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(168),
                            TextInput::make('utilization_target')
                                ->label('Utilization target (%)')
                                ->integer()
                                ->minValue(0)
                                ->maxValue(200),
                            TextInput::make('billable_rate')
                                ->label('Billable rate per hour')
                                ->numeric()
                                ->minValue(0),
                            TextInput::make('cost_rate')
                                ->label('Cost rate per hour')
                                ->numeric()
                                ->minValue(0),
                            Select::make('timesheet_approver_member_id')
                                ->label('Approver')
                                ->helperText('Only set for selected people in the same organization as the approver.')
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search): array => Member::query()
                                    ->whereHas('user', fn (Builder $query): Builder => $query->where('name', 'ilike', '%'.$search.'%'))
                                    ->with(['user', 'organization'])
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(fn (Member $member): array => [$member->getKey() => $member->user->name.' ('.$member->organization->name.')'])
                                    ->all())
                                ->getOptionLabelUsing(fn (?string $value): ?string => $value !== null ? Member::query()->with('user')->find($value)?->user->name : null),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            self::bulkSave($records, $data);
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    private static function withoutPlaceholders(Builder $query): Builder
    {
        return $query->where('role', '!=', 'placeholder');
    }

    /**
     * Members with at least one of the settings of this table empty.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    private static function withMissingSettings(Builder $query): Builder
    {
        return $query->where(function (Builder $builder): void {
            $builder->whereNull('department')
                ->orWhereNull('weekly_capacity')
                ->orWhereNull('utilization_target')
                ->orWhereNull('billable_rate')
                ->orWhereNull('cost_rate')
                ->orWhereNull('timesheet_approver_member_id');
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMemberSettings::route('/'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function employmentTypeOptions(): array
    {
        $options = [];
        foreach (EmploymentType::cases() as $type) {
            $options[$type->value] = match ($type) {
                EmploymentType::Fte => 'FTE',
                default => ucfirst($type->value),
            };
        }

        return $options;
    }

    /**
     * Other members of the member's organization, by name.
     *
     * @return array<string, string>
     */
    public static function approverOptions(Member $record): array
    {
        $organizationId = $record->organization_id;
        if (! isset(self::$approverOptions[$organizationId])) {
            self::$approverOptions[$organizationId] = Member::query()
                ->where('organization_id', '=', $organizationId)
                ->whereHas('user', fn (Builder $user): Builder => $user->where('is_placeholder', '=', false))
                ->with('user')
                ->get()
                ->sortBy(fn (Member $member): string => mb_strtolower($member->user->name))
                ->mapWithKeys(fn (Member $member): array => [$member->getKey() => $member->user->name])
                ->all();
        }
        $options = self::$approverOptions[$organizationId];
        unset($options[$record->getKey()]);

        return $options;
    }

    /**
     * Applies the "Set fields for selected" form: only filled-in fields change. An approver is only set for members of
     * its organization, never for the approver itself.
     *
     * @param  Collection<int, Member>  $records
     * @param  array<string, mixed>  $data
     */
    public static function bulkSave(Collection $records, array $data): void
    {
        $changes = [];
        if (filled($data['employment_type'] ?? null)) {
            $changes['employment_type'] = EmploymentType::from((string) $data['employment_type']);
        }
        if (filled($data['department'] ?? null)) {
            $changes['department'] = (string) $data['department'];
        }
        if (filled($data['weekly_capacity'] ?? null)) {
            $changes['weekly_capacity'] = self::secondsOf($data['weekly_capacity']);
        }
        if (filled($data['utilization_target'] ?? null)) {
            $changes['utilization_target'] = (int) $data['utilization_target'];
        }
        if (filled($data['billable_rate'] ?? null)) {
            $changes['billable_rate'] = self::centsOf($data['billable_rate']);
        }
        if (filled($data['cost_rate'] ?? null)) {
            $changes['cost_rate'] = self::centsOf($data['cost_rate']);
        }
        $approver = filled($data['timesheet_approver_member_id'] ?? null) ? Member::query()->find((string) $data['timesheet_approver_member_id']) : null;

        $byMember = [];
        $skippedApprover = 0;
        foreach ($records as $record) {
            $memberChanges = $changes;
            if ($approver !== null) {
                if ($approver->organization_id === $record->organization_id && $approver->getKey() !== $record->getKey()) {
                    $memberChanges['timesheet_approver_member_id'] = $approver->getKey();
                } else {
                    $skippedApprover++;
                }
            }
            if (count($memberChanges) > 0) {
                $byMember[$record->getKey()] = $memberChanges;
            }
        }

        $changed = app(MemberSettingsService::class)->applyMany($records, $byMember);

        $notification = Notification::make()
            ->title($changed.' '.($changed === 1 ? 'member' : 'members').' updated')
            ->success();
        if ($skippedApprover > 0) {
            $notification->body('The approver was not set for '.$skippedApprover.' of them (other organization, or the approver itself).');
        }
        $notification->send();
    }

    /**
     * Saves one field of one member. Returns the new value of the cell.
     */
    private static function save(Member $record, string $field, mixed $value): mixed
    {
        /** @var array<string, mixed> $changes */
        $changes = [$field => $value];
        app(MemberSettingsService::class)->apply($record, $changes);

        return $value;
    }

    public static function hoursOf(?int $seconds): ?string
    {
        return $seconds === null ? null : rtrim(rtrim(number_format($seconds / 3600, 2, '.', ''), '0'), '.');
    }

    public static function secondsOf(mixed $hours): ?int
    {
        return $hours === null || $hours === '' ? null : (int) round(((float) $hours) * 3600);
    }

    public static function moneyOf(?int $cents): ?string
    {
        return $cents === null ? null : number_format($cents / 100, 2, '.', '');
    }

    public static function centsOf(mixed $amount): ?int
    {
        return $amount === null || $amount === '' ? null : (int) round(((float) $amount) * 100);
    }
}
