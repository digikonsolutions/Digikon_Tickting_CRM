<?php

use App\Http\Controllers\AdminAgencyController;
use App\Http\Controllers\AdminAgencyOwnerController;
use App\Http\Controllers\AdminPlanController;
use App\Http\Controllers\ContractDocumentController;
use App\Http\Controllers\AdminEmployeeController;
use App\Http\Controllers\AgencyClientController;
use App\Http\Controllers\PublicBrandingController;
use App\Http\Controllers\TimelineController;
use App\Http\Controllers\AgencyRequestController;
use App\Http\Controllers\AgencyDashboardController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AgencyEmployeeProfileController;
use App\Http\Controllers\EmployeeDocumentController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AgencyUserController;
use App\Http\Controllers\AgencyBrandingController;
use App\Http\Controllers\EmployeeAssignmentController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\AdminEmployeeActivityController;
use App\Http\Controllers\EmployeeHeartbeatController;
use App\Http\Controllers\BrowserHistoryController;
use App\Http\Controllers\MonitoringConsentController;
use App\Http\Controllers\ProjectAttachmentController;
use App\Http\Controllers\ProjectBriefController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TimeController;
use App\Http\Controllers\TimeSummaryController;
use App\Http\Controllers\CannedResponseController;
use App\Http\Controllers\RecurringTicketController;
use App\Http\Controllers\StaffSupportToolsController;
use App\Http\Controllers\StaffTicketController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TicketDetailsController;
use App\Http\Controllers\AdminRushRequestController;
use App\Http\Controllers\AgencyRushRequestController;
use App\Http\Controllers\HoursRequestController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\WorkItemController;
use App\Http\Controllers\Team\TeamCollaborationController;
use App\Http\Controllers\Team\TeamDashboardController;
use App\Http\Controllers\Team\TeamSetupController;
use App\Http\Controllers\Team\TeamSpaceController;
use App\Http\Controllers\Team\TeamTaskController;
use Illuminate\Support\Facades\Route;

// For an uptime monitor: fails when the scheduled jobs have not run for ten minutes.
Route::get('/health/scheduler', function () {
    $last = \Illuminate\Support\Facades\Cache::get('scheduler:last_run');
    $ok = $last !== null && \Illuminate\Support\Carbon::parse($last)->gt(now()->subMinutes(10));

    return response()->json(['ok' => $ok], $ok ? 200 : 503);
})->middleware('throttle:60,1');

Route::middleware('web')->prefix('auth')->group(function () {
    Route::get('/csrf-cookie', fn () => response()->noContent());
    Route::post('/login', [SessionController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/forgot-password', [SessionController::class, 'forgotPassword'])->middleware('throttle:auth-password-reset');
    Route::post('/reset-password', [SessionController::class, 'resetPassword'])->middleware('throttle:auth-password-reset');
    Route::post('/logout', [SessionController::class, 'logout'])->middleware('auth');
    Route::get('/me', [SessionController::class, 'currentUser']);
    Route::patch('/profile', [SessionController::class, 'updateProfile'])->middleware('auth');
    Route::post('/profile/photo', [SessionController::class, 'uploadProfilePhoto'])->middleware(['auth', 'throttle:attachments']);
    Route::delete('/profile/photo', [SessionController::class, 'deleteProfilePhoto'])->middleware('auth');
    Route::put('/password', [SessionController::class, 'changePassword'])->middleware(['auth', 'throttle:password-change']);

    // The administrator's optional second sign-in step.
    Route::middleware(['auth', 'role:admin'])->group(function () {
        Route::get('/two-factor', [\App\Http\Controllers\TwoFactorController::class, 'show']);
        Route::post('/two-factor', [\App\Http\Controllers\TwoFactorController::class, 'start'])->middleware('throttle:password-change');
        Route::post('/two-factor/confirm', [\App\Http\Controllers\TwoFactorController::class, 'confirm'])->middleware('throttle:password-change');
        Route::delete('/two-factor', [\App\Http\Controllers\TwoFactorController::class, 'destroy'])->middleware('throttle:password-change');
    });

    Route::post('/users', [AdminUserController::class, 'createUser'])
        ->middleware(['auth', 'role:admin', 'throttle:auth-admin-signup']);
});

Route::middleware('web')->prefix('agency')->group(function () {
    // Owner and client dashboards, scoped to the caller's own agency. Requests notify every admin.
    Route::get('/dashboard', [AgencyDashboardController::class, 'show'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    // Tickets that need the agency today, by plain rules (no AI).
    Route::get('/daily-summary', \App\Http\Controllers\DailySummaryController::class)
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:insights']);
    // "Today's brief": the day's facts by plain rules, and (when the AI is on) the AI's wording of them. Owner only.
    Route::middleware(['auth', 'role:agency_owner', 'agency.active'])->prefix('brief')->group(function () {
        Route::get('/', [\App\Http\Controllers\AgencyBriefController::class, 'show'])->middleware('throttle:insights');
        Route::post('/', [\App\Http\Controllers\AgencyBriefController::class, 'write'])->middleware('throttle:work-order');
    });
    // "Write the update for my client": a draft for the owner to read and change. Owner only.
    Route::middleware(['auth', 'role:agency_owner', 'agency.active'])->prefix('project-update')->group(function () {
        Route::get('/', [\App\Http\Controllers\ProjectUpdateController::class, 'status'])->middleware('throttle:insights');
        Route::post('/{workItem}', [\App\Http\Controllers\ProjectUpdateController::class, 'draft'])->whereNumber('workItem')->middleware('throttle:work-order');
    });
    // The owner's own switch for the AI helpers, and what is sent when they are on.
    Route::middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:insights'])->prefix('ai-settings')->group(function () {
        Route::get('/', [\App\Http\Controllers\AiSettingsController::class, 'show']);
        Route::put('/', [\App\Http\Controllers\AiSettingsController::class, 'update'])->middleware('throttle:work-order');
    });
    // How the ticket helpers have done for this agency (counts only). Owner only.
    Route::get('/helper-report', \App\Http\Controllers\HelperReportController::class)
        ->middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:insights']);
    // The away desk (rules only, no AI): a client's own conversation, and the owner's settings, inbox and replies.
    Route::middleware(['auth', 'role:agency_client', 'agency.active'])->prefix('desk')->group(function () {
        $c = \App\Http\Controllers\DeskClientController::class;
        Route::get('/', [$c, 'show'])->middleware('throttle:insights');
        Route::post('/messages', [$c, 'store'])->middleware('throttle:work-order');
    });
    Route::middleware(['auth', 'role:agency_owner', 'agency.active'])->prefix('desk')->group(function () {
        $c = \App\Http\Controllers\DeskOwnerController::class;
        Route::get('/inbox', [$c, 'index'])->middleware('throttle:insights');
        Route::get('/threads/{thread}', [$c, 'show'])->whereNumber('thread')->middleware('throttle:insights');
        Route::post('/threads/{thread}/reply', [$c, 'reply'])->whereNumber('thread')->middleware('throttle:work-order');
        Route::get('/threads/{thread}/support-draft', [$c, 'supportDraft'])->whereNumber('thread')->middleware('throttle:insights');
        Route::post('/threads/{thread}/ask-support', [$c, 'askSupport'])->whereNumber('thread')->middleware('throttle:project-create');
        Route::post('/threads/{thread}/suggest-reply', [$c, 'suggestReply'])->whereNumber('thread')->middleware('throttle:work-order');
        Route::post('/threads/{thread}/done', [$c, 'done'])->whereNumber('thread')->middleware('throttle:work-order');
        Route::put('/settings', [$c, 'settings'])->middleware('throttle:work-order');
    });
    Route::get('/requests', [AgencyRequestController::class, 'index'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::post('/requests', [AgencyRequestController::class, 'store'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:agency-requests']);
    // Work history of the employees the agency holds: owner only, read only (App\Services\AgencyMonitoring decides what shows).
    Route::middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:insights'])->prefix('monitoring')->group(function () {
        Route::get('/overview', [\App\Http\Controllers\AgencyMonitoringController::class, 'overview']);
        Route::get('/browsing', [\App\Http\Controllers\AgencyMonitoringController::class, 'browsing']);
        Route::get('/activity', [\App\Http\Controllers\AgencyMonitoringController::class, 'activity']);
        Route::get('/snapshots', [\App\Http\Controllers\AgencyMonitoringController::class, 'snapshots']);
    });
    // Pictures load as images, many to a page, so they have no shared request limit.
    Route::get('/monitoring/snapshots/{id}/image', [\App\Http\Controllers\AgencyMonitoringController::class, 'image'])
        ->whereNumber('id')->middleware(['auth', 'role:agency_owner', 'agency.active']);
    // Employees' requests for more hours on a ticket: the owner and clients answer.
    Route::middleware(['auth', 'role:agency_owner,agency_client', 'agency.active'])->prefix('hours-requests')->whereNumber('id')->group(function () {
        Route::get('/', [HoursRequestController::class, 'agencyIndex']);
        Route::post('/{id}/approve', [HoursRequestController::class, 'approve'])->middleware('throttle:hours-request');
        Route::post('/{id}/decline', [HoursRequestController::class, 'decline'])->middleware('throttle:hours-request')->middleware('contacts.guard');
    });
    // The GHL service types and their fields, for the create-project, create-ticket and request forms.
    Route::get('/service-catalog', [AgencyRequestController::class, 'catalog'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/employees/summary', [AgencyRequestController::class, 'employees'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/request-attachments/{attachment}/download', [AgencyRequestController::class, 'download'])
        ->middleware(['auth', 'role:agency_owner,agency_client,admin']);
    Route::get('/contract/document', [AgencyDashboardController::class, 'contractDocument'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::get('/team', [AgencyUserController::class, 'agencyTeam'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/directory', [AgencyUserController::class, 'agencyDirectory'])
        ->middleware(['auth', 'role:agency_owner,agency_member,agency_client', 'agency.active']);
        // The owner's Clients tab (profile fields, search, status filter, invitation, impact of deactivating).
    Route::middleware(['auth', 'role:agency_owner', 'agency.active'])->prefix('clients')->whereNumber('client')->group(function () {
        Route::get('/', [AgencyClientController::class, 'index']);
        Route::post('/', [AgencyClientController::class, 'store'])->middleware('throttle:auth-admin-signup');
        Route::get('/{client}', [AgencyClientController::class, 'show']);
        Route::patch('/{client}', [AgencyClientController::class, 'update']);
        Route::post('/{client}/invite', [AgencyClientController::class, 'invite'])->middleware('throttle:auth-admin-signup');
        Route::delete('/{client}', [AgencyClientController::class, 'destroy']);
    });
    Route::get('/users', [AgencyUserController::class, 'agencyUsers'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::post('/users', [AgencyUserController::class, 'createAgencyUser'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:auth-admin-signup']);
    Route::patch('/users/{agencyUser}', [AgencyUserController::class, 'updateAgencyUser'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::delete('/users/{agencyUser}', [AgencyUserController::class, 'deleteAgencyUser'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::get('/employees/available', [EmployeeAssignmentController::class, 'available'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    // The limited public profile (no contact, CNIC, finance or documents), viewable before holding an employee.
    Route::get('/employees/{id}/profile', [AgencyEmployeeProfileController::class, 'show'])
        ->whereNumber('id')->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::post('/assignments', [EmployeeAssignmentController::class, 'store'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/assignments', [EmployeeAssignmentController::class, 'index'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/assignments/{assignment}/availability', [EmployeeAssignmentController::class, 'availability'])
        ->middleware(['auth', 'role:agency_owner,agency_client']);
    Route::get('/assignments/{assignment}/usage', [EmployeeAssignmentController::class, 'usage'])
        ->middleware(['auth', 'role:agency_owner,agency_client']);
    // The employee's queue of open projects: owners and clients read it, only the owner previews and reorders.
    Route::get('/assignments/{assignment}/queue', [QueueController::class, 'show'])
        ->whereNumber('assignment')->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::post('/assignments/{assignment}/queue/preview', [QueueController::class, 'preview'])
        ->whereNumber('assignment')->middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:queue-reorder']);
    Route::patch('/assignments/{assignment}/queue/reorder', [QueueController::class, 'reorder'])
        ->whereNumber('assignment')->middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:queue-reorder']);
    // Urgent requests the agency can pay for. Anyone raises one; only the owner accepts or declines a quote.
    Route::middleware(['auth', 'role:agency_owner,agency_client', 'agency.active'])->prefix('rush-requests')->whereNumber('id')->group(function () {
        Route::get('/', [AgencyRushRequestController::class, 'index']);
        Route::post('/', [AgencyRushRequestController::class, 'store'])->middleware('throttle:rush-create')->middleware('contacts.guard');
        Route::get('/{id}', [AgencyRushRequestController::class, 'show']);
        Route::patch('/{id}/cancel', [AgencyRushRequestController::class, 'cancel']);
        Route::post('/{id}/accept', [AgencyRushRequestController::class, 'accept'])->middleware('role:agency_owner');
        Route::post('/{id}/decline', [AgencyRushRequestController::class, 'decline'])->middleware('role:agency_owner')->middleware('contacts.guard');
    });
    Route::delete('/assignments/{assignment}', [EmployeeAssignmentController::class, 'destroy'])
        ->middleware(['auth', 'role:agency_owner,agency_client']);
    Route::get('/attention', [TicketController::class, 'attention'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/time-summary', [TimeSummaryController::class, 'agency'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::get('/capacity', [WorkItemController::class, 'capacity'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::get('/projects', [WorkItemController::class, 'agencyIndex'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    // The filtered list as a download (?format=csv, default) or as JSON for the printable report (?format=json).
    Route::get('/projects/export', [WorkItemController::class, 'agencyExport'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:insights']);
    Route::get('/projects/{workItem}', [WorkItemController::class, 'agencyShow'])
        ->whereNumber('workItem')
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    Route::post('/projects', [WorkItemController::class, 'store'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:project-create'])->middleware('contacts.guard');
    Route::patch('/projects/{workItem}', [WorkItemController::class, 'update'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active'])->middleware('contacts.guard');
    Route::patch('/projects/{workItem}/cancel', [WorkItemController::class, 'cancel'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active'])->middleware('contacts.guard');
    // The project's employee timeline: the same activity data as the admin page, filtered to this project.
    Route::get('/projects/{workItem}/activity', [AdminEmployeeActivityController::class, 'projectActivity'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::post('/projects/{workItem}/tickets', [TicketController::class, 'store'])
        ->middleware(['auth', 'role:agency_owner,agency_client'])->middleware('contacts.guard');
    Route::get('/projects/{workItem}/tickets', [TicketController::class, 'index'])
        ->middleware(['auth', 'role:agency_owner,agency_client']);
    Route::patch('/projects/{workItem}/tickets/reorder', [TicketController::class, 'reorder'])
        ->middleware(['auth', 'role:agency_owner,agency_client']);
    Route::get('/tickets', [TicketController::class, 'agencyIndex'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    // The ticket list as a CSV, with the same filters and scope as the list.
    Route::get('/tickets/export', [TicketController::class, 'agencyExport'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:insights']);
    Route::patch('/tickets/{ticket}', [TicketController::class, 'update'])
        ->middleware(['auth', 'role:agency_owner,agency_client'])->middleware('contacts.guard');
    Route::delete('/tickets/{ticket}', [TicketController::class, 'cancel'])
        ->middleware(['auth', 'role:agency_owner,agency_client']);
    // Give a ticket to another employee of the agency (moves it to that employee's project).
    Route::post('/tickets/{ticket}/assign', [TicketController::class, 'assign'])->whereNumber('ticket')
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:work-order']);
    // Support module (agency portal): submit, list, read, reply (through the shared comment route), confirm or reopen.
    Route::prefix('support')->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active'])->group(function () {
        Route::get('/form', [SupportTicketController::class, 'form']);
        Route::post('/suggest-priority', [SupportTicketController::class, 'suggestPriority']);
    Route::post('/similar', [SupportTicketController::class, 'similar'])->middleware('throttle:work-order');
        Route::get('/tickets', [SupportTicketController::class, 'index']);
        Route::post('/tickets', [SupportTicketController::class, 'store'])->middleware('throttle:project-create');
        Route::get('/tickets/{ref}', [SupportTicketController::class, 'show'])->where('ref', '[A-Za-z]+-[0-9]+');
        Route::post('/tickets/{ref}/reopen', [SupportTicketController::class, 'reopen'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
        Route::post('/tickets/{ref}/confirm', [SupportTicketController::class, 'confirm'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
        Route::post('/tickets/{ref}/feedback', [SupportTicketController::class, 'feedback'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
        Route::post('/tickets/{ref}/quote', [SupportTicketController::class, 'answerQuote'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
        Route::get('/recurring', [RecurringTicketController::class, 'index']);
        Route::post('/recurring', [RecurringTicketController::class, 'store'])->middleware('throttle:work-order');
        Route::delete('/recurring/{schedule}', [RecurringTicketController::class, 'destroy'])->whereNumber('schedule');
        Route::get('/end-clients', [SupportTicketController::class, 'endClients']);
        Route::post('/end-clients', [SupportTicketController::class, 'storeEndClient'])->middleware('throttle:work-order');
    });
    // The detailed GoHighLevel brief, ticket work orders and their templates (agency users write; see the README matrix).
    Route::patch('/projects/{workItem}/brief', [ProjectBriefController::class, 'update'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:work-order'])->middleware('contacts.guard');
    Route::post('/projects/{workItem}/tickets/{ticket}/duplicate', [TicketController::class, 'duplicate'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:work-order']);
    Route::get('/ticket-templates', [TicketDetailsController::class, 'templates'])
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active']);
    // Which open project and employee suit a ticket that is being written, by plain rules. Creates nothing.
    Route::post('/ticket-suggestions', \App\Http\Controllers\TicketSuggestionController::class)
        ->middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:work-order']);
    // The AI helper that drafts a ticket's text (off unless switched on; see config/ai.php). Creates no ticket.
    Route::middleware(['auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:work-order'])->prefix('ticket-draft')->group(function () {
        Route::get('/', [\App\Http\Controllers\TicketDraftController::class, 'status']);
        Route::post('/', [\App\Http\Controllers\TicketDraftController::class, 'store']);
        Route::post('/email', [\App\Http\Controllers\TicketDraftController::class, 'email']);
    });
    // White-label branding: everyone in the agency reads it; only the owner changes it.
    Route::get('/branding', [AgencyBrandingController::class, 'show'])
        ->middleware(['auth', 'role:agency_owner,agency_client,agency_member', 'agency.active']);
    Route::put('/branding', [AgencyBrandingController::class, 'update'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::delete('/branding', [AgencyBrandingController::class, 'reset'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::post('/branding/{kind}', [AgencyBrandingController::class, 'upload'])
        ->whereIn('kind', ['logo', 'logo-collapsed', 'favicon'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active', 'throttle:attachments']);
    Route::delete('/branding/{kind}', [AgencyBrandingController::class, 'destroyAsset'])
        ->whereIn('kind', ['logo', 'logo-collapsed', 'favicon'])
        ->middleware(['auth', 'role:agency_owner', 'agency.active']);
    // Monitoring: agency owners only, and only for employees currently assigned to their own agency.
    Route::get('/employees/{id}/activity', [AdminEmployeeActivityController::class, 'activity'])
        ->whereNumber('id')->middleware(['auth', 'role:agency_owner', 'agency.active']);
    Route::get('/employees/{id}/performance', [AdminEmployeeActivityController::class, 'performance'])
        ->whereNumber('id')->middleware(['auth', 'role:agency_owner', 'agency.active']);
});

// Warns while someone types: text that looks like a password or an API key. Agency users and staff both use it.
Route::post('/support/scan-text', [SupportTicketController::class, 'scanText'])->middleware(['web', 'auth', 'role:agency_owner,agency_client,employee,admin', 'throttle:work-order']);
// Support module (staff console): the queue, one ticket, transitions, assignment and who is on the team.
// Ad accounts (by invitation only) and their monthly results. The owner sees their own; the ads team sees all.
Route::middleware(['web', 'auth', 'role:agency_owner', 'agency.active'])->prefix('agency/ads')->group(function () {
    Route::get('/', [\App\Http\Controllers\AgencyAdsController::class, 'index']);
    Route::post('/accounts', [\App\Http\Controllers\AgencyAdsController::class, 'store'])->middleware('throttle:work-order');
    Route::patch('/accounts/{account}', [\App\Http\Controllers\AgencyAdsController::class, 'access'])->whereNumber('account');
});
Route::middleware(['web', 'auth', 'role:admin,employee'])->prefix('staff/ads')->group(function () {
    Route::get('/', [\App\Http\Controllers\StaffAdsController::class, 'index']);
    Route::post('/accounts', [\App\Http\Controllers\StaffAdsController::class, 'store']);
    Route::patch('/accounts/{account}', [\App\Http\Controllers\StaffAdsController::class, 'update'])->whereNumber('account');
    Route::put('/accounts/{account}/reports/{month}', [\App\Http\Controllers\StaffAdsController::class, 'saveReport'])->whereNumber('account')->where('month', '[0-9]{4}-(0[1-9]|1[0-2])');
    Route::post('/reports/{report}/publish', [\App\Http\Controllers\StaffAdsController::class, 'publish'])->whereNumber('report');
    Route::post('/accounts/{account}/monthly-tasks', [\App\Http\Controllers\StaffAdsController::class, 'monthlyTasks'])->whereNumber('account');
});

// Team tasks: the internal team's own work. Anyone else gets "not found"; membership is checked on every request.
Route::middleware(['web', 'auth', 'team'])->prefix('team')->group(function () {
    Route::get('/', [TeamSpaceController::class, 'index']);
    Route::get('/sidebar', [TeamSpaceController::class, 'sidebar']);
    Route::get('/tasks', [\App\Http\Controllers\Team\TeamDashboardController::class, 'tasks']);
    Route::post('/shift', [\App\Http\Controllers\Team\TeamShiftController::class, 'store']);
    Route::get('/org', [TeamSpaceController::class, 'org']);
    // The department lead's assistant: it only prepares steps, which the browser then sends to the endpoints here.
    Route::get('/assistant', [\App\Http\Controllers\Team\TeamAssistantController::class, 'status']);
    Route::post('/spaces/{space}/assistant', [\App\Http\Controllers\Team\TeamAssistantController::class, 'prepare'])->whereNumber('space')->middleware('throttle:work-order');
    Route::get('/spaces/{space}/teams', [\App\Http\Controllers\Team\TeamGroupController::class, 'index'])->whereNumber('space');
    Route::post('/spaces/{space}/teams', [\App\Http\Controllers\Team\TeamGroupController::class, 'store'])->whereNumber('space');
    Route::patch('/teams/{group}', [\App\Http\Controllers\Team\TeamGroupController::class, 'update'])->whereNumber('group');
    Route::delete('/teams/{group}', [\App\Http\Controllers\Team\TeamGroupController::class, 'destroy'])->whereNumber('group');
    Route::post('/spaces/{space}/assignment-check', [TeamTaskController::class, 'assignmentCheck'])->whereNumber('space');
    Route::get('/spaces/{space}/planning', [\App\Http\Controllers\Team\TeamPlanningController::class, 'index'])->whereNumber('space');
    Route::post('/spaces/{space}/sprints', [\App\Http\Controllers\Team\TeamPlanningController::class, 'storeSprint'])->whereNumber('space');
    Route::patch('/sprints/{sprint}', [\App\Http\Controllers\Team\TeamPlanningController::class, 'updateSprint'])->whereNumber('sprint');
    Route::post('/sprints/{sprint}/start', [\App\Http\Controllers\Team\TeamPlanningController::class, 'startSprint'])->whereNumber('sprint');
    Route::post('/sprints/{sprint}/complete', [\App\Http\Controllers\Team\TeamPlanningController::class, 'completeSprint'])->whereNumber('sprint');
    Route::delete('/sprints/{sprint}', [\App\Http\Controllers\Team\TeamPlanningController::class, 'destroySprint'])->whereNumber('sprint');
    Route::post('/spaces/{space}/goals', [\App\Http\Controllers\Team\TeamPlanningController::class, 'storeGoal'])->whereNumber('space');
    Route::patch('/goals/{goal}', [\App\Http\Controllers\Team\TeamPlanningController::class, 'updateGoal'])->whereNumber('goal');
    Route::delete('/goals/{goal}', [\App\Http\Controllers\Team\TeamPlanningController::class, 'destroyGoal'])->whereNumber('goal');
    Route::patch('/tasks/{task}/planning', [\App\Http\Controllers\Team\TeamPlanningController::class, 'setPlanning'])->whereNumber('task');
    Route::get('/inbox', [\App\Http\Controllers\Team\TeamInboxController::class, 'index']);
    Route::post('/inbox/read-all', [\App\Http\Controllers\Team\TeamInboxController::class, 'readAll']);
    Route::get('/analytics', [TeamSpaceController::class, 'analytics']);
    Route::get('/scorecard', [\App\Http\Controllers\Team\TeamScorecardController::class, 'show']);
    Route::get('/spaces/{space}/summary', [TeamSpaceController::class, 'summary'])->whereNumber('space');
    Route::get('/employees', [\App\Http\Controllers\Team\TeamEmployeeController::class, 'index']);
    Route::get('/search', [\App\Http\Controllers\Team\TeamSearchController::class, 'index']);
    Route::get('/people', [TeamSpaceController::class, 'people']);
    Route::get('/dashboard', [TeamDashboardController::class, 'show']);
    Route::get('/hours/export', [TeamDashboardController::class, 'export']);
    Route::get('/people/{person}', [TeamDashboardController::class, 'person'])->whereNumber('person');
    Route::post('/tasks/{task}/time/start', [TeamTaskController::class, 'startTimer'])->whereNumber('task');
    Route::post('/tasks/{task}/time', [TeamTaskController::class, 'logTime'])->whereNumber('task');
    Route::post('/spaces', [TeamSpaceController::class, 'store']);
    Route::get('/spaces/{space}', [TeamSpaceController::class, 'show'])->whereNumber('space');
    Route::get('/spaces/{space}/people', [TeamSpaceController::class, 'roster'])->whereNumber('space');
    Route::get('/spaces/{space}/lists', [TeamSpaceController::class, 'listsOf'])->whereNumber('space');
    Route::patch('/spaces/{space}', [TeamSpaceController::class, 'update'])->whereNumber('space');
    Route::get('/spaces/{space}/export', [TeamSpaceController::class, 'export'])->whereNumber('space');
    Route::post('/spaces/{space}/lists', [TeamSpaceController::class, 'storeList'])->whereNumber('space');
    Route::patch('/lists/{list}', [TeamSpaceController::class, 'updateList'])->whereNumber('list');
    Route::post('/lists/{list}/tasks', [TeamTaskController::class, 'store'])->whereNumber('list');
    Route::get('/tasks/{task}', [TeamTaskController::class, 'show'])->whereNumber('task');
    Route::patch('/tasks/{task}', [TeamTaskController::class, 'update'])->whereNumber('task');
    Route::get('/spaces/{space}/trash', [TeamTaskController::class, 'trash'])->whereNumber('space');
    Route::post('/trash/{id}/restore', [TeamTaskController::class, 'restore'])->whereNumber('id');
    Route::post('/tasks/{task}/move',[TeamTaskController::class, 'move'])->whereNumber('task');
    Route::delete('/tasks/{task}', [TeamTaskController::class, 'destroy'])->whereNumber('task');
    Route::post('/tasks/{task}/checklist', [TeamCollaborationController::class, 'addItem'])->whereNumber('task');
    Route::patch('/checklist/{item}', [TeamCollaborationController::class, 'updateItem'])->whereNumber('item');
    Route::delete('/checklist/{item}', [TeamCollaborationController::class, 'deleteItem'])->whereNumber('item');
    Route::post('/tasks/{task}/comments', [TeamCollaborationController::class, 'comment'])->whereNumber('task');
    Route::delete('/comments/{comment}', [TeamCollaborationController::class, 'deleteComment'])->whereNumber('comment');
    Route::post('/tasks/{task}/files', [TeamCollaborationController::class, 'upload'])->whereNumber('task');
    Route::get('/files/{attachment}', [TeamCollaborationController::class, 'download'])->whereNumber('attachment');
    Route::delete('/files/{attachment}', [TeamCollaborationController::class, 'deleteFile'])->whereNumber('attachment');
    Route::post('/spaces/{space}/statuses', [TeamSetupController::class, 'addStatus'])->whereNumber('space');
    Route::delete('/statuses/{status}', [TeamSetupController::class, 'deleteStatus'])->whereNumber('status');
    Route::post('/spaces/{space}/fields', [TeamSetupController::class, 'addField'])->whereNumber('space');
    Route::delete('/fields/{field}', [TeamSetupController::class, 'deleteField'])->whereNumber('field');
    Route::post('/spaces/{space}/automations', [TeamSetupController::class, 'addAutomation'])->whereNumber('space');
    Route::delete('/automations/{automation}', [TeamSetupController::class, 'deleteAutomation'])->whereNumber('automation');
    Route::post('/tasks/{task}/template', [TeamSetupController::class, 'saveTemplate'])->whereNumber('task');
    Route::delete('/templates/{template}', [TeamSetupController::class, 'deleteTemplate'])->whereNumber('template');
    Route::post('/lists/{list}/from-template', [TeamSetupController::class, 'useTemplate'])->whereNumber('list');
    Route::post('/tasks/{task}/waits', [TeamSetupController::class, 'addWait'])->whereNumber('task');
    Route::delete('/tasks/{task}/waits/{other}', [TeamSetupController::class, 'removeWait'])->whereNumber(['task', 'other']);
    Route::post('/kinds', [TeamSpaceController::class, 'storeKind']);
    Route::patch('/kinds/{kind}', [TeamSpaceController::class, 'updateKind'])->whereNumber('kind');
    Route::delete('/kinds/{kind}', [TeamSpaceController::class, 'destroyKind'])->whereNumber('kind');
});

Route::middleware(['web', 'auth', 'role:admin,employee'])->prefix('staff')->group(function () {
    Route::get('/tickets', [StaffTicketController::class, 'index']);
    Route::get('/tickets/{ref}', [StaffTicketController::class, 'show'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::post('/tickets/{ref}/copilot', [StaffTicketController::class, 'copilot'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/transition', [StaffTicketController::class, 'transition'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/assign', [StaffTicketController::class, 'assign'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/assignee-suggestion', [StaffTicketController::class, 'suggestAssignee'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/return', [StaffTicketController::class, 'sendBack'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::patch('/tickets/{ref}', [StaffTicketController::class, 'update'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/convert', [StaffTicketController::class, 'convert'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::get('/tickets/{ref}/assignments', [StaffTicketController::class, 'assignments'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::get('/dashboard', [StaffTicketController::class, 'dashboard']);
    Route::post('/tickets/{ref}/scope', [StaffTicketController::class, 'classify'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/scope/approve', [StaffTicketController::class, 'approveScope'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::get('/tickets/{ref}/time', [StaffTicketController::class, 'time'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::post('/tickets/{ref}/time', [StaffTicketController::class, 'logTime'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::get('/canned-responses', [CannedResponseController::class, 'index']);
    Route::post('/canned-responses', [CannedResponseController::class, 'store'])->middleware('throttle:work-order');
    Route::patch('/canned-responses/{response}', [CannedResponseController::class, 'update'])->whereNumber('response');
    Route::delete('/canned-responses/{response}', [CannedResponseController::class, 'destroy'])->whereNumber('response');
    Route::get('/tickets/{ref}/qa', [StaffSupportToolsController::class, 'qa'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::post('/tickets/{ref}/qa', [StaffSupportToolsController::class, 'recordQa'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::put('/tickets/{ref}/bug', [StaffSupportToolsController::class, 'saveBug'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::get('/tickets/{ref}/approvals', [StaffSupportToolsController::class, 'approvals'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::post('/tickets/{ref}/approvals', [StaffSupportToolsController::class, 'requestApproval'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::post('/tickets/{ref}/approvals/{approval}', [StaffSupportToolsController::class, 'decideApproval'])->where('ref', '[A-Za-z]+-[0-9]+')->whereNumber('approval')->middleware('throttle:work-order');
    Route::get('/tickets/{ref}/relations', [StaffSupportToolsController::class, 'relations'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::post('/tickets/{ref}/relations', [StaffSupportToolsController::class, 'addRelation'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::delete('/tickets/{ref}/relations/{relation}', [StaffSupportToolsController::class, 'removeRelation'])->where('ref', '[A-Za-z]+-[0-9]+')->whereNumber('relation');
    Route::post('/tickets/{ref}/watch', [StaffSupportToolsController::class, 'watch'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::post('/tickets/{ref}/quote', [StaffSupportToolsController::class, 'sendQuote'])->where('ref', '[A-Za-z]+-[0-9]+')->middleware('throttle:work-order');
    Route::delete('/tickets/{ref}/quote', [StaffSupportToolsController::class, 'withdrawQuote'])->where('ref', '[A-Za-z]+-[0-9]+');
    Route::get('/saved-views', [StaffSupportToolsController::class, 'savedViews']);
    Route::post('/saved-views', [StaffSupportToolsController::class, 'saveView'])->middleware('throttle:work-order');
    Route::delete('/saved-views/{view}', [StaffSupportToolsController::class, 'deleteView'])->whereNumber('view');
    Route::post('/tickets/bulk', [StaffSupportToolsController::class, 'bulk'])->middleware('throttle:work-order');
    Route::get('/workload', [StaffSupportToolsController::class, 'workload']);
    Route::get('/settings', [StaffSupportToolsController::class, 'settings']);
    Route::put('/settings', [StaffSupportToolsController::class, 'saveSettings'])->middleware('throttle:work-order');
    Route::get('/agencies/{agency}/entitlement', [StaffSupportToolsController::class, 'entitlement'])->whereNumber('agency');
    Route::put('/agencies/{agency}/entitlement', [StaffSupportToolsController::class, 'saveEntitlement'])->whereNumber('agency')->middleware('throttle:work-order');
    Route::get('/people', [StaffTicketController::class, 'people']);
    Route::patch('/people/{user}/capabilities', [StaffTicketController::class, 'setCapabilities'])->whereNumber('user');
});

// Browser tab history, synced from the Chrome extension. Employees only, and only after consent;
// an employee reads and writes only their own history. Admin access is below, strictly read-only.
Route::middleware(['web', 'auth', 'role:employee'])->prefix('browser-history')->group(function () {
    Route::get('/status', [BrowserHistoryController::class, 'status']);
    Route::get('/me', [BrowserHistoryController::class, 'me']);
    Route::post('/sync', [BrowserHistoryController::class, 'sync'])->middleware('throttle:browser-history-sync');
    Route::post('/snapshots', [\App\Http\Controllers\WorkSnapshotController::class, 'store'])->middleware('throttle:work-snapshots');
    Route::get('/snapshots/me', [\App\Http\Controllers\WorkSnapshotController::class, 'mine']);
});

// Admin: read-only across all employees. No create/update/delete route exists for this data at all.
Route::middleware(['web', 'auth', 'role:admin'])->prefix('admin/browser-history')->group(function () {
    Route::get('/summary', [BrowserHistoryController::class, 'adminSummary']);
    Route::get('/events', [BrowserHistoryController::class, 'adminEvents']);
    Route::get('/snapshots', [\App\Http\Controllers\WorkSnapshotController::class, 'adminIndex']);
    Route::get('/snapshots/{id}/image', [\App\Http\Controllers\WorkSnapshotController::class, 'adminImage'])->whereNumber('id');
});

// Reports: computed in SQL, scoped by the signed-in user. ?format=csv streams an export.
// Timeline review: the admin queue and scheduling actions, and the agency's read-only view and reply. Nothing for employees.
Route::middleware(['web', 'auth', 'role:admin'])->prefix('admin')->whereNumber('workItem')->group(function () {
    Route::get('/timeline-reviews', [TimelineController::class, 'queue']);
    Route::get('/timeline-reviews/count', [TimelineController::class, 'count']);
    Route::get('/projects/{workItem}/timeline', [TimelineController::class, 'adminShow']);
    Route::patch('/projects/{workItem}/timeline', [TimelineController::class, 'update']);
    Route::post('/projects/{workItem}/timeline/start-review', [TimelineController::class, 'adminStartReview']);
    Route::post('/projects/{workItem}/timeline/confirm', [TimelineController::class, 'confirm']);
    Route::post('/projects/{workItem}/timeline/request-changes', [TimelineController::class, 'adminRequestChanges']);
    // Internal notes (visible to administrators and the assigned employee only).
    Route::patch('/projects/{workItem}/brief/internal-notes', [ProjectBriefController::class, 'updateInternalNotes']);
    Route::patch('/tickets/{ticket}/internal-notes', [TicketDetailsController::class, 'updateInternalNotes'])->whereNumber('ticket');
    // Ticket hours: change one ticket's hours, or move hours between two tickets of a project (a reason is required).
    Route::patch('/tickets/{ticket}/hours', [\App\Http\Controllers\AdminTicketHoursController::class, 'update'])->whereNumber('ticket')->middleware('throttle:work-order');
    Route::post('/projects/{workItem}/hours/move', [\App\Http\Controllers\AdminTicketHoursController::class, 'move'])->middleware('throttle:work-order');
});
Route::middleware(['web', 'auth', 'role:agency_owner,agency_client', 'agency.active'])->prefix('agency/projects')->whereNumber('workItem')->group(function () {
    Route::get('/{workItem}/timeline', [TimelineController::class, 'agencyShow']);
    Route::post('/{workItem}/timeline/respond', [TimelineController::class, 'respond'])->middleware('throttle:60,1')->middleware('contacts.guard');
    // A project's "Next action": one click, owner only.
    Route::get('/automation', [\App\Http\Controllers\ProjectActionController::class, 'automation'])->middleware(['role:agency_owner', 'throttle:insights']);
    Route::put('/automation', [\App\Http\Controllers\ProjectActionController::class, 'updateAutomation'])->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::get('/actions/feed', [\App\Http\Controllers\ProjectActionController::class, 'feed'])->middleware(['role:agency_owner', 'throttle:insights']);
    Route::post('/actions/{action}/undo', [\App\Http\Controllers\ProjectActionController::class, 'undo'])->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::post('/{workItem}/actions/draft', [\App\Http\Controllers\ProjectActionController::class, 'draft'])->whereNumber('workItem')->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::post('/{workItem}/actions', [\App\Http\Controllers\ProjectActionController::class, 'store'])->middleware(['role:agency_owner', 'throttle:work-order']);
    // One project's status report: open and print (owner and clients); AI summary and share links (owner only).
    Route::get('/{workItem}/report', [\App\Http\Controllers\ProjectReportController::class, 'show'])->middleware('throttle:insights');
    Route::post('/{workItem}/report/summary', [\App\Http\Controllers\ProjectReportController::class, 'summarize'])->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::post('/{workItem}/report/shares', [\App\Http\Controllers\ProjectReportController::class, 'share'])->middleware(['role:agency_owner', 'throttle:work-order']);
});

Route::middleware(['web', 'throttle:public-branding'])->get('/public/agencies/{slug}/branding', [PublicBrandingController::class, 'show'])
    ->where('slug', '[A-Za-z0-9-]{1,60}');

Route::middleware(['web', 'auth', 'role:admin'])->get('/admin/reports/{type}', [ReportController::class, 'admin'])
    ->whereIn('type', ['overview', 'employees', 'agencies', 'projects', 'tickets', 'assignments']);
Route::middleware(['web', 'auth', 'role:agency_owner,agency_client', 'agency.active'])->get('/agency/reports/{type}', [ReportController::class, 'agency'])
    ->whereIn('type', ['overview', 'employees', 'projects', 'tickets']);
// The monthly client report: the owner for any client (AI summary, share links), a client for themselves only.
Route::middleware(['web', 'auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:insights'])->prefix('agency/client-reports')->group(function () {
    Route::get('/', [\App\Http\Controllers\ClientReportController::class, 'index']);
    Route::get('/{client}', [\App\Http\Controllers\ClientReportController::class, 'show'])->whereNumber('client');
});
Route::middleware(['web', 'auth', 'role:agency_owner', 'agency.active', 'throttle:work-order'])->prefix('agency/client-reports')->group(function () {
    Route::post('/{client}/summary', [\App\Http\Controllers\ClientReportController::class, 'summarize'])->whereNumber('client');
    Route::post('/{client}/shares', [\App\Http\Controllers\ClientReportController::class, 'share'])->whereNumber('client');
    Route::post('/shares/{share}/revoke', [\App\Http\Controllers\ClientReportController::class, 'revoke'])->whereNumber('share');
});
Route::middleware(['web', 'throttle:public-branding'])->get('/public/client-reports/{token}', [\App\Http\Controllers\ClientReportController::class, 'shared'])
    ->where('token', '[A-Za-z0-9]{48}');
// What a report means: against the period before, forecasts and facts (free); "Summarize with AI" (owner, one use).
Route::middleware(['web', 'auth', 'role:agency_owner,agency_client', 'agency.active', 'throttle:insights'])->get('/agency/reports/{type}/insights', [\App\Http\Controllers\ReportInsightsController::class, 'show'])
    ->whereIn('type', ['overview', 'employees', 'projects', 'tickets']);
Route::middleware(['web', 'auth', 'role:agency_owner', 'agency.active', 'throttle:work-order'])->post('/agency/reports/{type}/insights/summary', [\App\Http\Controllers\ReportInsightsController::class, 'summarize'])
    ->whereIn('type', ['overview', 'employees', 'projects', 'tickets']);

// Manager screen: the people of the agencies someone is account manager of. Everyone else gets "not found".
Route::middleware(['web', 'auth', 'role:admin,employee', 'throttle:insights'])->prefix('manager')->group(function () {
    Route::get('/day', [\App\Http\Controllers\ManagerController::class, 'day']);
    Route::get('/week', [\App\Http\Controllers\ManagerController::class, 'week']);
    Route::get('/salaries', [\App\Http\Controllers\ManagerController::class, 'salaries']);
    // Tickets in the projects of the manager's own agencies.
    Route::get('/projects', [\App\Http\Controllers\ManagerTicketController::class, 'projects']);
    Route::post('/projects/{workItem}/tickets', [\App\Http\Controllers\ManagerTicketController::class, 'add'])->whereNumber('workItem')->middleware('throttle:work-order');
    Route::patch('/projects/{workItem}/tickets/reorder', [\App\Http\Controllers\ManagerTicketController::class, 'order'])->whereNumber('workItem')->middleware('throttle:work-order');
    // Lending a ticket's work to someone else in the manager's team, and taking it back.
    Route::get('/tickets/{ticket}/helpers', [\App\Http\Controllers\ManagerTicketController::class, 'helpers'])->whereNumber('ticket');
    Route::post('/tickets/{ticket}/approve', [\App\Http\Controllers\ManagerTicketController::class, 'approve'])->whereNumber('ticket')->middleware('throttle:work-order');
    Route::post('/tickets/{ticket}/loan',[\App\Http\Controllers\ManagerTicketController::class, 'lend'])->whereNumber('ticket')->middleware('throttle:work-order');
    Route::delete('/loans/{loan}', [\App\Http\Controllers\ManagerTicketController::class, 'takeBack'])->whereNumber('loan')->middleware('throttle:work-order');
});

Route::middleware(['web', 'auth', 'role:admin'])->group(function () {
    Route::get('/admin/managers/day', [\App\Http\Controllers\ManagerController::class, 'overview'])->middleware('throttle:insights');
    Route::get('/admin/managers/week', [\App\Http\Controllers\ManagerController::class, 'figures'])->middleware('throttle:insights');
    Route::get('/admin/managers/{manager}/day', [\App\Http\Controllers\ManagerController::class, 'managerDay'])->whereNumber('manager')->middleware('throttle:insights');
    Route::get('/admin/managers/{manager}/week', [\App\Http\Controllers\ManagerController::class, 'managerWeek'])->whereNumber('manager')->middleware('throttle:insights');
    Route::get('/admin/users',[AdminUserController::class, 'adminUsers']);
    Route::patch('/admin/users/{adminUser}', [AdminUserController::class, 'updateAdminUser']);
    Route::delete('/admin/users/{adminUser}', [AdminUserController::class, 'deleteAdminUser']);
    // Agency onboarding wizard, drafts, contract files and plans (admin only).
    Route::post('/admin/agency-owners', [AdminAgencyOwnerController::class, 'store'])->middleware('throttle:auth-admin-signup');
    Route::get('/admin/employees/available', [AdminAgencyOwnerController::class, 'availableEmployees']);
    Route::get('/admin/account-managers', [AdminAgencyOwnerController::class, 'accountManagers']);
    Route::get('/admin/plans', [AdminPlanController::class, 'index']);
    Route::post('/admin/plans', [AdminPlanController::class, 'store']);
    Route::patch('/admin/plans/{plan}', [AdminPlanController::class, 'update'])->whereNumber('plan');
    Route::post('/admin/agencies/{agency}/activate', [AdminAgencyController::class, 'activate'])->whereNumber('agency');
    Route::put('/admin/agencies/{agency}/contract', [AdminAgencyController::class, 'updateContract'])->whereNumber('agency');
    Route::post('/admin/agencies/{agency}/employees', [AdminAgencyController::class, 'assignEmployee'])->whereNumber('agency');
    Route::patch('/admin/agencies/{agency}/details', [AdminAgencyController::class, 'updateDetails'])->whereNumber('agency');
    Route::patch('/admin/agencies/{agency}/branding', [AdminAgencyController::class, 'updateBranding'])->whereNumber('agency');
    Route::post('/admin/agencies/{agency}/logo', [AdminAgencyController::class, 'uploadLogo'])->whereNumber('agency')->middleware('throttle:attachments');
    Route::post('/admin/agencies/{agency}/contract-documents', [ContractDocumentController::class, 'store'])->whereNumber('agency')->middleware('throttle:attachments');
    Route::get('/admin/agencies/{agency}/contract-documents/{document}', [ContractDocumentController::class, 'download'])->whereNumber(['agency', 'document']);
    Route::get('/admin/agencies', [AdminAgencyController::class, 'index']);
    Route::get('/admin/agencies/{agency}', [AdminAgencyController::class, 'show'])->whereNumber('agency');
    Route::patch('/admin/agencies/{agency}', [AdminUserController::class, 'updateAdminAgency']);
    Route::get('/admin/time-summary', [TimeSummaryController::class, 'admin']);
    Route::get('/admin/dashboard', [WorkItemController::class, 'adminDashboard']);
    Route::get('/admin/projects', [WorkItemController::class, 'adminIndex']);
    Route::get('/admin/projects/{workItem}', [WorkItemController::class, 'adminShow']);
    Route::get('/admin/employees/{employee}/queue', [QueueController::class, 'admin'])->whereNumber('employee');
    Route::get('/admin/rush-requests', [AdminRushRequestController::class, 'index']);
    Route::post('/admin/rush-requests/{id}/quote', [AdminRushRequestController::class, 'quote'])->whereNumber('id');
    Route::post('/admin/rush-requests/{id}/reject', [AdminRushRequestController::class, 'reject'])->whereNumber('id');
    Route::get('/admin/charges', [AdminRushRequestController::class, 'charges']);
    // Employee performance reviews (off unless config/performance.php switches them on): scorecards, an AI draft, the human review, bonus advice.
    Route::get('/admin/performance', [\App\Http\Controllers\AdminPerformanceController::class, 'index'])->middleware('throttle:insights');
    Route::get('/admin/performance/{employee}', [\App\Http\Controllers\AdminPerformanceController::class, 'show'])->whereNumber('employee')->middleware('throttle:insights');
    Route::post('/admin/performance/{employee}/draft', [\App\Http\Controllers\AdminPerformanceController::class, 'draft'])->whereNumber('employee')->middleware('throttle:work-order');
    Route::put('/admin/performance/{employee}/review', [\App\Http\Controllers\AdminPerformanceController::class, 'review'])->whereNumber('employee')->middleware('throttle:work-order');
    Route::post('/admin/performance/{employee}/publish', [\App\Http\Controllers\AdminPerformanceController::class, 'publish'])->whereNumber('employee')->middleware('throttle:work-order');
    Route::post('/admin/performance/{employee}/bonus-decision', [\App\Http\Controllers\AdminPerformanceController::class, 'decide'])->whereNumber('employee')->middleware('throttle:work-order');
    // How many AI uses a day an agency's plan includes (empty = the general limit).
    Route::patch('/admin/agencies/{agency}/staff-alias', [\App\Http\Controllers\AdminAgencyController::class, 'updateStaffAlias'])->whereNumber('agency')->middleware('throttle:work-order');
    Route::patch('/admin/agencies/{agency}/ai-limit', [\App\Http\Controllers\AdminAgencyController::class, 'updateAiLimit'])->whereNumber('agency')->middleware('throttle:work-order');
    // Agencies that need a look, with the reasons (read only).
    Route::get('/admin/agency-health', \App\Http\Controllers\AdminAgencyHealthController::class);
    // The on-call rota of our own team (who is told first about a critical support ticket).
    Route::get('/admin/on-call', [\App\Http\Controllers\AdminOnCallController::class, 'index']);
    Route::post('/admin/on-call/shifts', [\App\Http\Controllers\AdminOnCallController::class, 'store'])->middleware('throttle:work-order');
    Route::delete('/admin/on-call/shifts/{shift}', [\App\Http\Controllers\AdminOnCallController::class, 'destroy'])->whereNumber('shift')->middleware('throttle:work-order');
    Route::get('/admin/assignments', [EmployeeAssignmentController::class, 'adminIndex']);
    Route::delete('/admin/assignments/{assignment}', [EmployeeAssignmentController::class, 'adminDestroy']);
    Route::get('/admin/tickets', [TicketController::class, 'adminIndex']);
    Route::get('/admin/tickets/summary', [\App\Http\Controllers\AdminTicketOverviewController::class, 'summary']);
    Route::get('/admin/tickets/export', [\App\Http\Controllers\AdminTicketOverviewController::class, 'export']);
    Route::get('/admin/tickets/assignees', [\App\Http\Controllers\AdminTicketOverviewController::class, 'assignees']);
    Route::get('/admin/employees/{id}/activity', [AdminEmployeeActivityController::class, 'activity'])->whereNumber('id');
    Route::get('/admin/employees/{id}/performance', [AdminEmployeeActivityController::class, 'performance'])->whereNumber('id');

    // Employee profiles (personal, employment, finance, documents). Admin only; sensitive reads are audited.
    Route::post('/admin/employees', [AdminEmployeeController::class, 'store'])->middleware('throttle:auth-admin-signup');
    // "Describe the new employee": fills the form only; creating stays the request above.
    Route::get('/admin/employee-assistant', [\App\Http\Controllers\AdminEmployeeAssistantController::class, 'status']);
    Route::post('/admin/employee-assistant', [\App\Http\Controllers\AdminEmployeeAssistantController::class, 'prepare'])->middleware('throttle:work-order');
    Route::get('/admin/employees/{id}', [AdminEmployeeController::class, 'show'])->whereNumber('id');
    Route::patch('/admin/employees/{id}', [AdminEmployeeController::class, 'update'])->whereNumber('id');
    Route::post('/admin/employees/{id}/reveal-cnic', [AdminEmployeeController::class, 'revealCnic'])
        ->whereNumber('id')->middleware('throttle:sensitive-reveal');
    Route::post('/admin/employees/{id}/photo', [AdminEmployeeController::class, 'uploadPhoto'])
        ->whereNumber('id')->middleware('throttle:attachments');
    Route::delete('/admin/employees/{id}/photo', [AdminEmployeeController::class, 'deletePhoto'])->whereNumber('id');
    Route::post('/admin/employees/{id}/documents', [EmployeeDocumentController::class, 'store'])
        ->whereNumber('id')->middleware('throttle:attachments');
    Route::get('/admin/employees/{id}/documents/{document}', [EmployeeDocumentController::class, 'download'])
        ->whereNumber(['id', 'document']);
    Route::patch('/admin/employees/{id}/documents/{document}/verify', [EmployeeDocumentController::class, 'verify'])
        ->whereNumber(['id', 'document']);
    Route::patch('/admin/employees/{id}/documents/{document}/share', [EmployeeDocumentController::class, 'share'])
        ->whereNumber(['id', 'document']);
    Route::delete('/admin/employees/{id}/documents/{document}', [EmployeeDocumentController::class, 'destroy'])
        ->whereNumber(['id', 'document']);
    // Draft appointment letters and employment contracts (salary and full CNIC: audited, never cached).
    Route::get('/admin/employees/{id}/letters', [\App\Http\Controllers\AdminEmployeeLetterController::class, 'show'])->whereNumber('id');
    Route::patch('/admin/employees/{id}/letters', [\App\Http\Controllers\AdminEmployeeLetterController::class, 'update'])->whereNumber('id');
    Route::get('/admin/employees/{id}/letters/{type}/{format}', [\App\Http\Controllers\AdminEmployeeLetterController::class, 'file'])
        ->whereNumber('id')->whereIn('type', \App\Services\Letters\LetterTemplates::ALL)->whereIn('format', ['pdf', 'docx'])
        ->middleware('throttle:letters');
});

Route::middleware('web')->group(function () {
    Route::get('/tickets/key/{key}', [TicketController::class, 'showByKey'])
        ->middleware(['auth']);
    Route::get('/tickets/{ticket}/timeline', [TicketController::class, 'timeline'])
        ->middleware(['auth']);
    Route::post('/tickets/{ticket}/transitions', [TicketController::class, 'transition'])
        ->middleware(['auth']);
    // Review package (employee), the two reviews (our admin, then the agency) and the thread of both.
    Route::get('/tickets/{ticket}/submissions', [\App\Http\Controllers\TicketReviewController::class, 'index'])->whereNumber('ticket')->middleware(['auth']);
    Route::post('/tickets/{ticket}/submissions', [\App\Http\Controllers\TicketReviewController::class, 'submit'])->whereNumber('ticket')->middleware(['auth', 'role:employee', 'throttle:work-order']);
    Route::post('/tickets/{ticket}/reviews', [\App\Http\Controllers\TicketReviewController::class, 'review'])->whereNumber('ticket')->middleware(['auth', 'role:admin,agency_owner,agency_client', 'throttle:work-order']);
    Route::get('/tickets/{ticket}/attachments', [AttachmentController::class, 'index'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    Route::post('/tickets/{ticket}/links', [AttachmentController::class, 'storeLink'])->whereNumber('ticket')
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin', 'throttle:attachments']);
    Route::post('/tickets/{ticket}/attachments', [AttachmentController::class, 'store'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin', 'throttle:attachments']);
    Route::get('/attachments/{attachment}/signed-url', [AttachmentController::class, 'signedUrl'])->whereNumber('attachment')
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    Route::get('/attachments/{attachment}/signed', [AttachmentController::class, 'signed'])->whereNumber('attachment')->name('attachments.signed')
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin', 'signed']);
    Route::get('/attachments/{attachment}/download', [AttachmentController::class, 'download'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    Route::get('/tickets/{ticket}/comments', [TicketController::class, 'comments'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    Route::post('/tickets/{ticket}/comments', [TicketController::class, 'comment'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    // Share access: logins the agency gives for one ticket.
    Route::get('/tickets/{ticket}/access', [\App\Http\Controllers\TicketAccessEntryController::class, 'index'])->whereNumber('ticket')->middleware(['auth']);
    Route::post('/tickets/{ticket}/access', [\App\Http\Controllers\TicketAccessEntryController::class, 'store'])->whereNumber('ticket')->middleware(['auth', 'throttle:work-order']);
    Route::delete('/tickets/{ticket}/access/{entry}', [\App\Http\Controllers\TicketAccessEntryController::class, 'destroy'])->whereNumber(['ticket', 'entry'])->middleware(['auth']);
    // Client conversations: the admin and account managers read them and check held messages.
    Route::get('/client-conversations', [\App\Http\Controllers\ClientConversationController::class, 'index'])->middleware(['auth', 'role:admin,employee']);
    Route::post('/client-conversations/{check}/approve', [\App\Http\Controllers\ClientConversationController::class, 'approve'])->whereNumber('check')->middleware(['auth', 'role:admin,employee']);
    Route::post('/client-conversations/{check}/reject', [\App\Http\Controllers\ClientConversationController::class, 'reject'])->whereNumber('check')->middleware(['auth', 'role:admin,employee']);
    Route::patch('/tickets/{ticket}/status', [TicketController::class, 'updateStatus'])
        ->middleware(['auth', 'role:employee']);
    // Work order: the assigned employee delivers and flags a blocker; the employee or the agency ticks the checklist.
    Route::patch('/tickets/{ticket}/delivery', [TicketDetailsController::class, 'delivery'])
        ->whereNumber('ticket')->middleware(['auth', 'role:employee', 'throttle:work-order']);
    Route::patch('/tickets/{ticket}/blocked', [TicketDetailsController::class, 'blocked'])
        ->whereNumber('ticket')->middleware(['auth', 'role:employee', 'throttle:work-order']);
    Route::patch('/tickets/{ticket}/checklist/{item}', [TicketDetailsController::class, 'toggleChecklist'])
        ->whereNumber(['ticket', 'item'])->middleware(['auth', 'role:employee,agency_owner,agency_client', 'throttle:work-order']);
});

Route::middleware(['web', 'auth', 'role:employee'])->group(function () {
    Route::post('/employee/heartbeat', [EmployeeHeartbeatController::class, 'store'])->middleware('throttle:heartbeat');
    Route::get('/employee/monitoring-policy', [MonitoringConsentController::class, 'show']);
    Route::post('/employee/monitoring-policy/accept', [MonitoringConsentController::class, 'accept']);
    Route::get('/work-items/mine', [WorkItemController::class, 'mine']);
    Route::post('/work-items/{workItem}/start', [WorkItemController::class, 'start'])->whereNumber('workItem');
    Route::post('/work-items/{workItem}/time/start', [TimeController::class, 'startProject'])->whereNumber('workItem');
    Route::post('/work-items/{workItem}/time', [TimeController::class, 'storeProject'])->whereNumber('workItem');
    Route::post('/work-items/{workItem}/finish', [WorkItemController::class, 'finish'])->whereNumber('workItem');
    Route::get('/work-items/mine/tickets', [TicketController::class, 'mine']);
    Route::get('/work-items/mine/queue', [QueueController::class, 'mine']);
    // Ask the agency for more hours on one of my tickets, or withdraw the request.
    Route::post('/tickets/{ticket}/hours-requests', [HoursRequestController::class, 'store'])->whereNumber('ticket')->middleware('throttle:hours-request');
    Route::patch('/hours-requests/{id}/cancel', [HoursRequestController::class, 'cancel'])->whereNumber('id');
});

// Notifications for the signed-in user (any role). Everything is scoped to the caller.
Route::middleware(['web', 'auth', 'throttle:notifications'])->prefix('notifications')->group(function () {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('/preferences', [NotificationController::class, 'preferences']);
    Route::put('/preferences', [NotificationController::class, 'updatePreferences']);
    Route::post('/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/{notification}/read', [NotificationController::class, 'markRead']);
});

// Time tracking. Logging is for the assigned employee; admins may only correct entries (with a reason).
Route::middleware('web')->group(function () {
    Route::get('/tickets/{ticket}/time', [TimeController::class, 'ticket'])
        ->middleware(['auth', 'role:agency_owner,agency_client,employee,admin']);
    Route::post('/tickets/{ticket}/time/start', [TimeController::class, 'start'])
        ->middleware(['auth', 'role:employee']);
    Route::post('/tickets/{ticket}/time', [TimeController::class, 'store'])
        ->middleware(['auth', 'role:employee']);
    Route::post('/time/stop', [TimeController::class, 'stop'])->middleware(['auth', 'role:employee']);
    Route::get('/time/active', [TimeController::class, 'active'])->middleware(['auth', 'role:employee']);
    Route::get('/time/week', [TimeController::class, 'week'])->middleware(['auth', 'role:employee']);
    Route::patch('/time/{entry}', [TimeController::class, 'update'])->middleware(['auth', 'role:employee,admin']);
    Route::delete('/time/{entry}', [TimeController::class, 'destroy'])->middleware(['auth', 'role:employee,admin']);
});

// Files on a project brief (private disk, authorised per request).
Route::middleware('web')->group(function () {
    Route::get('/projects/{workItem}/attachments', [ProjectAttachmentController::class, 'index'])
        ->middleware(['auth', 'role:agency_owner,agency_client,agency_member,employee,admin']);
    Route::post('/projects/{workItem}/attachments', [ProjectAttachmentController::class, 'store'])
        ->middleware(['auth', 'role:agency_owner,agency_client,agency_member,employee,admin', 'throttle:attachments']);
    Route::get('/project-attachments/{attachment}/download', [ProjectAttachmentController::class, 'download'])
        ->middleware(['auth', 'role:agency_owner,agency_client,agency_member,employee,admin']);
    Route::delete('/project-attachments/{attachment}', [ProjectAttachmentController::class, 'destroy'])
        ->middleware(['auth', 'role:agency_owner,agency_client,agency_member,employee,admin']);
});

// Employee feedback: the agency owner writes (and edits for a few days), clients read, the employee reads and replies once, admins read and may remove.
Route::middleware(['web', 'auth', 'role:agency_owner,agency_client', 'agency.active'])->prefix('agency')->group(function () {
    // A ticket's "Next action": one click, owner only (undo and the activity feed are the projects').
    Route::post('/tickets/{ticket}/actions/draft', [\App\Http\Controllers\TicketActionController::class, 'draft'])->whereNumber('ticket')->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::post('/tickets/{ticket}/actions', [\App\Http\Controllers\TicketActionController::class, 'store'])->whereNumber('ticket')->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::get('/feedback/form', [\App\Http\Controllers\EmployeeFeedbackController::class, 'form']);
    Route::get('/feedback/summary', [\App\Http\Controllers\EmployeeFeedbackController::class, 'agencySummary']);
    Route::get('/employees/{employee}/feedback', [\App\Http\Controllers\EmployeeFeedbackController::class, 'agencyIndex'])->whereNumber('employee');
    Route::post('/employees/{employee}/feedback', [\App\Http\Controllers\EmployeeFeedbackController::class, 'store'])->whereNumber('employee')->middleware(['role:agency_owner', 'throttle:work-order']);
    Route::patch('/feedback/{id}', [\App\Http\Controllers\EmployeeFeedbackController::class, 'update'])->whereNumber('id')->middleware(['role:agency_owner', 'throttle:work-order']);
});
Route::middleware(['web', 'auth', 'role:employee'])->prefix('my')->group(function () {
    Route::get('/feedback', [\App\Http\Controllers\EmployeeFeedbackController::class, 'mine']);
    Route::post('/feedback/{id}/reply', [\App\Http\Controllers\EmployeeFeedbackController::class, 'reply'])->whereNumber('id')->middleware('throttle:work-order');
});
Route::middleware(['web', 'auth', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('/assistant-turns', [\App\Http\Controllers\AdminAssistantTurnController::class, 'index']);
    Route::get('/feedback/summary', [\App\Http\Controllers\EmployeeFeedbackController::class, 'adminSummary']);
    Route::get('/employees/{id}/feedback', [\App\Http\Controllers\EmployeeFeedbackController::class, 'adminShow'])->whereNumber('id');
    Route::get('/company-feedback/form', [\App\Http\Controllers\EmployeeFeedbackController::class, 'companyForm']);
    Route::post('/employees/{id}/feedback', [\App\Http\Controllers\EmployeeFeedbackController::class, 'companyStore'])->whereNumber('id')->middleware('throttle:work-order');
    Route::patch('/company-feedback/{id}', [\App\Http\Controllers\EmployeeFeedbackController::class, 'companyUpdate'])->whereNumber('id')->middleware('throttle:work-order');
    Route::delete('/feedback/{id}', [\App\Http\Controllers\EmployeeFeedbackController::class, 'remove'])->whereNumber('id')->middleware('throttle:work-order');
});

// The in-app assistant: role-specific preset questions answered from the database (every role).
Route::middleware(['web', 'auth', 'throttle:insights'])->prefix('assistant')->group(function () {
    Route::get('/questions', [AssistantController::class, 'questions']);
    Route::post('/ask', [AssistantController::class, 'ask']);
    // Typed questions (agency owners and clients). The first is answered by rules; only "chat/ai" can reach the AI.
    Route::post('/chat', \App\Http\Controllers\ChatController::class);
    Route::post('/turns/{turn}/feedback', \App\Http\Controllers\ChatFeedbackController::class);
    Route::get('/chat/ai', [\App\Http\Controllers\ChatAiController::class, 'status']);
    Route::post('/chat/ai', [\App\Http\Controllers\ChatAiController::class, 'ask'])->middleware('throttle:work-order');
    // The AI conversation, where it is switched on.
    Route::post('/talk', \App\Http\Controllers\TalkController::class)->middleware('throttle:work-order');
});

// Private reports: an employee writes to one administrator; only those two can reach it (see PrivateReportController).
Route::middleware(['web', 'auth', 'role:employee'])->prefix('my/private-reports')->group(function () {
    $c = \App\Http\Controllers\PrivateReportController::class;
    Route::get('/options', [$c, 'options']);
    Route::get('/', [$c, 'mine']);
    Route::post('/', [$c, 'store'])->middleware('throttle:work-order');
    Route::get('/{report}', [$c, 'showMine'])->whereNumber('report');
    Route::post('/{report}/messages', [$c, 'replyMine'])->whereNumber('report')->middleware('throttle:work-order');
    Route::get('/{report}/files/{file}', [$c, 'downloadMine'])->whereNumber(['report', 'file']);
});
Route::middleware(['web', 'auth', 'role:admin'])->prefix('admin/private-reports')->group(function () {
    $c = \App\Http\Controllers\PrivateReportController::class;
    Route::get('/', [$c, 'inbox']);
    Route::get('/{report}', [$c, 'show'])->whereNumber('report');
    Route::post('/{report}/messages', [$c, 'reply'])->whereNumber('report')->middleware('throttle:work-order');
    Route::get('/{report}/files/{file}', [$c, 'download'])->whereNumber(['report', 'file']);
    Route::patch('/{report}', [$c, 'update'])->whereNumber('report')->middleware('throttle:work-order');
});

// The employee's own dashboard: what to answer, requests, announcements, documents, the team, my data and notices.
Route::middleware(['web', 'auth', 'role:employee'])->prefix('my')->whereNumber(['id', 'file', 'document'])->group(function () {
    $me = \App\Http\Controllers\MyRecordsController::class;
    Route::get('/home', [$me, 'home']);
    Route::get('/documents', [$me, 'documents']);
    Route::get('/documents/{document}/download', [$me, 'download']);
    Route::get('/team', [$me, 'team']);
    Route::get('/data', [$me, 'data']);
    Route::get('/pay', [\App\Http\Controllers\SalaryController::class, 'mine'])->middleware('throttle:insights');
    Route::get('/pay/{invoice}/pdf', [\App\Http\Controllers\SalaryController::class, 'download'])->whereNumber('invoice')->middleware('throttle:insights');

    $status = \App\Http\Controllers\WorkStatusController::class;
    Route::get('/status', [$status, 'show']);
    Route::post('/status', [$status, 'store'])->middleware('throttle:work-order');
    Route::delete('/status', [$status, 'destroy'])->middleware('throttle:work-order');

    $desk = \App\Http\Controllers\EmployeeRequestController::class;
    Route::get('/requests/options', [$desk, 'options']);
    Route::get('/requests', [$desk, 'mine']);
    Route::post('/requests', [$desk, 'store'])->middleware('throttle:work-order');
    Route::get('/requests/{id}', [$desk, 'showMine']);
    Route::post('/requests/{id}/messages', [$desk, 'replyMine'])->middleware('throttle:work-order');
    Route::post('/requests/{id}/cancel', [$desk, 'cancel'])->middleware('throttle:work-order');
    Route::get('/requests/{id}/files/{file}', [$desk, 'download']);

    $news = \App\Http\Controllers\AnnouncementController::class;
    Route::get('/announcements', [$news, 'mine']);
    Route::post('/announcements/{id}/acknowledge', [$news, 'acknowledge'])->middleware('throttle:work-order');

    $presence = \App\Http\Controllers\PresenceController::class;
    Route::get('/notices', [$presence, 'mine']);
    Route::post('/presence/{id}/explain', [$presence, 'explain'])->middleware('throttle:work-order');
    Route::post('/notices/{id}/acknowledge', [$presence, 'acknowledge'])->middleware('throttle:work-order');
    Route::post('/notices/{id}/replies', [$presence, 'replyMine'])->middleware('throttle:work-order');
});
Route::middleware(['web', 'auth', 'role:admin'])->prefix('admin')->whereNumber(['id', 'file'])->group(function () {
    $desk = \App\Http\Controllers\EmployeeRequestController::class;
    Route::get('/employee-requests', [$desk, 'inbox']);
    Route::get('/employee-requests/{id}', [$desk, 'show']);
    Route::post('/employee-requests/{id}/messages', [$desk, 'reply'])->middleware('throttle:work-order');
    Route::post('/employee-requests/{id}/decision', [$desk, 'decide'])->middleware('throttle:work-order');
    Route::patch('/employee-requests/{id}/assignee', [$desk, 'assign'])->middleware('throttle:work-order');
    Route::get('/employee-requests/{id}/files/{file}', [$desk, 'download']);

    $news = \App\Http\Controllers\AnnouncementController::class;
    Route::get('/announcements', [$news, 'index']);
    Route::post('/announcements', [$news, 'store'])->middleware('throttle:work-order');
    Route::get('/announcements/{id}', [$news, 'show']);
    Route::post('/announcements/{id}/archive', [$news, 'archive'])->middleware('throttle:work-order');

    $presence = \App\Http\Controllers\PresenceController::class;
    Route::get('/presence/cases', [$presence, 'cases']);
    Route::post('/presence/cases/{id}/decision', [$presence, 'decide'])->middleware('throttle:work-order');
    Route::get('/notices', [$presence, 'notices']);
    Route::post('/notices', [$presence, 'issue'])->middleware('throttle:work-order');
    Route::post('/notices/{id}/replies', [$presence, 'reply'])->middleware('throttle:work-order');
});

// Attendance. Employees: their own check-in, check-out, breaks, history, corrections and leave. Admins: the board, records,
// requests, settings and reports. See docs/attendance-module.md.
Route::middleware(['web', 'auth', 'role:employee'])->prefix('attendance')->group(function () {
    Route::get('/today', [\App\Http\Controllers\AttendanceController::class, 'today']);
    Route::post('/check-in', [\App\Http\Controllers\AttendanceController::class, 'checkIn'])->middleware('throttle:attendance');
    Route::post('/check-out', [\App\Http\Controllers\AttendanceController::class, 'checkOut'])->middleware('throttle:attendance');
    Route::post('/break/start', [\App\Http\Controllers\AttendanceController::class, 'startBreak'])->middleware('throttle:attendance');
    Route::post('/break/end', [\App\Http\Controllers\AttendanceController::class, 'endBreak'])->middleware('throttle:attendance');
    Route::get('/days', [\App\Http\Controllers\AttendanceController::class, 'days']);
    Route::get('/corrections', [\App\Http\Controllers\AttendanceController::class, 'corrections']);
    Route::post('/corrections', [\App\Http\Controllers\AttendanceController::class, 'storeCorrection'])->middleware('throttle:work-order');
    Route::delete('/corrections/{correction}', [\App\Http\Controllers\AttendanceController::class, 'cancelCorrection'])->whereNumber('correction');
    Route::get('/leave', [\App\Http\Controllers\AttendanceController::class, 'leave']);
    Route::post('/leave', [\App\Http\Controllers\AttendanceController::class, 'storeLeave'])->middleware('throttle:work-order');
    Route::delete('/leave/{leave}', [\App\Http\Controllers\AttendanceController::class, 'cancelLeave'])->whereNumber('leave');
    Route::post('/leave/{leave}/work', [\App\Http\Controllers\AttendanceController::class, 'workOnLeave'])->whereNumber('leave')->middleware('throttle:work-order');
    Route::get('/devices', [\App\Http\Controllers\AttendanceController::class, 'devices']);
    Route::delete('/devices/{device}', [\App\Http\Controllers\AttendanceController::class, 'removeDevice'])->whereNumber('device');
    $phone = \App\Http\Controllers\AttendancePhoneController::class;
    Route::get('/phones', [$phone, 'index']);
    Route::post('/phones/options', [$phone, 'options'])->middleware('throttle:attendance-phone');
    Route::post('/phones', [$phone, 'store'])->middleware('throttle:attendance-phone');
    Route::post('/phones/{phone}/lost', [$phone, 'lost'])->whereNumber('phone')->middleware('throttle:work-order');
    Route::post('/phone-challenge', [$phone, 'challenge'])->middleware('throttle:attendance');
    // The work computer (laptop or PC): registered with its own unlock, approved by an administrator, verified at check-in.
    $computer = \App\Http\Controllers\AttendanceComputerController::class;
    Route::get('/computers', [$computer, 'index']);
    Route::post('/computers/options', [$computer, 'options'])->middleware('throttle:attendance-phone');
    Route::post('/computers', [$computer, 'store'])->middleware('throttle:attendance-phone');
    Route::post('/computers/{computer}/lost', [$computer, 'lost'])->whereNumber('computer')->middleware('throttle:work-order');
    Route::post('/computer-challenge', [$computer, 'challenge'])->middleware('throttle:attendance');
    Route::post('/computer/verify', [$computer, 'verify'])->middleware('throttle:attendance');
});
Route::middleware(['web', 'auth', 'role:admin'])->prefix('admin/attendance')->group(function () {
    $c = \App\Http\Controllers\AdminAttendanceController::class;
    Route::get('/overview', [$c, 'overview']);
    Route::get('/employees', [$c, 'employees']);
    Route::get('/employees/{employee}', [$c, 'employeeMonth'])->whereNumber('employee');
    Route::get('/records', [$c, 'records']);
    Route::put('/records', [$c, 'saveRecord'])->middleware('throttle:work-order');
    Route::delete('/records', [$c, 'deleteRecord'])->middleware('throttle:work-order');
    Route::get('/corrections', [$c, 'corrections']);
    Route::post('/corrections/{correction}/approve', [$c, 'approveCorrection'])->whereNumber('correction')->middleware('throttle:work-order');
    Route::post('/corrections/{correction}/reject', [$c, 'rejectCorrection'])->whereNumber('correction')->middleware('throttle:work-order');
    Route::get('/leave', [$c, 'leave']);
    Route::post('/leave/{leave}/approve', [$c, 'approveLeave'])->whereNumber('leave')->middleware('throttle:work-order');
    Route::post('/leave/{leave}/reject', [$c, 'rejectLeave'])->whereNumber('leave')->middleware('throttle:work-order');
    Route::delete('/leave/{leave}', [$c, 'cancelLeave'])->whereNumber('leave')->middleware('throttle:work-order');
    Route::get('/extra', [$c, 'extra']);
    Route::post('/extra/{record}/{decision}', [$c, 'decideExtra'])->whereNumber('record')->middleware('throttle:work-order');
    Route::post('/leave/{leave}/work/{decision}', [$c, 'decideWork'])->whereNumber('leave')->middleware('throttle:work-order');
    $x = \App\Http\Controllers\AttendanceExtrasController::class;
    Route::get('/insights', [$x, 'insights'])->middleware('throttle:insights');
    Route::get('/months', [$x, 'months']);
    $pay = \App\Http\Controllers\SalaryController::class;
    Route::get('/months/{month}/invoices', [$pay, 'month'])->where('month', '\d{4}-(0[1-9]|1[0-2])');
    Route::post('/months/{month}/invoices', [$pay, 'issue'])->where('month', '\d{4}-(0[1-9]|1[0-2])')->middleware('throttle:work-order');
    Route::get('/invoices/{invoice}/pdf', [$pay, 'adminDownload'])->whereNumber('invoice')->middleware('throttle:insights');
    Route::post('/months/{month}/close', [$x, 'close'])->where('month', '\d{4}-(0[1-9]|1[0-2])')->middleware('throttle:work-order');
    Route::post('/months/{month}/reopen', [$x, 'reopen'])->where('month', '\d{4}-(0[1-9]|1[0-2])')->middleware('throttle:work-order');
    Route::get('/months/{month}/export/{format}', [$x, 'export'])->where(['month' => '\d{4}-(0[1-9]|1[0-2])', 'format' => 'csv|pdf'])->middleware('throttle:insights');
    Route::get('/allowances', [$c, 'allowances']);
    Route::put('/allowances', [$c, 'saveAllowance']);
    Route::get('/settings', [$c, 'settings']);
    Route::put('/settings', [$c, 'updateSettings']);
    Route::post('/holidays', [$c, 'saveHoliday']);
    Route::delete('/holidays/{holiday}', [$c, 'deleteHoliday'])->whereNumber('holiday');
    Route::put('/schedules/{employee}', [$c, 'saveSchedule'])->whereNumber('employee');
    Route::get('/report', [$c, 'report'])->middleware('throttle:insights');

    // Punch access rules: policy groups, allowed networks, devices and the review queue.
    $a = \App\Http\Controllers\AdminAttendanceAccessController::class;
    Route::get('/access', [$a, 'index']);
    $phones = \App\Http\Controllers\AdminAttendancePhoneController::class;
    Route::get('/access/phones', [$phones, 'index']);
    Route::post('/access/phones/{phone}/approve', [$phones, 'approve'])->whereNumber('phone')->middleware('throttle:work-order');
    Route::post('/access/phones/{phone}/revoke', [$phones, 'revoke'])->whereNumber('phone')->middleware('throttle:work-order');
    Route::post('/access/exemptions', [$phones, 'exempt'])->middleware('throttle:work-order');
    Route::delete('/access/exemptions/{exemption}', [$phones, 'endExemption'])->whereNumber('exemption')->middleware('throttle:work-order');
    Route::put('/access/enabled', [$a, 'setEnabled']);
    Route::post('/access/groups', [$a, 'storeGroup']);
    Route::put('/access/groups/{group}', [$a, 'updateGroup'])->whereNumber('group');
    Route::delete('/access/groups/{group}', [$a, 'deleteGroup'])->whereNumber('group');
    Route::put('/access/groups/{group}/members', [$a, 'setMembers'])->whereNumber('group');
    Route::post('/access/groups/{group}/networks', [$a, 'addNetwork'])->whereNumber('group');
    Route::delete('/access/networks/{network}', [$a, 'deleteNetwork'])->whereNumber('network');
    Route::get('/access/groups/{group}/preview', [$a, 'preview'])->whereNumber('group');
    Route::post('/access/groups/{group}/test', [$a, 'test'])->whereNumber('group');
    Route::get('/access/review', [$a, 'review']);
    Route::post('/access/review/{event}/{decision}', [$a, 'decide'])->whereNumber('event')->middleware('throttle:work-order');
    Route::get('/access/devices', [$a, 'devices']);
    Route::post('/access/devices/{device}/approve', [$a, 'approveDevice'])->whereNumber('device');
    Route::delete('/access/devices/{device}', [$a, 'revokeDevice'])->whereNumber('device');
    Route::get('/access/audits', [$a, 'audits']);
});