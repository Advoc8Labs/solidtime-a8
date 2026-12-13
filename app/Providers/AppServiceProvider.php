<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Client;
use App\Models\FailedJob;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Models\OrganizationInvitation;
use App\Models\Passport\Token;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TimesheetDay;
use App\Models\User;
use App\Models\UtilizationTargetDefault;
use App\Service\AuthenticationContract;
use App\Service\BillingContract;
use App\Service\IpLookup\IpLookupServiceContract;
use App\Service\IpLookup\NoIpLookupService;
use App\Service\PermissionStore;
use App\Service\TimeSuggestions\CalendarEventMatcher;
use App\Service\TimeSuggestions\HistoryCalendarEventMatcher;
use DateTimeInterface;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\SecuritySchemes\OAuthFlow;
use Filament\Schemas\Components\Section;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('local')) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        // Eloquent
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());
        Relation::enforceMorphMap([
            'client' => Client::class,
            'failed-job' => FailedJob::class,
            'member-leave' => MemberLeave::class,
            'membership' => Member::class,
            'organization' => Organization::class,
            'organization-holiday' => OrganizationHoliday::class,
            'organization-invitation' => OrganizationInvitation::class,
            'plan-version' => PlanVersion::class,
            'project' => Project::class,
            'project-allocation' => ProjectAllocation::class,
            'project-member' => ProjectMember::class,
            'tag' => Tag::class,
            'task' => Task::class,
            'time-entry' => TimeEntry::class,
            'timesheet-day' => TimesheetDay::class,
            'user' => User::class,
            'utilization-target-default' => UtilizationTargetDefault::class,
        ]);
        Model::unguard();

        // Mail: render user-provided values (e.g. names) as plain text instead of Markdown
        Markdown::withSecuredEncoding();

        // Filament
        Section::configureUsing(function (Section $section): void {
            $section->columns(1);
        }, null, true);
        Table::configureUsing(function (Table $table): void {
            $table->paginated([10, 25, 50, 100]);
        });

        // Scramble
        Scramble::extendOpenApi(function (OpenApi $openApi): void {
            $openApi->secure(
                SecurityScheme::oauth2()
                    ->flow('authorizationCode', function (OAuthFlow $flow): void {
                        $flow
                            ->authorizationUrl('https://solidtime.test/oauth/authorize');
                    })
            );
        });

        $this->app->scoped(PermissionStore::class, function (Application $app): PermissionStore {
            return new PermissionStore;
        });

        // Extensions
        $this->app->bind(IpLookupServiceContract::class, NoIpLookupService::class);
        $this->app->bind(BillingContract::class);
        // A8: swap in another matcher (e.g. an AI one) here
        $this->app->bind(CalendarEventMatcher::class, HistoryCalendarEventMatcher::class);
        $this->app->bind(AuthenticationContract::class);

        // Storage
        // The local driver ignores the ResponseContentDisposition option of temporaryUrl,
        // so mirror it through the signed query parameters of the storage route.
        $privateDisk = config('filesystems.private');
        if (config('filesystems.disks.'.$privateDisk.'.driver') === 'local') {
            $disk = Storage::disk($privateDisk);
            $disk->serveUsing(function (Request $request, string $path, array $headers) use ($disk): StreamedResponse {
                return $disk->response($path, null, $headers, $request->query('disposition', 'inline'));
            });
            $disk->buildTemporaryUrlsUsing(function (string $path, DateTimeInterface $expiration, array $options) use ($privateDisk): string {
                $parameters = array_filter([
                    'path' => $path,
                    'disposition' => isset($options['ResponseContentDisposition'])
                        ? Str::before($options['ResponseContentDisposition'], ';')
                        : null,
                ]);

                return url(URL::temporarySignedRoute('storage.'.$privateDisk, $expiration, $parameters, absolute: false));
            });
        }

        // Routing
        Route::model('member', Member::class);
        Route::model('invitation', OrganizationInvitation::class);
        Route::model('apiToken', Token::class);
    }
}
