<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\AppSetting;
use App\Models\SalesEndorsement;
use App\Models\Service;
use App\Models\User;
use App\Notifications\SalesEndorsementSubmittedNotification;
use App\Support\BrandScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesEndorsementController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($this->canViewEndorsements($request), 403);

        $search = trim((string) $request->query('search', ''));

        $endorsements = $this->endorsementQuery($request)
            ->latest()
            ->paginate(\App\Models\AppSetting::leadsSalesRecordsPerPage())
            ->withQueryString();

        return view('sales-endorsements.index', [
            'endorsements' => $endorsements,
            'canSubmitEndorsement' => $this->canSubmitEndorsement($request),
            'canDeleteEndorsements' => $this->userHasPermission($request, 'delete_sales_endorsements'),
            'isAdmin' => $request->user()?->role?->name === 'Admin',
            'canViewSensitiveEndorsementDetails' => $this->canViewSensitiveEndorsementDetails($request),
            'canExportEndorsements' => $this->canExportEndorsements($request),
            'search' => $search,
        ]);
    }

    private function endorsementQuery(Request $request): Builder
    {
        $search = trim((string) $request->query('search', ''));

        return SalesEndorsement::with(['agent', 'frankieAgent', 'brand'])
            ->tap(fn ($query) => $this->applyEndorsementBrandScope($query, $request, ! $this->canViewAllEndorsements($request)))
            ->when(! $this->canViewAllEndorsements($request), fn ($query) => $query->where('agent_id', $request->user()->id))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('endorsement_code', 'like', "%{$search}%")
                        ->orWhere('author_name', 'like', "%{$search}%")
                        ->orWhere('book_title', 'like', "%{$search}%")
                        ->orWhere('services', 'like', "%{$search}%")
                        ->orWhere('payment', 'like', "%{$search}%")
                        ->orWhere('contact_number', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('isbn', 'like', "%{$search}%")
                        ->orWhereHas('agent', function ($query) use ($search) {
                            $query->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%");
                        });
                });
            });
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($this->canExportEndorsements($request), 403);

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $query = $this->endorsementQuery($request)
            ->where('created_at', '>=', Carbon::parse($validated['from'])->startOfDay())
            ->where('created_at', '<', Carbon::parse($validated['to'])->addDay()->startOfDay());

        return response()->streamDownload(function () use ($query) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, [
                'SE ID', 'Submitted At', 'Brand', 'Agent', 'Frankie Agent', 'Author', 'Book Title',
                'Service', 'Contract Amount (USD)', 'Payment Type', 'Contact Number', 'Email',
                'Street', 'City / State', 'ZIP Code', 'ISBN', 'Remarks', 'Service Price (USD)', 'Markup (USD)',
            ]);
            foreach ($query->lazyById(500) as $endorsement) {
                $cells = [
                    $endorsement->endorsement_code, $endorsement->created_at?->format('Y-m-d H:i:s'),
                    $endorsement->brand?->imprint_name,
                    trim(($endorsement->agent?->first_name ?? '').' '.($endorsement->agent?->last_name ?? '')),
                    $endorsement->has_frankie ? ($endorsement->frankie_agent_name
                        ?: trim(($endorsement->frankieAgent?->first_name ?? '').' '.($endorsement->frankieAgent?->last_name ?? ''))) : '',
                    $endorsement->author_name, $endorsement->book_title, $endorsement->services,
                    $endorsement->amount, $endorsement->payment, $endorsement->contact_number,
                    $endorsement->email, $endorsement->street_name, $endorsement->city_state,
                    $endorsement->zip_code, $endorsement->isbn, $endorsement->remarks,
                    $endorsement->service_price_snapshot, $endorsement->markup_amount,
                ];
                // Keep user-entered spreadsheet formulas as literal text in CSV readers.
                fputcsv($file, array_map(function ($value) {
                    $text = (string) ($value ?? '');
                    return preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $text) ? "'".$text : $text;
                }, $cells));
            }
            fclose($file);
        }, 'sales-endorsements_'.$validated['from'].'_to_'.$validated['to'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function canExportEndorsements(Request $request): bool
    {
        return $this->canViewEndorsements($request)
            && $this->canViewSensitiveEndorsementDetails($request)
            && ($request->user()?->role?->name === 'Admin'
                || $request->user()?->role?->name === 'Finance Officer'
                || $request->user()?->department === 'Finance');
    }

    public function create(Request $request): View
    {
        abort_unless($this->canSubmitEndorsement($request), 403);

        return view('sales-endorsements.create', [
            'paymentOptions' => $this->paymentOptions(),
            'serviceOptions' => $this->serviceOptions($request),
            'endorsementBrandId' => BrandScope::userBrandId($request->user()),
            'brandOptions' => \App\Models\Brand::where('is_sales_brand', true)->tap(fn ($query) => BrandScope::apply($query, $request->user(), 'id'))->orderBy('imprint_name')->get(),
            'leadOptions' => $this->leadOptions($request),
            'frankieAgentOptions' => $this->frankieAgentOptions($request),
            'duplicateInstallmentContracts' => $this->duplicateInstallmentContracts($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->canSubmitEndorsement($request), 403);

        $validated = $request->validate([
            'has_frankie' => ['nullable', 'boolean'],
            'frankie_agent_id' => ['required_if:has_frankie,1', 'nullable', 'integer', 'exists:users,id'],
            'lead_id' => ['nullable', 'exists:leads,id'],
            'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')->whereNull('deleted_at')->where('is_sales_brand', true)],
            'author_name' => ['required', 'string', 'max:255'],
            'contact_number' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'street_name' => ['required', 'string', 'max:255'],
            'city_state' => ['required', 'string', 'max:255'],
            'zip_code' => ['required', 'string', 'max:50'],
            'book_title' => ['required', 'string', 'max:255'],
            'isbn' => ['required', 'string', 'max:255'],
            'service_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'payment' => ['required', Rule::in($this->acceptedPaymentOptions())],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $lead = isset($validated['lead_id'])
            ? Lead::find($validated['lead_id'])
            : null;

        abort_if($lead && ! $this->userCanEndorseLead($request, $lead), 403);

        $brandId = $lead?->brand_id ?? ($validated['brand_id'] ?? BrandScope::userBrandId($request->user()));
        abort_unless(BrandScope::canAccessBrand($request->user(), $brandId) || ($lead && (int) $lead->assigned_to === (int) $request->user()->id), 403);
        if ($lead && isset($validated['brand_id']) && (int) $validated['brand_id'] !== (int) $lead->brand_id) {
            throw ValidationException::withMessages(['brand_id' => 'The endorsement brand must match the selected lead.']);
        }
        $frankieAgent = $request->boolean('has_frankie')
            ? User::query()->whereKey($validated['frankie_agent_id'])->first()
            : null;

        abort_if(
            $frankieAgent
            && (
                (int) $frankieAgent->id === (int) $request->user()->id
                || $frankieAgent->department !== 'Sales'
                || ! $frankieAgent->is_commission_eligible
                || ! BrandScope::canAccessBrand($frankieAgent, $brandId)
            ),
            403
        );

        $service = Service::query()
            ->where('brand_id', $brandId)
            ->whereKey($validated['service_id'])
            ->first();

        if (! $service || ! $service->is_active || $service->price === null || (float) $service->price < 0) {
            throw ValidationException::withMessages([
                'service_id' => 'Choose an active service with a configured price for this author’s brand.',
            ]);
        }

        $serviceCents = (int) round((float) $service->price * 100);
        $totalCents = (int) round((float) $validated['amount'] * 100);
        if ($totalCents < $serviceCents) {
            throw ValidationException::withMessages([
                'amount' => 'Total contract amount cannot be below the service price of $'.number_format($serviceCents / 100, 2).'.',
            ]);
        }
        $markupCents = $totalCents - $serviceCents;
        if (! $request->user()->is_markup_limit_exempt && $markupCents > $serviceCents) {
            throw ValidationException::withMessages([
                'amount' => 'Total contract amount cannot exceed $'.number_format($serviceCents * 2 / 100, 2)
                    .'. Maximum markup is the service price of $'.number_format($serviceCents / 100, 2).'.',
            ]);
        }
        $validated['services'] = $service->name;
        $validated['service_price_snapshot'] = number_format($serviceCents / 100, 2, '.', '');
        $validated['markup_amount'] = number_format($markupCents / 100, 2, '.', '');
        $validated['amount'] = number_format(($serviceCents + $markupCents) / 100, 2, '.', '');
        $validated['amount_to_be_paid'] = $validated['amount'];

        $endorsement = SalesEndorsement::create([
            ...$validated,
            'brand_id' => $brandId,
            'service_id' => $service?->id,
            'agent_id' => $request->user()->id,
            'has_frankie' => $request->boolean('has_frankie'),
            'frankie_agent_id' => $frankieAgent?->id,
            'frankie_agent_name' => $frankieAgent
                ? trim($frankieAgent->first_name . ' ' . $frankieAgent->last_name)
                : null,
            'frankie_commission_percent' => $frankieAgent
                ? (float) AppSetting::get('frankie_commission_percent', 50)
                : null,
        ]);

        $this->notifyFinanceUsers($endorsement->loadMissing('agent'));

        return redirect()
            ->route('sales.endorsements.index')
            ->with('success', 'Sales endorsement submitted successfully.');
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        abort_unless($this->userHasPermission($request, 'delete_sales_endorsements'), 403);

        $validated = $request->validate([
            'endorsement_ids' => ['required', 'array', 'min:1'],
            'endorsement_ids.*' => ['integer', 'exists:sales_endorsements,id'],
        ]);

        SalesEndorsement::whereIn('id', $validated['endorsement_ids'])
            ->tap(fn ($query) => $this->applyEndorsementBrandScope($query, $request))
            ->get()
            ->each
            ->delete();

        return back()->with('success', 'Selected sales endorsement record(s) deleted successfully.');
    }

    private function canSubmitEndorsement(Request $request): bool
    {
        return $request->user()?->role?->name === 'Admin'
            || ($this->userHasPermission($request, 'submit_sales_endorsement')
                && (bool) $request->user()?->is_commission_eligible);
    }

    private function userHasPermission(Request $request, string $permission): bool
    {
        return $request->user()?->role?->name === 'Admin'
            || (bool) $request->user()?->hasPermission($permission);
    }

    private function canViewEndorsements(Request $request): bool
    {
        return $this->userHasPermission($request, 'view_sales_endorsement_form')
            || $this->userHasPermission($request, 'view_own_sales_endorsements')
            || $this->userHasPermission($request, 'view_all_sales_endorsements');
    }

    private function canViewAllEndorsements(Request $request): bool
    {
        return $request->user()?->role?->name === 'Admin'
            || $request->user()?->role?->name === 'Finance Officer'
            || $request->user()?->hasPermission('view_all_sales_endorsements')
            || $request->user()?->hasPermission('view_payment_records')
            || $request->user()?->hasPermission('view_finance_clients')
            || $request->user()?->hasPermission('view_contract_records');
    }

    private function canViewSensitiveEndorsementDetails(Request $request): bool
    {
        return $request->user()?->role?->name === 'Admin'
            || $request->user()?->role?->name === 'Finance Officer'
            || $request->user()?->role?->name === 'General Manager'
            || $request->user()?->hasPermission('view_all_sales_endorsements')
            || $request->user()?->hasPermission('view_payment_records')
            || $request->user()?->hasPermission('view_finance_clients')
            || $request->user()?->hasPermission('view_contract_records');
    }

    private function serviceOptions(Request $request): array
    {
        return Service::query()
            ->where('is_active', true)
            ->whereNotNull('price')
            ->where('price', '>=', 0)
            ->when(! BrandScope::canAccessAllBrands($request->user()), function ($query) use ($request) {
                $query->where(function ($query) use ($request) {
                    BrandScope::apply($query, $request->user());
                    $query->orWhereIn('brand_id', Lead::query()->select('brand_id')->where('assigned_to', $request->user()->id));
                });
            })
            ->orderBy('name')
            ->get(['id', 'brand_id', 'name', 'price'])
            ->map(fn (Service $service) => [
                'id' => $service->id, 'brandId' => $service->brand_id,
                'name' => $service->name, 'price' => $service->price,
            ])
            ->all();
    }

    private function leadOptions(Request $request): array
    {
        $query = Lead::query();

        $this->applyLeadOptionBrandScope($query, $request);

        return $query
            ->whereNull('returned_at')
            ->whereNull('archived_at')
            ->whereNull('disposed_at')
            ->where(function ($query) {
                $query->whereNull('sales_stage')
                    ->orWhereNotIn('sales_stage', ['sold', 'returned', 'archived', 'disposed']);
            })
            ->when($request->user()?->role?->name !== 'Admin', function ($query) use ($request) {
                $query->where(function ($query) use ($request) {
                    $query->where('assigned_to', $request->user()->id)
                        ->orWhere('created_by', $request->user()->id);
                });
            })
            ->orderBy('author_name')
            ->get()
            ->filter(fn (Lead $lead) => $this->leadHasCleanAuthorOption($lead))
            ->map(fn (Lead $lead) => [
                'id' => $lead->id,
                'brandId' => $lead->brand_id,
                'authorName' => $lead->author_name,
                'bookTitle' => $lead->book_title,
                'contactNumber' => collect($lead->phone_numbers ?? [])->first() ?? '',
                'email' => $lead->email ?? '',
            ])
            ->values()
            ->all();
    }

    private function frankieAgentOptions(Request $request): array
    {
        return User::query()
            ->with(['brand', 'role'])
            ->whereNull('suspended_at')
            ->where('department', 'Sales')
            ->where('is_commission_eligible', true)
            ->whereKeyNot($request->user()->id)
            ->when(! BrandScope::canAccessAllBrands($request->user()), fn ($query) => BrandScope::applyToUsers($query, BrandScope::allowedBrandIds($request->user())))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => trim($user->first_name . ' ' . $user->last_name),
                'role' => $user->role?->name ?? 'Sales',
                'brand' => $user->brand?->imprint_name ?? 'CreatiVision',
            ])
            ->values()
            ->all();
    }

    private function duplicateInstallmentContracts(Request $request): array
    {
        return SalesEndorsement::with(['paymentRecords' => fn ($query) => $query->where('status', 'Payment Success')])
            ->tap(fn ($query) => $this->applyEndorsementBrandScope($query, $request, true))
            ->where('agent_id', $request->user()->id)
            ->where('payment', '!=', 'Full Payment')
            ->latest()
            ->get()
            ->map(function (SalesEndorsement $endorsement) {
                $paidAmount = (float) $endorsement->paymentRecords->sum('amount');
                $remainingBalance = max((float) $endorsement->amount - $paidAmount, 0);

                if ($remainingBalance <= 0) {
                    return null;
                }

                return [
                    'code' => $endorsement->endorsement_code,
                    'authorName' => $endorsement->author_name,
                    'bookTitle' => $endorsement->book_title,
                    'serviceName' => $endorsement->services,
                    'remainingBalance' => $remainingBalance,
                    'matchKey' => implode('|', [
                        $this->normalizeContractKey($endorsement->author_name),
                        $this->normalizeContractKey($endorsement->book_title),
                        $this->normalizeContractKey($endorsement->services),
                    ]),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function normalizeContractKey(?string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $value)));
    }

    private function applyEndorsementBrandScope($query, Request $request, bool $includeOwnEndorsements = false): void
    {
        if ($includeOwnEndorsements && ! BrandScope::canAccessAllBrands($request->user())) {
            $query->where(function ($query) use ($request) {
                BrandScope::apply($query, $request->user());
                $query->orWhere('agent_id', $request->user()?->id);
            });

            return;
        }

        BrandScope::apply($query, $request->user());
    }

    private function applyLeadOptionBrandScope($query, Request $request): void
    {
        if (BrandScope::canAccessAllBrands($request->user())) {
            return;
        }

        $query->where(function ($query) use ($request) {
            BrandScope::apply($query, $request->user());
            $query->orWhere('assigned_to', $request->user()?->id);
        });
    }

    private function userCanAccessBrand(Request $request, ?int $brandId): bool
    {
        return BrandScope::canAccessBrand($request->user(), $brandId);
    }

    private function userCanEndorseLead(Request $request, Lead $lead): bool
    {
        if (! $this->leadCanBeEndorsed($lead)) {
            return false;
        }

        return $this->userCanAccessBrand($request, $lead->brand_id)
            || (int) $lead->assigned_to === (int) $request->user()?->id;
    }

    private function leadCanBeEndorsed(Lead $lead): bool
    {
        if ($lead->returned_at || $lead->archived_at || $lead->disposed_at) {
            return false;
        }

        if (in_array($lead->sales_stage, ['sold', 'returned', 'archived', 'disposed'], true)) {
            return false;
        }

        return $this->leadHasCleanAuthorOption($lead);
    }

    private function leadHasCleanAuthorOption(Lead $lead): bool
    {
        $authorName = trim((string) $lead->author_name);
        $bookTitle = trim((string) $lead->book_title);

        if ($authorName === '' || $bookTitle === '') {
            return false;
        }

        if (preg_match('/\?{2,}/', $authorName)) {
            return false;
        }

        if (! preg_match('/\pL/u', $authorName)) {
            return false;
        }

        return ! preg_match('/^[\d\s()+\-.]+$/', $authorName);
    }

    private function notifyFinanceUsers(SalesEndorsement $endorsement): void
    {
        User::with(['role.permissionRecords', 'permissionOverrides', 'brand'])
            ->whereNull('suspended_at')
            ->get()
            ->filter(fn (User $user) => $this->canReceiveFinanceEndorsementNotification($user, $endorsement))
            ->each(function (User $user) use ($endorsement) {
                $existingNotification = $user->unreadNotifications()
                    ->where('type', SalesEndorsementSubmittedNotification::class)
                    ->latest()
                    ->first();

                if (! $existingNotification) {
                    $user->notify(new SalesEndorsementSubmittedNotification($endorsement));

                    return;
                }

                $nextCount = ((int) ($existingNotification->data['count'] ?? 1)) + 1;

                $existingNotification->forceFill([
                    'data' => (new SalesEndorsementSubmittedNotification($endorsement, $nextCount))->toArray($user),
                    'updated_at' => now(),
                ])->save();
            });
    }

    private function canReceiveFinanceEndorsementNotification(User $user, SalesEndorsement $endorsement): bool
    {
        if (! BrandScope::canAccessBrand($user, $endorsement->brand_id)) {
            return false;
        }

        return $user->role?->name === 'Admin'
            || $user->role?->name === 'Finance Officer'
            || (
                $user->department === 'Finance'
                && (
                    $user->hasPermission('view_all_sales_endorsements')
                    || $user->hasPermission('view_sales_endorsement_form')
                    || $user->hasPermission('view_payment_records')
                    || $user->hasPermission('view_finance_clients')
                    || $user->hasPermission('view_contract_records')
                )
            );
    }

    private function paymentOptions(): array
    {
        return ['Full Payment', 'Installment Payment', 'Recurring Payment', 'Final Payment'];
    }

    private function acceptedPaymentOptions(): array
    {
        return [
            ...$this->paymentOptions(),
            'First Payment',
            'Second Payment',
            'Recurring',
        ];
    }
}
