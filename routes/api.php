<?php

declare(strict_types=1);

use App\Http\Controllers\Api\FallbackController;
use App\Http\Controllers\Api\V1\ApiTokenController;
use App\Http\Controllers\Api\V1\ChartController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\CurrencyController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectMemberController;
use App\Http\Controllers\Api\V1\ProjectShortcutController;
use App\Http\Controllers\Api\V1\Public\ReportController as PublicReportController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\Resourcing\AllocationController;
use App\Http\Controllers\Api\V1\Resourcing\HolidayController;
use App\Http\Controllers\Api\V1\Resourcing\MemberLeaveController;
use App\Http\Controllers\Api\V1\Resourcing\MyPlanController;
use App\Http\Controllers\Api\V1\Resourcing\PlanController;
use App\Http\Controllers\Api\V1\Resourcing\PlanImportController;
use App\Http\Controllers\Api\V1\Resourcing\PlanTrackingController;
use App\Http\Controllers\Api\V1\Resourcing\PlanVersionController;
use App\Http\Controllers\Api\V1\Resourcing\PlanVsActualController;
use App\Http\Controllers\Api\V1\Resourcing\TeamController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TimeEntryController;
use App\Http\Controllers\Api\V1\Timesheet\TimesheetApprovalController;
use App\Http\Controllers\Api\V1\Timesheet\TimesheetController;
use App\Http\Controllers\Api\V1\TimeSuggestions\TimeSuggestionController;
use App\Http\Controllers\Api\V1\TimeZoneController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserMembershipController;
use App\Http\Controllers\Api\V1\UserTimeEntryController;
use App\Http\Controllers\Api\V1\Utilization\UtilizationController;
use App\Http\Controllers\Api\V1\Utilization\UtilizationTargetDefaultController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::prefix('v1')->name('v1.')->group(static function (): void {
    Route::middleware([
        'auth:api',
        'verified',
        'check-organization-member',
    ])->group(static function (): void {
        // Organization routes
        Route::name('organizations.')->group(static function (): void {
            Route::post('/organizations', [OrganizationController::class, 'store'])->name('store');
            Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])->name('show');
            Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('update');
            Route::delete('/organizations/{organization}', [OrganizationController::class, 'destroy'])->name('destroy');
        });

        // Member routes
        Route::name('members.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/members', [MemberController::class, 'index'])->name('index');
            Route::put('/members/{member}', [MemberController::class, 'update'])->name('update');
            // A8: settings of many members at once
            Route::patch('/members', [MemberController::class, 'updateMultiple'])->name('update-multiple')->middleware('check-organization-blocked');
            Route::delete('/members/{member}', [MemberController::class, 'destroy'])->name('destroy');
            Route::post('/members/{member}/invite-placeholder', [MemberController::class, 'invitePlaceholder'])->name('invite-placeholder');
            Route::post('/members/{member}/make-placeholder', [MemberController::class, 'makePlaceholder'])->name('make-placeholder');
            Route::post('member/{member}/merge-into', [MemberController::class, 'mergeInto'])->name('merge-into');
        });

        // User routes
        Route::name('users.')->group(static function (): void {
            Route::get('/users/me', [UserController::class, 'me'])->name('me');
            Route::put('/users/me/current-organization', [UserController::class, 'updateMyCurrentOrganization'])->name('update-current-organization');
            Route::put('/users/{user}', [UserController::class, 'update'])->name('update');
            Route::post('/users/{user}/resend-email-verification', [UserController::class, 'resendEmailVerification'])->name('resend-email-verification');
            Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('destroy');
            Route::post('/users/{user}/reset-pending-email', [UserController::class, 'resetPendingEmail'])->name('reset-pending-email');
        });

        // Api token routes
        Route::name('api-tokens.')->group(static function (): void {
            Route::get('/users/me/api-tokens', [ApiTokenController::class, 'index'])->name('index');
            Route::post('/users/me/api-tokens', [ApiTokenController::class, 'store'])->name('store');
            Route::post('/users/me/api-tokens/{apiToken}/revoke', [ApiTokenController::class, 'revoke'])->name('revoke');
            Route::delete('/users/me/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])->name('destroy');
        });

        // User Member routes
        Route::name('users.memberships.')->group(static function (): void {
            Route::get('/users/me/memberships', [UserMembershipController::class, 'myMemberships'])->name('my-memberships');
        });

        // Invitation routes
        Route::name('invitations.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/invitations', [InvitationController::class, 'index'])->name('index');
            Route::post('/invitations', [InvitationController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::post('/invitations/{invitation}/resend', [InvitationController::class, 'resend'])->name('resend')->middleware('check-organization-blocked');
            Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('destroy')->middleware('check-organization-blocked');
        });

        // Project routes
        Route::name('projects.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/projects', [ProjectController::class, 'index'])->name('index');
            Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('show');
            Route::post('/projects', [ProjectController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('destroy');
        });

        // Project picker shortcuts of the current member (pinned and recently tracked projects)
        Route::name('project-shortcuts.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/project-shortcuts', [ProjectShortcutController::class, 'index'])->name('index');
            Route::post('/pinned-projects', [ProjectShortcutController::class, 'store'])->name('pin')->middleware('check-organization-blocked');
            Route::delete('/pinned-projects/{project}', [ProjectShortcutController::class, 'destroy'])->name('unpin');
        });

        // Fork: timesheet approval
        Route::name('timesheet.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/timesheet/days', [TimesheetController::class, 'index'])->name('days');
            Route::get('/timesheet/summary', [TimesheetController::class, 'summary'])->name('summary');
            Route::post('/timesheet/submit', [TimesheetController::class, 'submit'])->name('submit')->middleware('check-organization-blocked');
            Route::post('/timesheet/withdraw', [TimesheetController::class, 'withdraw'])->name('withdraw')->middleware('check-organization-blocked');
            Route::post('/timesheet/request-reopen', [TimesheetController::class, 'requestReopen'])->name('request-reopen')->middleware('check-organization-blocked');
            Route::get('/timesheet-approvals', [TimesheetApprovalController::class, 'index'])->name('approvals.index');
            Route::get('/timesheet-approvals/entries', [TimesheetApprovalController::class, 'entries'])->name('approvals.entries');
            Route::post('/timesheet-approvals/approve', [TimesheetApprovalController::class, 'approve'])->name('approvals.approve')->middleware('check-organization-blocked');
            Route::post('/timesheet-approvals/undo-approve', [TimesheetApprovalController::class, 'undoApprove'])->name('approvals.undo-approve')->middleware('check-organization-blocked');
            Route::post('/timesheet-approvals/return', [TimesheetApprovalController::class, 'sendBack'])->name('approvals.return')->middleware('check-organization-blocked');
            Route::post('/timesheet-approvals/reopen', [TimesheetApprovalController::class, 'reopen'])->name('approvals.reopen')->middleware('check-organization-blocked');
        });

        // Fork: notification bell
        Route::name('notifications.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/notifications', [NotificationController::class, 'index'])->name('index');
            Route::post('/notifications/read', [NotificationController::class, 'markRead'])->name('read');
        });

        // Project member routes
        Route::name('project-members.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/projects/{project}/project-members', [ProjectMemberController::class, 'index'])->name('index');
            Route::post('/projects/{project}/project-members', [ProjectMemberController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/project-members/{projectMember}', [ProjectMemberController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/project-members/{projectMember}', [ProjectMemberController::class, 'destroy'])->name('destroy');
        });

        // Time entry routes
        Route::name('time-entries.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/time-entries', [TimeEntryController::class, 'index'])->name('index');
            Route::get('/time-entries/export', [TimeEntryController::class, 'indexExport'])->name('index-export');
            Route::get('/time-entries/aggregate', [TimeEntryController::class, 'aggregate'])->name('aggregate');
            Route::get('/time-entries/aggregate/export', [TimeEntryController::class, 'aggregateExport'])->name('aggregate-export');
            Route::post('/time-entries', [TimeEntryController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/time-entries/{timeEntry}', [TimeEntryController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::patch('/time-entries', [TimeEntryController::class, 'updateMultiple'])->name('update-multiple')->middleware('check-organization-blocked');
            Route::delete('/time-entries/{timeEntry}', [TimeEntryController::class, 'destroy'])->name('destroy');
            Route::delete('/time-entries', [TimeEntryController::class, 'destroyMultiple'])->name('destroy-multiple');
        });

        Route::name('users.time-entries.')->group(static function (): void {
            Route::get('/users/me/time-entries/active', [UserTimeEntryController::class, 'myActive'])->name('my-active');
        });

        // Report routes
        Route::name('reports.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/reports', [ReportController::class, 'index'])->name('index');
            Route::get('/reports/{report}', [ReportController::class, 'show'])->name('show');
            Route::post('/reports', [ReportController::class, 'store'])->name('store');
            Route::put('/reports/{report}', [ReportController::class, 'update'])->name('update');
            Route::delete('/reports/{report}', [ReportController::class, 'destroy'])->name('destroy');
        });

        // Resourcing routes
        Route::name('resourcing.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/projects/{project}/plan', [PlanController::class, 'show'])->name('plan.show');
            Route::put('/projects/{project}/plan', [PlanController::class, 'update'])->name('plan.update')->middleware('check-organization-blocked');
            Route::put('/projects/{project}/plan/cells', [PlanController::class, 'cells'])->name('plan.cells')->middleware('check-organization-blocked');
            Route::post('/projects/{project}/plan/shift', [PlanController::class, 'shift'])->name('plan.shift')->middleware('check-organization-blocked');
            Route::post('/projects/{project}/allocations', [AllocationController::class, 'store'])->name('allocations.store')->middleware('check-organization-blocked');
            Route::put('/allocations/{allocation}', [AllocationController::class, 'update'])->name('allocations.update')->middleware('check-organization-blocked');
            Route::delete('/allocations/{allocation}', [AllocationController::class, 'destroy'])->name('allocations.destroy')->middleware('check-organization-blocked');
            Route::post('/allocations/{allocation}/shift', [AllocationController::class, 'shift'])->name('allocations.shift')->middleware('check-organization-blocked');
            Route::post('/allocations/{allocation}/stretch', [AllocationController::class, 'stretch'])->name('allocations.stretch')->middleware('check-organization-blocked');
            Route::post('/allocations/{allocation}/spread', [AllocationController::class, 'spread'])->name('allocations.spread')->middleware('check-organization-blocked');
            Route::post('/allocations/{allocation}/split', [AllocationController::class, 'split'])->name('allocations.split')->middleware('check-organization-blocked');
            Route::post('/projects/{project}/plan/approve', [PlanVersionController::class, 'approve'])->name('plan.approve')->middleware('check-organization-blocked');
            Route::post('/projects/{project}/plan/revert', [PlanVersionController::class, 'revert'])->name('plan.revert')->middleware('check-organization-blocked');
            Route::get('/projects/{project}/plan/versions', [PlanVersionController::class, 'index'])->name('plan-versions.index');
            Route::post('/projects/{project}/plan/versions', [PlanVersionController::class, 'store'])->name('plan-versions.store')->middleware('check-organization-blocked');
            Route::get('/projects/{project}/plan/versions/{version}', [PlanVersionController::class, 'show'])->name('plan-versions.show');
            Route::put('/plan-versions/{version}', [PlanVersionController::class, 'update'])->name('plan-versions.update')->middleware('check-organization-blocked');
            Route::get('/projects/{project}/plan/tracking', [PlanTrackingController::class, 'show'])->name('plan.tracking');
            Route::post('/projects/{project}/plan/import/preview', [PlanImportController::class, 'preview'])->name('plan.import.preview')->middleware('check-organization-blocked');
            Route::post('/projects/{project}/plan/import', [PlanImportController::class, 'commit'])->name('plan.import')->middleware('check-organization-blocked');
            Route::post('/projects/{project}/plan/copy-from/{source}', [PlanImportController::class, 'copy'])->name('plan.copy-from')->middleware('check-organization-blocked');
            Route::get('/resourcing/team', [TeamController::class, 'index'])->name('team.index');
            // A8: plan vs actual over all projects
            Route::get('/resourcing/plan-vs-actual', [PlanVsActualController::class, 'index'])->name('plan-vs-actual');
            Route::get('/resourcing/me', [MyPlanController::class, 'show'])->name('me');
        });

        // A8 time suggestions (suggestions panel of the calendar and timesheet)
        Route::name('time-suggestions.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/time-suggestions', [TimeSuggestionController::class, 'index'])->name('index');
            Route::post('/time-suggestions/pins', [TimeSuggestionController::class, 'storePin'])->name('pins.store')->middleware('check-organization-blocked');
            Route::delete('/time-suggestions/pins/{pinnedProject}', [TimeSuggestionController::class, 'destroyPin'])->name('pins.destroy');
            Route::post('/time-suggestions/calendar-matches', [TimeSuggestionController::class, 'matchCalendarEvents'])->name('calendar-matches');
            Route::post('/time-suggestions/calendar-mappings', [TimeSuggestionController::class, 'storeCalendarMapping'])->name('calendar-mappings.store')->middleware('check-organization-blocked');
        });

        // Utilization routes
        Route::name('utilization.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/utilization', [UtilizationController::class, 'index'])->name('index');
            Route::get('/utilization/members/{member}', [UtilizationController::class, 'showMember'])->name('members.show');
            // A8: department utilization for one month or quarter
            Route::get('/utilization/summary', [UtilizationController::class, 'summary'])->name('summary');
            Route::get('/utilization/summary/members/{member}', [UtilizationController::class, 'summaryMember'])->name('summary.members.show');
        });

        // Chart routes
        Route::name('charts.')->prefix('/organizations/{organization}/charts')->group(static function (): void {
            Route::get('/weekly-project-overview', [ChartController::class, 'weeklyProjectOverview'])->name('weekly-project-overview');
            Route::get('/latest-tasks', [ChartController::class, 'latestTasks'])->name('latest-tasks');
            Route::get('/last-seven-days', [ChartController::class, 'lastSevenDays'])->name('last-seven-days');
            Route::get('/latest-team-activity', [ChartController::class, 'latestTeamActivity'])->name('latest-team-activity');
            Route::get('/daily-tracked-hours', [ChartController::class, 'dailyTrackedHours'])->name('daily-tracked-hours');
            Route::get('/total-weekly-time', [ChartController::class, 'totalWeeklyTime'])->name('total-weekly-time');
            Route::get('/total-weekly-billable-time', [ChartController::class, 'totalWeeklyBillableTime'])->name('total-weekly-billable-time');
            Route::get('/total-weekly-billable-amount', [ChartController::class, 'totalWeeklyBillableAmount'])->name('total-weekly-billable-amount');
            Route::get('/weekly-history', [ChartController::class, 'weeklyHistory'])->name('weekly-history');
        });

        // Tag routes
        Route::name('tags.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/tags', [TagController::class, 'index'])->name('index');
            Route::post('/tags', [TagController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/tags/{tag}', [TagController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->name('destroy');
        });

        // Client routes
        Route::name('clients.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/clients', [ClientController::class, 'index'])->name('index');
            Route::post('/clients', [ClientController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/clients/{client}', [ClientController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->name('destroy');
        });

        // Task routes
        Route::name('tasks.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/tasks', [TaskController::class, 'index'])->name('index');
            Route::post('/tasks', [TaskController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('destroy');
        });

        // Import routes
        Route::name('import.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/importers', [ImportController::class, 'importers'])->name('importers');
            Route::post('/import', [ImportController::class, 'import'])->name('import')->middleware('check-organization-blocked');
            Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
            Route::get('/imports/{import}', [ImportController::class, 'show'])->name('imports.show');
        });

        // Export routes
        Route::name('export.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::post('/export', [ExportController::class, 'export'])->name('export');
            Route::get('/exports', [ExportController::class, 'index'])->name('exports.index');
            Route::get('/exports/{export}', [ExportController::class, 'show'])->name('exports.show');
            Route::get('/exports/{export}/download', [ExportController::class, 'download'])->name('exports.download');
        });

        // Resourcing: member leaves and organization holidays
        Route::name('resourcing-people.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/members/{member}/leaves', [MemberLeaveController::class, 'index'])->name('leaves.index');
            Route::post('/members/{member}/leaves', [MemberLeaveController::class, 'store'])->name('leaves.store')->middleware('check-organization-blocked');
            Route::put('/member-leaves/{leave}', [MemberLeaveController::class, 'update'])->name('leaves.update')->middleware('check-organization-blocked');
            Route::delete('/member-leaves/{leave}', [MemberLeaveController::class, 'destroy'])->name('leaves.destroy');
            Route::get('/holidays', [HolidayController::class, 'index'])->name('holidays.index');
            Route::post('/holidays', [HolidayController::class, 'store'])->name('holidays.store')->middleware('check-organization-blocked');
            Route::delete('/holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');
        });

        // Utilization: default targets by job title, department or employment type
        Route::name('utilization-target-defaults.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/utilization-target-defaults', [UtilizationTargetDefaultController::class, 'index'])->name('index');
            Route::post('/utilization-target-defaults', [UtilizationTargetDefaultController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/utilization-target-defaults/{utilizationTargetDefault}', [UtilizationTargetDefaultController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/utilization-target-defaults/{utilizationTargetDefault}', [UtilizationTargetDefaultController::class, 'destroy'])->name('destroy');
        });

    });

    // Currency routes
    Route::get('/currencies', [CurrencyController::class, 'index'])->name('currencies.index');

    // Timezone routes
    Route::get('/time-zones', [TimeZoneController::class, 'index'])->name('time-zones.index');

    // Public routes
    Route::name('public.')->prefix('/public')->group(static function (): void {
        Route::get('/reports', [PublicReportController::class, 'show'])->name('reports.show');
    });
});

/**
 * Fallback routes, to prevent a rendered HTML page in /api/* routes
 * The / route is also included since the fallback is not triggered on the root route
 */
Route::get('/', FallbackController::class);
Route::fallback(FallbackController::class);
