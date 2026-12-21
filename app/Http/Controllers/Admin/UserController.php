<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\UserInvitationMail;
use App\Models\Brand;
use App\Models\Department;
use App\Models\Lead;
use App\Models\LeadAssignmentHistory;
use App\Models\Permission;
use App\Models\User;
use App\Models\Role;
use App\Support\HrisEmployeeLookupClient;
use App\Support\HrisReportsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $this->ensureAdmin();

        $search = trim((string) $request->query('search', ''));
        $canManageEmployeeCommissionProfiles = $request->user()?->role?->name === 'Admin'
            || $request->user()?->hasPermission('manage_employee_commission_profiles');

        $users = User::with(['role', 'brand', 'team', 'accessibleBrands'])->withCount([
            'assignedLeads as active_assigned_leads_count' => fn ($query) => $query
                ->whereNull('returned_at')
                ->whereNull('archived_at')
                ->where(function ($query) {
                    $query->whereNull('sales_stage')
                        ->orWhereIn('sales_stage', ['pipeline', 'prospect', 'scheduled_callback']);
                }),
        ])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhereRaw("concat(first_name, ' ', last_name) like ?", ["%{$search}%"])
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone_number', 'like', "%{$search}%")
                        ->orWhere('department', 'like', "%{$search}%")
                        ->orWhere('work_type', 'like', "%{$search}%")
                        ->orWhere('hris_employee_id', 'like', "%{$search}%")
                        ->orWhereHas('role', fn ($query) => $query->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('brand', fn ($query) => $query->where('imprint_name', 'like', "%{$search}%"))
                        ->orWhereHas('team', fn ($query) => $query->where('name', 'like', "%{$search}%"));
                });
            })
            ->latest()
            ->paginate(\App\Models\AppSetting::recordsPerPage())
            ->withQueryString();

        return view('admin.users.index', compact('users', 'canManageEmployeeCommissionProfiles', 'search'));
    }

    public function create()
    {
        $this->ensureAdmin();

        $roles = Role::orderBy('department')->orderBy('name')->get();
        $departments = $this->departments();
        $brands = $this->brands();
        $defaultBrandId = $this->defaultBrandId();

        return view('admin.users.create', compact('roles', 'departments', 'brands', 'defaultBrandId'));
    }

    public function store(Request $request)
    {
        $this->ensureAdmin();

        $validated = $request->validate([
            'role_id' => [
                'required',
                Rule::exists('roles', 'id')->where(
                    fn ($query) => $query->where('department', (string) $request->input('department'))
                ),
            ],
            'brand_id' => ['required', 'exists:brands,id'],
            ...$this->brandAccessRules($request),
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'department' => ['required', 'string', 'max:255', Rule::in($this->departments())],
            'work_type' => ['nullable', Rule::in(['remote', 'site', 'hybrid'])],
            'email' => ['required', 'email', 'unique:users,email'],
            'phone_number' => ['nullable', 'required_if:department,Sales', 'string', 'max:50'],
            'hris_employee_id' => ['nullable', 'string', 'max:50'],
            'reports_to_hris_employee_id' => ['nullable', 'string', 'max:50'],
            'enable_end_of_shift_report' => ['nullable', 'boolean'],
            'is_commission_eligible' => ['nullable', 'boolean'],
            'is_markup_limit_exempt' => ['nullable', 'boolean'],
        ], [
            'role_id.exists' => 'Please choose a role that belongs to the selected department.',
        ]);

        $validated['email'] = mb_strtolower(trim($validated['email']));
        $this->ensureUserIsNotDuplicate($validated);
        $this->ensureRoleBelongsToDepartment($request, $validated['role_id'], $validated['department'] ?? null);

        $user = DB::transaction(function () use ($request, $validated) {
            $user = User::create([
                'role_id'   => $validated['role_id'],
                'brand_id' => $validated['brand_id'],
                'first_name'    => $validated['first_name'],
                'last_name'     => $validated['last_name'],
                'department'    => $validated['department'] ?? null,
                'work_type'     => $validated['work_type'] ?? null,
                'email'         =>  $validated['email'],
                'phone_number' => $validated['phone_number'] ?? null,
                'hris_employee_id' => $validated['hris_employee_id'] ?? null,
                'reports_to_hris_employee_id' => $validated['reports_to_hris_employee_id'] ?? null,
                'enable_end_of_shift_report' => $request->boolean('enable_end_of_shift_report'),
                'is_commission_eligible' => $request->boolean('is_commission_eligible'),
                'is_markup_limit_exempt' => $request->boolean('is_markup_limit_exempt'),

                // Temporary random password
                'password'      => Hash::make(Str::random(32)),


                // not verified yet
                'email_verified_at'     => null,
                'password_created_at'   => null,

                // expires after 7 days
                'invitation_expires_at' => now()->addDays(7),
            ]);

            $this->syncBrandAccess($user, $request, $validated);
            return $user;
        });

        try {
            \App\Support\BrandMailer::send(\App\Support\BrandMailer::account($user->brand_id), $user->email, new UserInvitationMail($user));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return redirect()
                ->route('admin.users.index')
                ->with('error', 'User created successfully, but the invitation email could not be sent. Please check the mail connection and resend the invitation.');
        }

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'User created successfully. Invitation email sent.');
    }

    public function show(User $user, HrisEmployeeLookupClient $hrisEmployeeLookupClient)
    {
        $this->ensureAdmin();

        $user->load('role', 'permissionOverrides', 'reportsToUser', 'brand', 'accessibleBrands');
        $reportsToName = $this->reportsToName($user, $hrisEmployeeLookupClient);

        return view('admin.users.show', compact('user', 'reportsToName'));
    }

    public function edit(User $user)
    {
        $this->ensureAdmin();

        $roles = Role::with('permissionRecords')->orderBy('department')->orderBy('name')->get();
        $departments = $this->departments();
        $brands = $this->brands();
        $defaultBrandId = $this->defaultBrandId();
        $availablePermissions = $this->availablePermissions();
        $user->load('role.permissionRecords', 'permissionOverrides', 'accessibleBrands');

        return view('admin.users.edit', compact('user', 'roles', 'departments', 'brands', 'defaultBrandId', 'availablePermissions'));
    }

    public function update(Request $request, User $user)
    {
        $this->ensureAdmin();

        $validated = $request->validate([
            'role_id' => ['required', 'exists:roles,id'],
            'brand_id' => ['required', 'exists:brands,id'],
            ...$this->brandAccessRules($request),
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'department' => ['required', 'string', 'max:255', Rule::in($this->departments())],
            'work_type' => ['nullable', Rule::in(['remote', 'site', 'hybrid'])],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user)],
            'phone_number' => ['nullable', 'required_if:department,Sales', 'string', 'max:50'],
            'hris_employee_id' => ['nullable', 'string', 'max:50'],
            'reports_to_hris_employee_id' => ['nullable', 'string', 'max:50'],
            'enable_end_of_shift_report' => ['nullable', 'boolean'],
            'is_commission_eligible' => ['nullable', 'boolean'],
            'is_markup_limit_exempt' => ['nullable', 'boolean'],
            'final_permissions' => ['nullable', 'array'],
            'final_permissions.*' => ['string'],
        ]);

        $validated['email'] = mb_strtolower(trim($validated['email']));
        $this->ensureUserIsNotDuplicate($validated, $user);
        $this->ensureRoleBelongsToDepartment($request, $validated['role_id'], $validated['department'] ?? null);

        DB::transaction(function () use ($user, $request, $validated) {
            $user->update([
                ...collect($validated)->except(['final_permissions', 'is_commission_eligible', 'enable_end_of_shift_report', 'multiple_brands_enabled', 'allowed_brand_ids', 'brand_emails'])->all(),
                'enable_end_of_shift_report' => $request->boolean('enable_end_of_shift_report'),
                'is_commission_eligible' => $request->boolean('is_commission_eligible'),
                'is_markup_limit_exempt' => $request->has('is_markup_limit_exempt')
                    ? $request->boolean('is_markup_limit_exempt') : (bool) $user->is_markup_limit_exempt,
            ]);
            $this->syncUserPermissionOverrides($user, $request);
            $this->syncBrandAccess($user, $request, $validated);
        });

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'User updated successfully.');
    }

    private function brandAccessRules(Request $request): array
    {
        return [
            'multiple_brands_enabled' => ['nullable', 'boolean'],
            'allowed_brand_ids' => [Rule::requiredIf($request->boolean('multiple_brands_enabled')), 'nullable', 'array',
                ...($request->boolean('multiple_brands_enabled') ? ['min:2'] : [])],
            'allowed_brand_ids.*' => ['integer', 'distinct', Rule::exists('brands', 'id')->whereNull('deleted_at')->where('is_sales_brand', true)],
            'brand_emails' => ['nullable', 'array'],
            'brand_emails.*' => ['nullable', 'email', 'max:255'],
        ];
    }

    private function syncBrandAccess(User $user, Request $request, array $validated): void
    {
        $enabled = $request->boolean('multiple_brands_enabled');
        $ids = $enabled ? $validated['allowed_brand_ids'] : [];
        $user->unsetRelation('brand');
        if ($enabled && $user->brand?->is_sales_brand && ! in_array((int) $user->brand_id, array_map('intval', $ids), true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'allowed_brand_ids' => 'Include the primary sales brand in the eligible brands.',
            ]);
        }
        $user->update(['multiple_brands_enabled' => $enabled]);
        $emails = $validated['brand_emails'] ?? [];
        if ($enabled && array_diff(array_map('intval', array_keys($emails)), array_map('intval', $ids))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['brand_emails' => 'Only enter email addresses for the selected eligible brands.']);
        }
        $assignments = [];
        foreach ($ids as $id) {
            $email = trim((string) ($emails[$id] ?? ''));
            $assignments[$id] = ['email' => $email !== '' ? mb_strtolower($email) : null];
        }
        $user->accessibleBrands()->sync($assignments);
        $user->unsetRelation('accessibleBrands');
    }

    public function resetPassword(Request $request, User $user)
    {
        $this->ensureAdmin();

        if ($user->is($request->user())) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'You cannot reset your own password from the admin user directory.');
        }

        $expiresAt = now()->addDays(7);
        $user->forceFill([
            'password' => Hash::make(Str::random(32)),
            'password_created_at' => null,
            'invitation_expires_at' => $expiresAt,
            'remember_token' => Str::random(60),
        ]);

        try {
            \App\Support\BrandMailer::send(\App\Support\BrandMailer::account($user->brand_id), $user->email, new UserInvitationMail($user));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return redirect()
                ->route('admin.users.index')
                ->with('error', 'Password reset was not completed because the reset email could not be sent. Please check the mail connection.');
        }

        $user->save();

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Password reset link sent to {$user->email}. The link expires in 7 days.");
    }

    public function destroy(User $user)
    {
        $this->ensureAdmin();

        if ($user->id === 1) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'The first admin user cannot be deleted.');
        }

        $user->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'User deleted successfully.');
    }

    public function suspend(Request $request, User $user)
    {
        $this->ensureAdmin();

        if ($user->is($request->user())) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'You cannot suspend your own account.');
        }

        if ($user->id === 1) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'The first admin user cannot be suspended.');
        }

        $validated = $request->validate([
            'suspension_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $releasedLeadCount = 0;

        DB::transaction(function () use ($request, $user, $validated, &$releasedLeadCount) {
            $user->update([
                'suspended_at' => now(),
                'suspended_by' => $request->user()->id,
                'suspension_reason' => $validated['suspension_reason'] ?? 'User suspended or resigned.',
            ]);

            $leadIds = Lead::where('assigned_to', $user->id)
                ->whereNull('returned_at')
                ->whereNull('archived_at')
                ->where(function ($query) {
                    $query->whereNull('sales_stage')
                        ->orWhereIn('sales_stage', ['pipeline', 'prospect', 'scheduled_callback']);
                })
                ->pluck('id');

            $releasedLeadCount = $leadIds->count();

            if ($releasedLeadCount > 0) {
                Lead::whereIn('id', $leadIds)->update([
                    'previous_agent_id' => $user->id,
                    'previous_agent_released_at' => now(),
                    'previous_agent_release_reason' => $validated['suspension_reason'] ?? 'User suspended or resigned.',
                    'assigned_to' => null,
                    'assigned_date' => null,
                    'returned_at' => null,
                    'returned_by' => null,
                    'return_notes' => null,
                    'sales_stage' => null,
                    'sales_stage_updated_at' => null,
                    'lead_generation_stage' => 'ready_to_assign',
                    'verification_assigned_to' => null,
                ]);

                LeadAssignmentHistory::whereIn('lead_id', $leadIds)
                    ->whereNull('released_at')
                    ->update([
                        'released_at' => now(),
                        'released_by' => $request->user()->id,
                        'release_reason' => $validated['suspension_reason'] ?? 'User suspended or resigned.',
                    ]);
            }
        });

        return redirect()
            ->route('admin.users.index')
            ->with('success', "User suspended successfully. {$releasedLeadCount} assigned lead(s) moved to Unassigned Leads.");
    }

    public function bulkUnsuspend(Request $request)
    {
        $this->ensureAdmin();

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:500'],
            'user_ids.*' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')->whereNull('deleted_at')],
        ]);

        $count = User::whereIn('id', $validated['user_ids'])->whereNotNull('suspended_at')->update([
            'suspended_at' => null,
            'suspended_by' => null,
            'suspension_reason' => null,
        ]);

        return back()->with('success', $count === 1 ? '1 user reactivated successfully.'
            : "{$count} users reactivated. Already active users were skipped.");
    }

    public function unsuspend(User $user)
    {
        $this->ensureAdmin();

        $user->update([
            'suspended_at' => null,
            'suspended_by' => null,
            'suspension_reason' => null,
        ]);

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'User reactivated successfully.');
    }

    private function departments(): array
    {
        return Department::orderBy('name')->pluck('name')->all();
    }

    private function brands()
    {
        return Brand::orderByRaw("imprint_name = 'CreatiVision Outsourcing' desc")
            ->orderBy('imprint_name')
            ->get();
    }

    private function defaultBrandId(): ?int
    {
        return Brand::where('imprint_name', 'CreatiVision Outsourcing')->value('id');
    }

    private function ensureAdmin(): void
    {
        abort_unless(
            request()->user()?->role?->name === 'Admin'
            || request()->user()?->hasPermission('manage_users'),
            403
        );
    }

    private function availablePermissions(): array
    {
        return Permission::orderBy('id')
            ->get()
            ->mapWithKeys(fn (Permission $permission) => [
                $permission->key => [
                    'group' => $permission->group,
                    'label' => $permission->label,
                    'description' => $permission->description,
                ],
            ])
            ->all();
    }

    private function validPermissions(array $permissions): array
    {
        return collect(array_values($permissions))
            ->map(fn ($permission) => (string) $permission)
            ->intersect(array_keys($this->availablePermissions()))
            ->values()
            ->all();
    }

    private function syncUserPermissionOverrides(User $user, Request $request): void
    {
        $finalPermissions = $this->validPermissions($request->input('final_permissions', []));
        $rolePermissions = $user->role?->permissionRecords()
            ->pluck('key')
            ->all() ?? [];

        $allowed = array_values(array_diff($finalPermissions, $rolePermissions));
        $denied = array_values(array_diff($rolePermissions, $finalPermissions));

        $permissionIds = Permission::whereIn('key', array_unique([...$allowed, ...$denied]))
            ->pluck('id', 'key');

        $sync = [];

        foreach ($allowed as $permission) {
            if (isset($permissionIds[$permission]) && ! in_array($permission, $denied, true)) {
                $sync[$permissionIds[$permission]] = ['effect' => 'allow'];
            }
        }

        foreach ($denied as $permission) {
            if (isset($permissionIds[$permission])) {
                $sync[$permissionIds[$permission]] = ['effect' => 'deny'];
            }
        }

        $user->permissionOverrides()->sync($sync);
    }

    private function ensureRoleBelongsToDepartment(Request $request, int|string $roleId, ?string $department): void
    {
        $role = Role::find($roleId);

        if ($role && $department && $role->department !== $department) {
            back()
                ->withErrors(['role_id' => 'The selected role does not belong to the selected department.'])
                ->withInput()
                ->throwResponse();
        }
    }

    private function ensureUserIsNotDuplicate(array $userData, ?User $currentUser = null): void
    {
        $emailExists = User::withTrashed()
            ->when($currentUser, fn ($query) => $query->whereKeyNot($currentUser->id))
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($userData['email'])])
            ->exists();

        if ($emailExists) {
            back()
                ->withErrors(['email' => 'A user with this email already exists.'])
                ->withInput()
                ->throwResponse();
        }

        $normalizedPhone = $this->normalizePhoneForDuplicateCheck($userData['phone_number'] ?? '');

        if (($userData['department'] ?? null) === 'Sales' && $normalizedPhone !== '') {
            $phoneExists = User::withTrashed()
                ->when($currentUser, fn ($query) => $query->whereKeyNot($currentUser->id))
                ->whereNotNull('phone_number')
                ->get(['id', 'phone_number'])
                ->contains(fn (User $user) => $this->normalizePhoneForDuplicateCheck((string) $user->phone_number) === $normalizedPhone);

            if ($phoneExists) {
                back()
                    ->withErrors(['phone_number' => 'A user with this phone number already exists.'])
                    ->withInput()
                    ->throwResponse();
            }
        }
    }

    private function normalizePhoneForDuplicateCheck(string $phoneNumber): string
    {
        return preg_replace('/\D+/', '', $phoneNumber) ?? '';
    }

    private function reportsToName(User $user, HrisEmployeeLookupClient $hrisEmployeeLookupClient): ?string
    {
        if ($user->reportsToUser) {
            return trim($user->reportsToUser->first_name.' '.$user->reportsToUser->last_name);
        }

        if (! $user->reports_to_hris_employee_id) {
            return null;
        }

        $result = $hrisEmployeeLookupClient->show((string) $user->reports_to_hris_employee_id);

        if (! $result['available']) {
            return null;
        }

        $payload = $result['payload'] ?? [];
        $employee = is_array($payload)
            ? HrisReportsTo::employeeFromPayload($payload)
            : [];

        if (! is_array($employee)) {
            return null;
        }

        $name = trim((string) ($employee['phone_name'] ?? ''));

        if ($name !== '') {
            return $name;
        }

        $name = trim(implode(' ', array_filter([
            $employee['first_name'] ?? null,
            $employee['last_name'] ?? null,
        ])));

        return $name !== '' ? $name : null;
    }

}
