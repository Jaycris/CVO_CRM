<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuthorBalanceController;
use App\Http\Controllers\CalendarTodoController;
use App\Http\Controllers\ContractSignatureController;
use App\Http\Controllers\EmailMailboxController;
use App\Http\Controllers\FinanceClientController;
use App\Http\Controllers\FinanceContractController;
use App\Http\Controllers\EndOfShiftReportController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeadGenerationActivityController;
use App\Http\Controllers\LeadSaleCreditController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\PersonalNoteController;
use App\Http\Controllers\ProductionProjectController;
use App\Http\Controllers\ProductionReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RewardController;
use App\Http\Controllers\SalesEndorsementController;
use App\Http\Controllers\SalesPaymentController;
use App\Http\Controllers\SalesActivityController;
use App\Http\Controllers\AgentStatementController;
use App\Http\Controllers\SalesPerformanceController;
use App\Http\Controllers\ServiceCatalogController;
use App\Models\Brand;
use App\Models\CalendarTodo;
use App\Models\DashboardBanner;
use App\Models\Lead;
use App\Models\PersonalNote;
use App\Models\ProductionProject;
use App\Models\SalesEndorsement;
use App\Models\SalesPayment;
use App\Models\SalesTarget;
use App\Models\Team;
use App\Models\User;
use App\Support\BrandScope;
use App\Support\RewardProgress;
use App\Support\SalesMtdCalculator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use App\Http\Controllers\Admin\RolePermissionController;
use App\Http\Controllers\Admin\TrashController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\DashboardBannerController;
use App\Http\Controllers\Admin\RewardController as AdminRewardController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\TeamController;
use App\Http\Controllers\Admin\CommissionProfileController;
use App\Http\Controllers\Admin\CommissionSettingController;
use App\Http\Controllers\Admin\HrisEmployeeLookupController;
use App\Http\Controllers\Admin\SystemSettingController;
use App\Http\Controllers\Admin\SalesMtdDeductionController;
use App\Http\Controllers\Admin\AnnouncementController as AdminAnnouncementController;


Route::get('/', function () {
    return redirect()->route('login');
});

Route::get('/maintenance', MaintenanceController::class)->name('maintenance');
Route::get('/maintenance/preview', [MaintenanceController::class, 'preview'])
    ->middleware('auth')
    ->name('maintenance.preview');

Route::middleware('signed')->group(function () {
    Route::get('/contracts/sign/{endorsement}', [ContractSignatureController::class, 'show'])->name('contracts.sign.show');
    Route::post('/contracts/sign/{endorsement}', [ContractSignatureController::class, 'submit'])->name('contracts.sign.submit');
    Route::get('/contracts/sign/{endorsement}/preview', [ContractSignatureController::class, 'publicPreview'])->name('contracts.sign.preview');
    Route::get('/contracts/sign/{endorsement}/download', [ContractSignatureController::class, 'publicDownload'])->name('contracts.sign.download');
});

Route::get('/dashboard', function () {
    $user = request()->user();
    $roleName = $user?->role?->name;
    $departmentName = $user?->department;
    $isAdmin = $roleName === 'Admin';

    $leadPoolQuery = Lead::query()->whereNull('sales_stage')->whereNull('archived_at')->whereNull('disposed_at');
    if ($departmentName === 'Lead Generation' && ! $isAdmin) {
        $leadPoolQuery->where('lead_source', 'mined');
    }
    BrandScope::apply($leadPoolQuery, $user);
    $verifiedLeadsQuery = (clone $leadPoolQuery)->whereNotNull('verified_at');
    $salesPipelineQuery = Lead::query()
        ->whereNotNull('assigned_to')
        ->whereNull('returned_at')
        ->whereNull('archived_at')
        ->whereNull('disposed_at')
        ->where(function ($query) {
            $query->whereNotNull('sales_stage')
                ->orWhereNull('sales_stage');
        });
    BrandScope::apply($salesPipelineQuery, $user);

    $dashboardCards = match (true) {
        $isAdmin => [
            [
                'label' => 'Total Leads',
                'count' => (clone $leadPoolQuery)->count(),
                'hint' => 'All active lead records',
                'tone' => 'emerald',
            ],
            [
                'label' => 'Total Verified Leads',
                'count' => (clone $verifiedLeadsQuery)->count(),
                'hint' => 'Verified by Lead Generation',
                'tone' => 'amber',
            ],
            [
                'label' => 'Total Successful Transaction',
                'count' => BrandScope::apply(SalesPayment::query(), $user)->where('status', 'Payment Success')->count(),
                'hint' => 'Confirmed payments',
                'tone' => 'sky',
            ],
            [
                'label' => 'Total Completed Project',
                'count' => BrandScope::apply(ProductionProject::query(), $user)->where('status', 'fulfilled')->count(),
                'hint' => 'Completed by Production',
                'tone' => 'rose',
            ],
        ],
        $departmentName === 'Lead Generation' => [
            [
                'label' => 'Total Leads',
                'count' => (clone $leadPoolQuery)->count(),
                'hint' => 'Lead generation pool',
                'tone' => 'emerald',
            ],
            [
                'label' => 'Total Verified Leads',
                'count' => (clone $verifiedLeadsQuery)->count(),
                'hint' => 'Ready for assignment',
                'tone' => 'amber',
            ],
            [
                'label' => 'Total Returned Leads',
                'count' => BrandScope::apply(Lead::query(), $user)->whereNotNull('returned_at')->whereNull('archived_at')->whereNull('disposed_at')->count(),
                'hint' => 'Sent back by Sales',
                'tone' => 'rose',
            ],
            [
                'label' => 'Total Assigned Leads',
                'count' => BrandScope::apply(Lead::query(), $user)->whereNotNull('assigned_to')->whereNull('returned_at')->whereNull('archived_at')->whereNull('disposed_at')->count(),
                'hint' => 'Assigned to Sales',
                'tone' => 'sky',
            ],
        ],
        $departmentName === 'Sales' => [
            [
                'label' => 'Total Assigned Leads',
                'count' => Lead::query()->where('assigned_to', $user?->id)->whereNull('returned_at')->whereNull('archived_at')->whereNull('disposed_at')->count(),
                'hint' => 'Assigned to you',
                'tone' => 'emerald',
            ],
            [
                'label' => 'Total Sold Leads',
                'count' => Lead::query()->where('assigned_to', $user?->id)->where('sales_stage', 'sold')->whereNull('returned_at')->whereNull('archived_at')->whereNull('disposed_at')->count(),
                'hint' => 'Your closed sales',
                'tone' => 'sky',
            ],
            [
                'label' => 'Total Refund',
                'count' => Lead::query()->where('assigned_to', $user?->id)->where('sales_stage', 'refunds')->whereNull('returned_at')->whereNull('archived_at')->whereNull('disposed_at')->count(),
                'hint' => 'Your refund records',
                'tone' => 'rose',
            ],
            [
                'label' => 'Total Completed Project',
                'count' => BrandScope::apply(ProductionProject::query(), $user)
                    ->where('status', 'fulfilled')
                    ->whereHas('endorsement', fn ($query) => $query->where('agent_id', $user?->id))
                    ->count(),
                'hint' => 'Your completed client projects',
                'tone' => 'amber',
            ],
        ],
        $roleName === 'Finance Officer' || $departmentName === 'Finance' => [
            [
                'label' => 'Total Customer',
                'count' => BrandScope::apply(SalesEndorsement::query(), $user)->count(),
                'hint' => 'From sales endorsements',
                'tone' => 'emerald',
            ],
            [
                'label' => 'Total Successful Transaction',
                'count' => BrandScope::apply(SalesPayment::query(), $user)->where('status', 'Payment Success')->count(),
                'hint' => 'Confirmed payments',
                'tone' => 'sky',
            ],
            [
                'label' => 'Total Refund',
                'count' => BrandScope::apply(SalesPayment::query(), $user)->where('status', 'Refund')->count(),
                'hint' => 'Refund records',
                'tone' => 'rose',
            ],
            [
                'label' => 'Total Completed Project',
                'count' => BrandScope::apply(ProductionProject::query(), $user)->where('status', 'fulfilled')->count(),
                'hint' => 'Completed by Production',
                'tone' => 'amber',
            ],
        ],
        default => [
            [
                'label' => 'Total Leads',
                'count' => (clone $leadPoolQuery)->count(),
                'hint' => 'Active lead records',
                'tone' => 'emerald',
            ],
            [
                'label' => 'Sales Pipeline',
                'count' => (clone $salesPipelineQuery)->count(),
                'hint' => 'Assigned sales leads',
                'tone' => 'sky',
            ],
            [
                'label' => 'Total Completed Project',
                'count' => BrandScope::apply(ProductionProject::query(), $user)->where('status', 'fulfilled')->count(),
                'hint' => 'Completed by Production',
                'tone' => 'rose',
            ],
        ],
    };

    $canViewAllMtdRows = $isAdmin
        || $user?->hasPermission('view_all_agent_mtd_directory')
        || $user?->hasPermission('manage_sales_targets');
    $includeOwnCreditsAcrossBrands = ! BrandScope::canAccessAllBrands($user)
        && $departmentName === 'Sales';
    $dashboardBrandId = ($isAdmin || $user->multiple_brands_enabled) ? null : BrandScope::userBrandId($user);
    $dashboardBrandName = $dashboardBrandId
        ? Brand::query()->whereKey($dashboardBrandId)->value('imprint_name')
        : ($isAdmin ? 'Sales Brands' : 'All Brands');
    $salesMtdSummary = SalesMtdCalculator::summary($user, now(), $dashboardBrandId, $includeOwnCreditsAcrossBrands, $isAdmin && ! $dashboardBrandId);
    $canViewHomeSalesMtdSnapshot = $isAdmin
        || (bool) $user?->hasPermission('view_home_sales_mtd_snapshot');
    $homeSalesMtdSummary = $salesMtdSummary;
    $homeSalesMtdBrandName = $dashboardBrandName;

    if ($canViewHomeSalesMtdSnapshot && ! $isAdmin && BrandScope::canAccessAllBrands($user)) {
        $homeSalesMtdSummary = SalesMtdCalculator::summary(null, now(), null, false, true);
        $homeSalesMtdBrandName = 'Sales Brands';
    }

    $salesMtdBrandSnapshots = collect();
    $homeTeamSalesMtdSnapshots = collect();

    if ($isAdmin) {
        $salesMtdBrandSnapshots = Brand::query()
            ->where('is_sales_brand', true)
            ->orderBy('imprint_name')
            ->get()
            ->map(fn (Brand $brand) => [
                'brand' => $brand,
                'summary' => SalesMtdCalculator::summary($user, now(), $brand->id, false)['global'],
            ]);
    }

    if ($canViewHomeSalesMtdSnapshot && Schema::hasColumn('sales_targets', 'team_id')) {
        $homeTeamBrandId = ($isAdmin || BrandScope::canAccessAllBrands($user))
            ? null
            : $dashboardBrandId;
        $homeTeamTargets = SalesTarget::query()
            ->whereDate('target_month', now()->startOfMonth()->toDateString())
            ->where('target_type', 'team')
            ->whereNotNull('team_id')
            ->when($homeTeamBrandId, fn ($query) => $query->where('brand_id', $homeTeamBrandId))
            ->when(! $homeTeamBrandId, fn ($query) => BrandScope::apply($query, $user))
            ->when(! $homeTeamBrandId && BrandScope::canAccessAllBrands($user), function ($query) {
                $query->where(function ($query) {
                    $query->whereNull('brand_id')
                        ->orWhereHas('brand', fn ($query) => $query->where('is_sales_brand', true));
                });
            })
            ->get();
        $homeTeamTargets = SalesMtdCalculator::dashboardTeamTargets($homeTeamTargets);

        $salesDashboardTeams = Team::query()
            ->with(['brand', 'accessibleBrands', 'members' => fn ($query) => $query
                ->where('department', 'Sales')
                ->where('is_commission_eligible', true)
                ->select(['id', 'team_id', 'first_name', 'last_name', 'brand_id', 'multiple_brands_enabled'])
                ->with('accessibleBrands')])
            ->forSalesDashboard()
            ->when($homeTeamBrandId, fn ($query) => BrandScope::applyToTeams($query, [$homeTeamBrandId]))
            ->tap(fn ($query) => BrandScope::apply($query, $user))
            ->orderBy('name')
            ->get();

        $homeTeamSalesMtdSnapshots = $salesDashboardTeams->flatMap(function (Team $team) use ($homeSalesMtdSummary, $homeTeamTargets, $homeTeamBrandId, $user) {
            return Brand::whereIn('id', $team->eligibleBrandIds())->where('is_sales_brand', true)
                ->when($homeTeamBrandId, fn ($query) => $query->whereKey($homeTeamBrandId))
                ->tap(fn ($query) => BrandScope::apply($query, $user, 'id'))->orderBy('imprint_name')->get()
                ->map(function (Brand $brand) use ($team, $homeSalesMtdSummary, $homeTeamTargets) {
                    $mtd = SalesMtdCalculator::teamSalesMtd($team, $homeSalesMtdSummary, $brand->id);
                    $target = (float) $homeTeamTargets->where('team_id', $team->id)
                        ->filter(fn ($target) => (int) ($target->brand_id ?? $team->brand_id) === (int) $brand->id)->sum('amount');
                    $members = $team->members->filter(fn (User $member) => in_array((int) $brand->id, BrandScope::allowedBrandIds($member), true))->count();
                    return ['team' => $team, 'brand' => $brand, 'members' => $members,
                        'mtd' => $mtd, 'target' => $target, 'remaining' => max($target - $mtd, 0),
                        'percent' => $target > 0 ? round($mtd / $target * 100, 2) : 0];
                });
        })->sortByDesc('mtd')->values();

        $homeTeamGlobalTarget = (float) $homeTeamSalesMtdSnapshots->sum('target');
        $homeGlobalMtd = (float) ($homeSalesMtdSummary['global']['mtd'] ?? 0);
        $homeSalesMtdSummary['global'] = [
            'mtd' => $homeGlobalMtd,
            'target' => $homeTeamGlobalTarget,
            'remaining' => max($homeTeamGlobalTarget - $homeGlobalMtd, 0),
            'percent' => $homeTeamGlobalTarget > 0 ? round(($homeGlobalMtd / $homeTeamGlobalTarget) * 100, 2) : 0,
        ];
    }

    $agentCredits = $salesMtdSummary['agentCredits'];

    if (! $canViewAllMtdRows && $user) {
        $agentCredits = $agentCredits->only([$user->id]);
    }

    $agentsById = User::query()
        ->whereIn('id', $agentCredits->keys()->filter()->all())
        ->get(['id', 'first_name', 'last_name'])
        ->keyBy('id');

    $topSalesPerformance = $agentCredits
        // Commission debt can create a summary row even when no sales were made.
        ->filter(fn (array $credit) => (float) ($credit['mtd'] ?? 0) > 0)
        ->map(function (array $credit, $agentId) use ($agentsById) {
            $agent = $agentsById->get((int) $agentId);

            return [
                'agent_name' => trim(($agent?->first_name ?? '') . ' ' . ($agent?->last_name ?? '')) ?: 'Unknown Agent',
                'total_amount' => (float) ($credit['mtd'] ?? 0),
            ];
        })
        ->sortByDesc('total_amount')
        ->take(5)
        ->values();

    $currentMonthTotal = (float) $salesMtdSummary['global']['mtd'];
    $lastMonth = now()->subMonthNoOverflow();
    $lastMonthTotal = (float) SalesMtdCalculator::summary($user, $lastMonth, $dashboardBrandId, $includeOwnCreditsAcrossBrands, $isAdmin && ! $dashboardBrandId)['global']['mtd'];

    $highestMonthlyTotal = max($currentMonthTotal, $lastMonthTotal, 1);
    $monthlySalesComparison = [
        [
            'label' => now()->format('F Y'),
            'short_label' => 'Current Month',
            'total' => $currentMonthTotal,
            'width' => round(($currentMonthTotal / $highestMonthlyTotal) * 100),
            'color' => 'bg-emerald-500',
            'text_color' => 'text-emerald-600 dark:text-emerald-300',
        ],
        [
            'label' => $lastMonth->format('F Y'),
            'short_label' => 'Last Month',
            'total' => $lastMonthTotal,
            'width' => round(($lastMonthTotal / $highestMonthlyTotal) * 100),
            'color' => 'bg-amber-500',
            'text_color' => 'text-amber-600 dark:text-amber-300',
        ],
    ];

    $recentNotes = PersonalNote::where('user_id', $user?->id)
        ->latest('updated_at')
        ->take(3)
        ->get();

    $upcomingCalendarTodos = CalendarTodo::where('user_id', $user?->id)
        ->whereDate('due_date', '>=', now()->toDateString())
        ->whereNull('completed_at')
        ->orderBy('due_date')
        ->orderBy('due_time')
        ->take(5)
        ->get();

    $dashboardBanners = DashboardBanner::query()
        ->with('brand')
        ->currentlyVisible()
        ->visibleFor($user)
        ->latest('starts_at')
        ->latest()
        ->take(2)
        ->get();

    $dashboardRewards = RewardProgress::visibleFor($user, $salesMtdSummary, 8);

    return view('dashboard', compact(
        'dashboardCards',
        'topSalesPerformance',
        'monthlySalesComparison',
        'salesMtdSummary',
        'homeSalesMtdSummary',
        'homeSalesMtdBrandName',
        'canViewHomeSalesMtdSnapshot',
        'dashboardBrandName',
        'salesMtdBrandSnapshots',
        'homeTeamSalesMtdSnapshots',
        'recentNotes',
        'upcomingCalendarTodos',
        'dashboardBanners',
        'dashboardRewards'
    ));
})->middleware(['auth'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::post('/feature-tours/{featureKey}/seen', function (\Illuminate\Http\Request $request, string $featureKey) {
        abort_unless(in_array($featureKey, ['disposed-leads-v1', 'email-menu-v1'], true), 404);

        \Illuminate\Support\Facades\DB::table('feature_tour_views')->updateOrInsert(
            [
                'user_id' => $request->user()->id,
                'feature_key' => $featureKey,
            ],
            [
                'seen_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        return response()->noContent();
    })->name('feature-tours.seen');

    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    Route::get('/rewards', [RewardController::class, 'index'])->name('rewards.index');
    Route::get('/rewards/{reward}/claim', [RewardController::class, 'showClaim'])->name('rewards.claim.show');
    Route::post('/rewards/{reward}/claim', [RewardController::class, 'requestClaim'])->name('rewards.claim.request');
    Route::get('/services', [ServiceCatalogController::class, 'index'])->name('services.index');

    Route::get('/notes', [PersonalNoteController::class, 'index'])->name('notes.index');
    Route::post('/notes', [PersonalNoteController::class, 'store'])->name('notes.store');
    Route::put('/notes/{note}', [PersonalNoteController::class, 'update'])->name('notes.update');
    Route::delete('/notes/{note}', [PersonalNoteController::class, 'destroy'])->name('notes.destroy');

    Route::get('/calendar', [CalendarTodoController::class, 'index'])->name('calendar.index');
    Route::post('/calendar/todos', [CalendarTodoController::class, 'store'])->name('calendar.todos.store');
    Route::put('/calendar/todos/{todo}', [CalendarTodoController::class, 'update'])->name('calendar.todos.update');
    Route::patch('/calendar/todos/{todo}/toggle', [CalendarTodoController::class, 'toggle'])->name('calendar.todos.toggle');
    Route::delete('/calendar/todos/{todo}', [CalendarTodoController::class, 'destroy'])->name('calendar.todos.destroy');

    Route::middleware(\App\Http\Middleware\EnsureMailboxEnabled::class)->group(function () {
        Route::get('/email', [EmailMailboxController::class, 'index'])->name('email.index');
        Route::post('/email/accounts', [EmailMailboxController::class, 'storeAccount'])->name('email.accounts.store');
        Route::put('/email/accounts/{account}', [EmailMailboxController::class, 'updateAccount'])->name('email.accounts.update');
        Route::post('/email/accounts/{account}/sync', [EmailMailboxController::class, 'sync'])->name('email.accounts.sync');
        Route::delete('/email/accounts/{account}/messages', [EmailMailboxController::class, 'destroyMessages'])->name('email.messages.destroy');
        Route::patch('/email/accounts/{account}/messages/{message}/read', [EmailMailboxController::class, 'markMessageRead'])->name('email.messages.read');
        Route::patch('/email/signature', [EmailMailboxController::class, 'updateSignature'])->name('email.signature.update');
        Route::post('/email/send', [EmailMailboxController::class, 'send'])->name('email.send');
    });

    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::get('/leads/direct', [LeadController::class, 'directLeads'])->name('leads.direct');
    Route::get('/leads/direct/create', [LeadController::class, 'createDirect'])->name('leads.direct.create');
    Route::post('/leads/direct', [LeadController::class, 'storeDirect'])->name('leads.direct.store');
    Route::post('/leads/direct/assign', [LeadController::class, 'assignDirect'])->name('leads.direct.assign');
    Route::get('/leads/direct/import', [LeadController::class, 'directImportForm'])->name('leads.direct.import');
    Route::post('/leads/direct/import', [LeadController::class, 'importDirect'])->name('leads.direct.import.store');
    Route::get('/leads/direct/import/template', [LeadController::class, 'directImportTemplate'])->name('leads.direct.import.template');
    Route::get('/leads/sidebar-counts', [LeadController::class, 'sidebarCounts'])->name('leads.sidebar-counts');
    Route::get('/leads/my', [LeadController::class, 'myLeads'])->name('leads.my');
    Route::get('/leads/verification-queue', [LeadController::class, 'verificationQueue'])->name('leads.verification-queue');
    Route::redirect('/leads/verified', '/leads/unassigned');
    Route::get('/leads/unassigned', [LeadController::class, 'unassignedLeads'])->name('leads.unassigned');
    Route::get('/leads/new', [LeadController::class, 'newLeads'])->name('leads.new');
    Route::get('/leads/assigned', [LeadController::class, 'assignedLeads'])->name('leads.assigned');
    Route::redirect('/leads/sold-mined', '/reports/sold-mined');
    Route::redirect('/leads/verified-sold', '/reports/verified-sold');
    Route::get('/leads/returned', [LeadController::class, 'returnedLeads'])->name('leads.returned');
    Route::get('/leads/archived', [LeadController::class, 'archivedLeads'])->name('leads.archived');
    Route::get('/leads/disposed', [LeadController::class, 'disposedLeads'])->name('leads.disposed');
    Route::get('/leads/create', [LeadController::class, 'create'])->name('leads.create');
    Route::get('/leads/import', [LeadController::class, 'importForm'])->name('leads.import');
    Route::post('/leads/import', [LeadController::class, 'import'])->name('leads.import.store');
    Route::get('/leads/import/template', [LeadController::class, 'downloadImportTemplate'])->name('leads.import.template');
    Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
    Route::post('/leads/assign', [LeadController::class, 'assign'])->name('leads.assign');
    Route::post('/leads/unassign', [LeadController::class, 'unassign'])->name('leads.unassign');
    Route::post('/leads/send-to-verification', [LeadController::class, 'sendToVerificationQueue'])->name('leads.send-to-verification');
    Route::post('/leads/move-verified-to-ready', [LeadController::class, 'moveVerifiedLeadsToReadyQueue'])->name('leads.move-verified-to-ready');
    Route::delete('/leads/bulk-delete', [LeadController::class, 'bulkDestroy'])->name('leads.bulk-destroy');
    Route::get('/leads/{lead}/edit', [LeadController::class, 'edit'])->name('leads.edit');
    Route::put('/leads/{lead}', [LeadController::class, 'update'])->name('leads.update');
    Route::delete('/leads/{lead}', [LeadController::class, 'destroy'])->name('leads.destroy');
    Route::get('/leads/{lead}/verify', [LeadController::class, 'verify'])->name('leads.verify');
    Route::post('/leads/{lead}/verify', [LeadController::class, 'storeVerification'])->name('leads.verify.store');
    Route::post('/leads/{lead}/phone-statuses', [LeadController::class, 'updatePhoneStatuses'])->name('leads.phone-statuses');
    Route::post('/leads/{lead}/sales-notes', [LeadController::class, 'updateSalesNotes'])->name('leads.sales-notes');
    Route::post('/leads/sales-stage', [LeadController::class, 'moveSalesStage'])->name('leads.sales-stage');
    Route::post('/leads/return', [LeadController::class, 'returnLeads'])->name('leads.return');
    Route::post('/leads/send-returned-to-agent', [LeadController::class, 'sendReturnedToAgent'])->name('leads.send-returned-to-agent');
    Route::post('/leads/dispose', [LeadController::class, 'disposeLeads'])->name('leads.dispose');
    Route::post('/leads/restore-disposed', [LeadController::class, 'restoreDisposedLeads'])->name('leads.restore-disposed');
    Route::post('/leads/archive', [LeadController::class, 'archiveLeads'])->name('leads.archive');
    Route::post('/leads/restore', [LeadController::class, 'restoreLeads'])->name('leads.restore');

    Route::get('/sales/team-leads', [LeadController::class, 'salesTeamLeads'])->name('sales.team-leads');
    Route::get('/sales/pipeline', [LeadController::class, 'salesPipeline'])->name('sales.pipeline');
    Route::get('/sales/prospect', [LeadController::class, 'salesProspect'])->name('sales.prospect');
    Route::get('/sales/scheduled-callback', [LeadController::class, 'salesScheduledCallback'])->name('sales.scheduled-callback');
    Route::get('/sales/sold', [LeadController::class, 'salesSold'])->name('sales.sold');
    Route::get('/sales/refunds', [LeadController::class, 'salesRefunds'])->name('sales.refunds');
    Route::get('/sales/endorsement', [SalesEndorsementController::class, 'index'])->name('sales.endorsements.index');
    Route::get('/sales/endorsement/export', [SalesEndorsementController::class, 'export'])->name('sales.endorsements.export');
    Route::get('/sales/endorsement/create', [SalesEndorsementController::class, 'create'])->name('sales.endorsements.create');
    Route::post('/sales/endorsement', [SalesEndorsementController::class, 'store'])->name('sales.endorsements.store');
    Route::delete('/sales/endorsement', [SalesEndorsementController::class, 'bulkDestroy'])->name('sales.endorsements.bulk-destroy');
    Route::get('/finance/payments', [SalesPaymentController::class, 'index'])->name('finance.payments.index');
    Route::post('/finance/payments', [SalesPaymentController::class, 'store'])->name('finance.payments.store');
    Route::delete('/finance/payments', [SalesPaymentController::class, 'bulkDestroy'])->name('finance.payments.bulk-destroy');
    Route::put('/finance/payments/{payment}', [SalesPaymentController::class, 'update'])->name('finance.payments.update');
    Route::get('/finance/author-balances', [AuthorBalanceController::class, 'index'])->name('finance.author-balances.index');
    Route::redirect('/finance/sales-activity', '/reports/sales-activity');
    Route::get('/finance/clients/sold', [FinanceClientController::class, 'sold'])->name('finance.clients.sold');
    Route::get('/finance/clients/refunds-disputes', [FinanceClientController::class, 'refundsDisputes'])->name('finance.clients.refunds-disputes');
    Route::delete('/finance/clients', [FinanceClientController::class, 'bulkDestroy'])->name('finance.clients.bulk-destroy');
    Route::get('/finance/contracts', [FinanceContractController::class, 'index'])->name('finance.contracts.index');
    Route::put('/finance/contracts', [FinanceContractController::class, 'bulkUpdate'])->name('finance.contracts.bulk-update');
    Route::post('/finance/contracts/endorse-production', [FinanceContractController::class, 'endorseToProduction'])->name('finance.contracts.endorse-production');
    Route::delete('/finance/contracts', [FinanceContractController::class, 'bulkDestroy'])->name('finance.contracts.bulk-destroy');
    Route::post('/finance/contracts/{endorsement}/documents', [FinanceContractController::class, 'storeDocument'])->name('finance.contracts.documents.store');
    Route::get('/finance/contract-documents/{document}', [FinanceContractController::class, 'downloadDocument'])->name('finance.contracts.documents.download');
    Route::delete('/finance/contract-documents/{document}', [FinanceContractController::class, 'removeDocument'])->name('finance.contracts.documents.destroy');
    Route::get('/finance/contracts/{endorsement}/esign', [ContractSignatureController::class, 'overview'])->name('finance.contracts.esign');
    Route::get('/finance/contracts/{endorsement}/esign/editor', [ContractSignatureController::class, 'editor'])->name('finance.contracts.esign.editor');
    Route::post('/finance/contracts/{endorsement}/esign/send', [ContractSignatureController::class, 'send'])->name('finance.contracts.esign.send');
    Route::put('/finance/contracts/{endorsement}/esign/fields', [ContractSignatureController::class, 'updateFields'])->name('finance.contracts.esign.fields');
    Route::get('/finance/contracts/{endorsement}/esign/preview', [ContractSignatureController::class, 'preview'])->name('finance.contracts.esign.preview');
    Route::get('/finance/contracts/{endorsement}/esign/download', [ContractSignatureController::class, 'download'])->name('finance.contracts.esign.download');
    Route::post('/finance/contracts/{endorsement}/attachment', [FinanceContractController::class, 'attach'])->name('finance.contracts.attachment.store');
    Route::get('/finance/contracts/{endorsement}/attachment', [FinanceContractController::class, 'download'])->name('finance.contracts.attachment.download');
    Route::delete('/finance/contracts/{endorsement}/attachment', [FinanceContractController::class, 'removeAttachment'])->name('finance.contracts.attachment.destroy');
    Route::put('/finance/contracts/{endorsement}', [FinanceContractController::class, 'update'])->name('finance.contracts.update');
    Route::get('/production/tasks', [ProductionProjectController::class, 'tasks'])->name('production.tasks.index');
    Route::get('/production/tasks/completed', [ProductionProjectController::class, 'completedTasks'])->name('production.tasks.completed');
    Route::get('/production/task-tracker', [ProductionProjectController::class, 'taskTracker'])->name('production.tasks.tracker');
    Route::get('/production/end-of-shift', [EndOfShiftReportController::class, 'index'])->name('production.eos.index');
    Route::post('/production/end-of-shift', [EndOfShiftReportController::class, 'store'])->name('production.eos.store');
    Route::put('/production/tasks', [ProductionProjectController::class, 'bulkTaskUpdate'])->name('production.tasks.bulk-update');
    Route::get('/production/sidebar-counts', [ProductionProjectController::class, 'sidebarCounts'])->name('production.sidebar-counts');
    Route::get('/production/projects', [ProductionProjectController::class, 'index'])->name('production.projects.index');
    Route::post('/production/projects/tasks', [ProductionProjectController::class, 'storeTask'])->name('production.projects.tasks.store');
    Route::put('/production/projects', [ProductionProjectController::class, 'bulkUpdate'])->name('production.projects.bulk-update');
    Route::put('/production/projects/assign', [ProductionProjectController::class, 'bulkAssign'])->name('production.projects.bulk-assign');
    Route::delete('/production/projects', [ProductionProjectController::class, 'bulkDestroy'])->name('production.projects.bulk-destroy');
    Route::put('/production/projects/{project}', [ProductionProjectController::class, 'update'])->name('production.projects.update');

    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('/export/{format}', [ReportController::class, 'export'])->name('export');
        Route::get('/sold-mined', [LeadSaleCreditController::class, 'soldMined'])->name('sold-mined');
        Route::get('/verified-sold', [LeadSaleCreditController::class, 'verifiedSold'])->name('verified-sold');
        Route::get('/sales-activity', [SalesActivityController::class, 'index'])->name('sales-activity.index');
        Route::get('/lead-generation-activity', [LeadGenerationActivityController::class, 'index'])->name('lead-generation-activity.index');
        Route::get('/sales-performance', [SalesPerformanceController::class, 'index'])->name('sales-performance.index');
        Route::put('/sales-performance/targets', [SalesPerformanceController::class, 'updateTargets'])->name('sales-performance.targets');
        Route::get('/agent-statements', [AgentStatementController::class, 'index'])->name('agent-statements.index');
        Route::get('/commission-releases', [\App\Http\Controllers\CommissionReleaseController::class, 'index'])->name('commission-releases.index');
        Route::post('/commission-releases/sync', [\App\Http\Controllers\CommissionReleaseController::class, 'sync'])->name('commission-releases.sync');
        Route::post('/commission-releases/refunds/{payment}/reconcile', [\App\Http\Controllers\CommissionReleaseController::class, 'reconcileRefund'])->whereNumber('payment')->name('commission-releases.refunds.reconcile');
        Route::post('/commission-releases/disputes/{adjustment}/reconcile', [\App\Http\Controllers\CommissionReleaseController::class, 'reconcile'])->whereNumber('adjustment')->name('commission-releases.reconcile');
        Route::post('/commission-releases', [\App\Http\Controllers\CommissionReleaseController::class, 'store'])->name('commission-releases.store');
        Route::get('/production', [ProductionReportController::class, 'index'])->name('production.index');
    });
});

Route::middleware(['auth'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/sales-mtd-deductions', [SalesMtdDeductionController::class, 'index'])->name('sales-mtd-deductions.index');
    Route::post('/sales-mtd-deductions', [SalesMtdDeductionController::class, 'store'])->name('sales-mtd-deductions.store');
    Route::post('/sales-mtd-deductions/{deduction}/void', [SalesMtdDeductionController::class, 'void'])->name('sales-mtd-deductions.void');
    Route::get('/brands', [BrandController::class, 'index'])->name('brands.index');
    Route::get('/brands/{brand}/email', [\App\Http\Controllers\Admin\BrandMailSettingController::class, 'edit'])->name('brands.email.edit');
    Route::put('/brands/{brand}/email', [\App\Http\Controllers\Admin\BrandMailSettingController::class, 'update'])->name('brands.email.update');
    Route::post('/brands', [BrandController::class, 'store'])->name('brands.store');
    Route::put('/brands/{brand}', [BrandController::class, 'update'])->name('brands.update');
    Route::get('/dashboard-banners', [DashboardBannerController::class, 'index'])->name('dashboard-banners.index');
    Route::post('/dashboard-banners', [DashboardBannerController::class, 'store'])->name('dashboard-banners.store');
    Route::put('/dashboard-banners/{dashboardBanner}', [DashboardBannerController::class, 'update'])->name('dashboard-banners.update');
    Route::delete('/dashboard-banners/{dashboardBanner}', [DashboardBannerController::class, 'destroy'])->name('dashboard-banners.destroy');
    Route::get('/rewards', [AdminRewardController::class, 'index'])->name('rewards.index');
    Route::post('/rewards', [AdminRewardController::class, 'store'])->name('rewards.store');
    Route::get('/rewards/claims', [AdminRewardController::class, 'claims'])->name('rewards.claims');
    Route::put('/rewards/claims/{rewardUnlock}/claimed', [AdminRewardController::class, 'markClaimed'])->name('rewards.claims.mark-claimed');
    Route::delete('/rewards/{reward}', [AdminRewardController::class, 'destroy'])->name('rewards.destroy');
    Route::get('/rewards/{reward}/edit', [AdminRewardController::class, 'edit'])->name('rewards.edit');
    Route::put('/rewards/{reward}', [AdminRewardController::class, 'update'])->name('rewards.update');
    Route::put('/rewards/{reward}/media-order', [AdminRewardController::class, 'reorderMedia'])->name('rewards.media-order');
    Route::get('/commission-profiles', [CommissionProfileController::class, 'index'])->name('commission-profiles.index');
    Route::post('/commission-profiles', [CommissionProfileController::class, 'store'])->name('commission-profiles.store');
    Route::put('/commission-profiles/assignments', [CommissionProfileController::class, 'updateAssignments'])->name('commission-profiles.assignments.update');
    Route::put('/commission-profiles/{commissionProfile}', [CommissionProfileController::class, 'update'])->name('commission-profiles.update');
    Route::get('/commission-settings', [CommissionSettingController::class, 'edit'])->name('commission-settings.edit');
    Route::put('/commission-settings', [CommissionSettingController::class, 'update'])->name('commission-settings.update');
    Route::get('/system-settings', [SystemSettingController::class, 'edit'])->name('system-settings.edit');
    Route::put('/system-settings', [SystemSettingController::class, 'update'])->name('system-settings.update');
    Route::post('/system-settings/hris-api-token', [SystemSettingController::class, 'regenerateApiToken'])->name('system-settings.hris-api-token.regenerate');
    Route::post('/system-settings/hris-reports-to-sync', [SystemSettingController::class, 'syncHrisReportsTo'])->name('system-settings.hris-reports-to-sync');
    Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
    Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
    Route::put('/services/{service}', [ServiceController::class, 'update'])->name('services.update');
    Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');
    Route::get('/teams', [TeamController::class, 'index'])->name('teams.index');
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');
    Route::put('/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
    Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
    Route::get('/announcements', [AdminAnnouncementController::class, 'index'])->name('announcements.index');
    Route::post('/announcements', [AdminAnnouncementController::class, 'store'])->name('announcements.store');
    Route::get('/roles-permissions', [RolePermissionController::class, 'index'])->name('roles-permissions.index');
    Route::post('/roles-permissions/departments', [RolePermissionController::class, 'storeDepartment'])->name('roles-permissions.departments.store');
    Route::put('/roles-permissions/departments/{department}', [RolePermissionController::class, 'updateDepartment'])->name('roles-permissions.departments.update');
    Route::post('/roles-permissions/roles', [RolePermissionController::class, 'storeRole'])->name('roles-permissions.roles.store');
    Route::put('/roles-permissions/roles/{role}', [RolePermissionController::class, 'updateRole'])->name('roles-permissions.roles.update');
    Route::get('/trash', [TrashController::class, 'index'])->name('trash.index');
    Route::post('/trash/restore', [TrashController::class, 'restore'])->name('trash.restore');
    Route::delete('/trash/force-delete', [TrashController::class, 'forceDestroy'])->name('trash.force-delete');
    Route::get('/hris-employees/health', [HrisEmployeeLookupController::class, 'health'])->name('hris-employees.health');
    Route::get('/hris-employees', [HrisEmployeeLookupController::class, 'index'])->name('hris-employees.index');
    Route::get('/hris-employees/{hrisEmployeeId}', [HrisEmployeeLookupController::class, 'show'])->name('hris-employees.show');
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::patch('/users/reactivate', [UserController::class, 'bulkUnsuspend'])->name('users.bulk-unsuspend');
    Route::get('/users/{user}/commission-profile', [CommissionProfileController::class, 'showEmployee'])->name('users.commission-profile.show');
    Route::put('/users/{user}/commission-profile', [CommissionProfileController::class, 'updateEmployee'])->name('users.commission-profile.update');
    Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::patch('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
    Route::patch('/users/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
    Route::patch('/users/{user}/unsuspend', [UserController::class, 'unsuspend'])->name('users.unsuspend');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
});


// Route::get('/dashboard', function () {
//     return view('dashboard');
// })->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::match(['post', 'patch'], '/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/photo', [ProfileController::class, 'updatePhoto'])->name('profile.photo.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
});

require __DIR__.'/auth.php';
