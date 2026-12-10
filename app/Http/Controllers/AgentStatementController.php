<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Brand;
use App\Models\SalesActivity;
use App\Models\SalesTarget;
use App\Models\User;
use App\Support\BrandScope;
use App\Support\CommissionBalances;
use App\Support\CommissionRefunds;
use App\Support\SalesMtdCalculator;
use App\Support\SalesMtdDeductions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class AgentStatementController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $canViewAll = $user?->role?->name === 'Admin' || (bool) $user?->hasPermission('view_all_agent_statements');

        abort_unless(
            $canViewAll || $user?->department === 'Sales' || $user?->hasPermission('view_agent_statements'),
            403
        );

        $month = $this->monthFromRequest($request);
        $validated = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $validated['from'] ?? $month->toDateString();
        $to = $validated['to'] ?? $month->copy()->endOfMonth()->toDateString();
        $request->validate([
            'from' => ['nullable', 'after_or_equal:'.$month->toDateString(), 'before_or_equal:'.$month->copy()->endOfMonth()->toDateString()],
            'to' => ['nullable', 'after_or_equal:'.$month->toDateString(), 'before_or_equal:'.$month->copy()->endOfMonth()->toDateString()],
        ]);
        $brandId = (BrandScope::canAccessAllBrands($user) || $user->multiple_brands_enabled)
            ? $request->integer('brand_id') ?: null
            : null;
        abort_if($brandId && ! BrandScope::canAccessBrand($user, $brandId), 403);
        $agentId = $canViewAll ? ($request->integer('agent_id') ?: null) : $user?->id;
        $search = trim((string) $request->query('search', ''));

        $activities = SalesActivity::query()
            ->with(['brand', 'agent', 'frankieAgent', 'service'])
            ->where('payment_status', 'Payment Success')
            // Match the API: dates select calculated rows, not a new tier/threshold period.
            ->whereDate('sold_date', '>=', $month->toDateString())
            ->whereDate('sold_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->when($canViewAll, fn ($query) => BrandScope::apply($query, $user))
            ->when($agentId, function ($query) use ($agentId) {
                $query->where(function ($query) use ($agentId) {
                    $query->where('agent_id', $agentId)
                        ->orWhere('frankie_agent_id', $agentId);
                });
            })
            ->latest('sold_date')
            ->latest('id')
            ->get();

        // Searching must not change the monthly tier or consume the threshold again.
        $matchingActivityIds = $search === '' ? null : SalesActivity::query()
            ->whereIn('id', $activities->pluck('id'))
            ->where(function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('endorsement_code', 'like', "%{$search}%")
                        ->orWhere('author_name', 'like', "%{$search}%")
                        ->orWhere('book_title', 'like', "%{$search}%")
                        ->orWhere('service_name', 'like', "%{$search}%")
                        ->orWhere('payment_method', 'like', "%{$search}%")
                        ->orWhereHas('brand', fn ($query) => $query->where('imprint_name', 'like', "%{$search}%"))
                        ->orWhereHas('agent', fn ($query) => $this->searchUser($query, $search))
                        ->orWhereHas('frankieAgent', fn ($query) => $this->searchUser($query, $search));
                });
            })->pluck('id');

        $activityAgentIds = $activities->flatMap(fn (SalesActivity $activity) => [
            $activity->agent_id,
            $activity->frankie_agent_id,
        ])->filter()->unique()->values();

        $targets = SalesTarget::query()
            ->whereDate('target_month', $month->toDateString())
            ->where('target_type', 'agent')
            ->when($canViewAll, function ($query) use ($user, $activityAgentIds) {
                $query->where(function ($query) use ($user, $activityAgentIds) {
                    BrandScope::apply($query, $user);
                    $query->orWhereIn('user_id', $activityAgentIds);
                });
            })
            ->when($agentId, fn ($query) => $query->where('user_id', $agentId))
            ->when(! $agentId && $activityAgentIds->isNotEmpty(), fn ($query) => $query->whereIn('user_id', $activityAgentIds))
            ->get();

        $agentTargetRows = SalesMtdCalculator::agentTargetRows($targets);
        $selectedTargets = $agentTargetRows->values();
        $visibleIds = $activities->pluck('id');
        $activities = SalesMtdCalculator::monthlyContext($activities, $month);
        $deductions = SalesMtdDeductions::entries($month, null, null, $agentId);
        $commissionRows = SalesMtdCalculator::withMtdDeductions(SalesMtdCalculator::statementRows($activities, $agentTargetRows), $agentTargetRows, $deductions);
        $commissionRows = $commissionRows->filter(fn ($row) => $row['activity']->id ? $visibleIds->contains($row['activity']->id)
            : (! $canViewAll || BrandScope::canAccessBrand($user, $row['activity']->brand_id)))->values();
        $rows = CommissionBalances::apply($commissionRows, $month, $canViewAll ? $user : null, null, $agentId)
            ->when($brandId, fn ($rows) => $rows->filter(fn ($row) => (int) $row['activity']->brand_id === $brandId))
            ->when($agentId, fn (Collection $rows, int $selectedAgentId) => $rows->where('agent_id', $selectedAgentId)->values())
            ->filter(fn (array $row) => $row['activity']->sold_date
                && $row['activity']->sold_date->toDateString() >= $from
                && $row['activity']->sold_date->toDateString() <= $to)
            ->when($matchingActivityIds !== null, fn (Collection $rows) => $rows->filter(fn (array $row) =>
                $row['activity']->activity_type === 'commission_adjustment' || $matchingActivityIds->contains($row['activity']->id)))
            ->sortByDesc(fn (array $row) => $row['activity']->sold_date?->timestamp ?? 0)
            ->values();

        $targetAmount = (float) $selectedTargets->sum('amount');
        $salesCredit = (float) $rows->sum('amount');
        $totals = [
            'sales_credit' => $salesCredit,
            'mtd_deduction' => (float) $rows->sum('mtd_deduction'),
            'service_mtd' => (float) $rows->sum('service_amount'),
            'markup_mtd' => (float) $rows->sum('markup_amount'),
            'service_commission' => (float) $rows->sum('service_commission'),
            'markup_commission' => (float) $rows->sum('markup_commission'),
            'usd_total' => (float) $rows->sum('usd_total'),
            'php_total' => (float) $rows->sum('php_total'),
            'exchange_rate' => AppSetting::commissionExchangeRate(),
            'card_payment_hold_percent' => AppSetting::cardPaymentHoldPercent(),
            'hold_amount' => (float) $rows->sum('hold_amount'),
            'net_commission' => (float) $rows->sum('net_commission'),
            'target' => $targetAmount,
            'remaining' => max($targetAmount - $salesCredit, 0),
            'percent' => $targetAmount > 0 ? round(($salesCredit / $targetAmount) * 100, 2) : 0,
        ];

        $brands = Brand::orderBy('imprint_name')->tap(fn ($query) => BrandScope::apply($query, $user, 'id'))->get();
        $agentIds = $rows->pluck('agent_id')
            ->merge($targets->pluck('user_id'))
            ->filter()
            ->unique()
            ->values();
        $agents = $canViewAll
            ? User::withTrashed()
                ->with('brand')
                ->where(fn ($query) => $query->whereNull('deleted_at')->orWhereIn('id', $agentIds))
                ->where(function ($query) use ($agentIds) {
                    $query->where(function ($query) {
                        $query->where('department', 'Sales')
                            ->where('is_commission_eligible', true);
                    });

                    if ($agentIds->isNotEmpty()) {
                        $query->orWhereIn('id', $agentIds);
                    }
                })
                ->when($brandId, fn ($query) => BrandScope::applyToUsers($query, [$brandId]))
                ->when(! $brandId, fn ($query) => BrandScope::apply($query, $user))
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get()
            : collect();

        return view('reports.agent-statements', [
            'rows' => $this->paginateCollection($rows, $request),
            'totals' => $totals,
            'brands' => $brands,
            'agents' => $agents,
            'month' => $month,
            'from' => $from,
            'to' => $to,
            'brandId' => $brandId,
            'agentId' => $agentId,
            'search' => $search,
            'canViewAll' => $canViewAll,
            'canManageCommissionReleases' => CommissionReleaseController::canManage($user),
            'hasPendingRefunds' => CommissionRefunds::pending($month->copy()->endOfMonth(), $agentId, $canViewAll ? $user : null, $brandId)->isNotEmpty(),
        ]);
    }

    private function searchUser($query, string $search): void
    {
        $query->where('first_name', 'like', "%{$search}%")
            ->orWhere('last_name', 'like', "%{$search}%")
            ->orWhere('email', 'like', "%{$search}%");
    }

    private function monthFromRequest(Request $request): Carbon
    {
        $month = (string) $request->query('month', now()->format('Y-m'));

        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = now()->format('Y-m');
        }

        return Carbon::createFromFormat('!Y-m', $month)->startOfMonth();
    }

    private function paginateCollection(Collection $rows, Request $request): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = AppSetting::leadsSalesRecordsPerPage();

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );
    }
}
