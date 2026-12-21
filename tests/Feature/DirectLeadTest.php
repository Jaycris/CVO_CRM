<?php

namespace Tests\Feature;

use App\Models\{Brand, Lead, LeadAssignmentHistory, Permission, Role, SalesActivity, SalesEndorsement, SalesPayment, User};
use App\Support\SalesActivitySync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DirectLeadTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;
    private Brand $other;
    private User $manager;
    private User $agent;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) !== '2026_09_25_000003_add_monthly_period_to_reward_unlocks.php')), '--realpath' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->brand = Brand::firstOrCreate(['imprint_name' => 'Inkspire Media House'], ['is_sales_brand' => true]);
        $this->brand->update(['is_sales_brand' => true]);
        $this->other = Brand::create(['imprint_name' => 'Horizon Maple Media', 'is_sales_brand' => true]);
        $this->manager = $this->user('Admin', $this->brand);
        $this->agent = $this->user('Direct Sales Agent', $this->brand, ['department' => 'Sales', 'is_commission_eligible' => true]);
        $permission = Permission::firstOrCreate(['key' => 'view_assigned_leads'], ['label' => 'Assigned leads', 'group' => 'Leads']);
        $this->agent->role->permissionRecords()->syncWithoutDetaching([$permission->id]);
        $this->actingAs($this->manager);
    }

    private function user(string $roleName, Brand $brand, array $attributes = []): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['slug' => str($roleName)->slug()->toString(), 'department' => 'Administration']);
        return User::factory()->create($attributes + ['role_id' => $role->id, 'brand_id' => $brand->id, 'department' => 'Administration']);
    }

    private function payload(array $extra = []): array
    {
        return array_replace(['brand_id' => $this->brand->id, 'assigned_to' => $this->agent->id,
            'book_title' => 'Direct Lead Book', 'author_name' => 'Management Author',
            'phone_numbers' => '5551234567', 'email' => 'direct@example.com'], $extra);
    }

    public function test_admin_ceo_and_coo_can_create_and_assign_with_audited_source_and_agent_visibility(): void
    {
        foreach (['Admin', 'CEO', 'COO'] as $index => $role) {
            $manager = $role === 'Admin' ? $this->manager : $this->user($role, $this->brand);
            $this->actingAs($manager)->get(route('leads.direct.create'))->assertOk()->assertSee('Save Lead');
            $this->post(route('leads.direct.store'), $this->payload(['book_title' => 'Direct book '.$index,
                'author_name' => 'Author '.$index, 'phone_numbers' => '555000000'.$index, 'email' => 'lead'.$index.'@example.com']))
                ->assertSessionHasNoErrors()->assertRedirect(route('leads.direct'));
            $lead = Lead::latest('id')->firstOrFail();
            $this->assertSame('management', $lead->lead_source);
            $this->assertEquals($manager->id, $lead->created_by);
            $this->assertEquals($this->agent->id, $lead->assigned_to);
            $this->assertNotNull($lead->assigned_date);
            $this->assertNull($lead->verified_at);
            $this->assertDatabaseHas('lead_assignment_histories', ['lead_id' => $lead->id, 'agent_id' => $this->agent->id, 'assigned_by' => $manager->id]);
            $this->get(route('leads.direct'))->assertOk()->assertSee('Direct book '.$index)->assertSee('Source: Management');
        }
        $this->assertDatabaseCount('leads', 3);
        $this->assertDatabaseCount('lead_assignment_histories', 3);
        $this->actingAs($this->agent)->get(route('leads.new'))->assertOk()->assertSee('Direct book 0');
        $this->get(route('leads.assigned'))->assertOk()->assertSee('Direct book 0');
    }

    public function test_non_management_roles_cannot_access_direct_routes_even_with_create_and_assign_permissions(): void
    {
        $miner = $this->user('Lead Miner', $this->brand, ['department' => 'Lead Generation']);
        $permissions = Permission::whereIn('key', ['create_leads', 'assign_leads'])->pluck('id');
        $miner->role->permissionRecords()->syncWithoutDetaching($permissions);
        foreach ([$miner, $this->agent] as $user) {
            $this->actingAs($user)->get(route('leads.direct'))->assertForbidden();
            $this->get(route('leads.direct.create'))->assertForbidden();
            $this->post(route('leads.direct.store'), $this->payload())->assertForbidden();
        }
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_source_is_preserved_after_unassignment_and_excluded_from_mine_leads_and_mining_counts(): void
    {
        $this->post(route('leads.direct.store'), $this->payload())->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();
        $this->post(route('leads.unassign'), ['lead_ids' => [$lead->id], 'return_to' => route('leads.direct')])->assertSessionHasNoErrors();
        $this->assertSame('management', $lead->fresh()->lead_source);
        // Even resetting the workflow cannot turn a management lead into mined production.
        $lead->update(['lead_generation_stage' => null]);
        Lead::create(['brand_id' => $this->brand->id, 'created_by' => $this->manager->id,
            'book_title' => 'Normal mined lead', 'author_name' => 'Mined Author', 'phone_numbers' => ['5559999999']]);
        $this->get(route('leads.index'))->assertOk()->assertDontSee('Direct Lead Book')->assertSee('Normal mined lead');
        $this->get(route('leads.my'))->assertOk()->assertDontSee('Direct Lead Book')->assertSee('Normal mined lead');
        $this->get(route('leads.direct'))->assertOk()->assertSee('Direct Lead Book');
        $this->assertEquals(1, $this->manager->minedLeads()->count());
    }

    public function test_brand_access_and_assignee_eligibility_are_enforced_and_shared_agents_are_supported(): void
    {
        $restricted = $this->user('CEO', $this->brand);
        $this->actingAs($restricted)->post(route('leads.direct.store'), $this->payload(['brand_id' => $this->other->id]))->assertForbidden();
        $this->actingAs($this->manager)->post(route('leads.direct.store'), $this->payload(['brand_id' => $this->other->id]))->assertSessionHasErrors('assigned_to');
        $this->agent->update(['multiple_brands_enabled' => true]);
        $this->agent->accessibleBrands()->sync([$this->brand->id, $this->other->id]);
        $this->post(route('leads.direct.store'), $this->payload(['brand_id' => $this->other->id]))->assertSessionHasNoErrors();
        $this->assertEquals($this->other->id, Lead::firstOrFail()->brand_id);
        $this->assertEquals($this->brand->id, $this->agent->fresh()->brand_id);
    }

    public function test_inactive_ineligible_or_deleted_assignees_are_rejected_without_partial_records(): void
    {
        foreach ([['suspended_at' => now()], ['is_commission_eligible' => false]] as $attributes) {
            $original = $this->agent->getAttributes();
            $this->agent->update($attributes);
            $this->post(route('leads.direct.store'), $this->payload())->assertSessionHasErrors('assigned_to');
            $this->agent->setRawAttributes($original)->save();
        }
        $this->agent->delete();
        $this->post(route('leads.direct.store'), $this->payload())->assertSessionHasErrors('assigned_to');
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('lead_assignment_histories', 0);
    }

    public function test_duplicates_are_blocked_and_source_cannot_be_spoofed_on_normal_creation(): void
    {
        $this->post(route('leads.direct.store'), $this->payload())->assertSessionHasNoErrors();
        $this->post(route('leads.direct.store'), $this->payload())->assertSessionHasErrors('phone_numbers');
        $this->post(route('leads.store'), $this->payload(['author_name' => 'Normal Author', 'book_title' => 'Normal Book',
            'phone_numbers' => '5557777777', 'email' => 'normal@example.com', 'lead_source' => 'management']))->assertSessionHasNoErrors();
        $normal = Lead::where('book_title', 'Normal Book')->firstOrFail();
        $this->assertSame('mined', $normal->lead_source);
        $this->assertNull($normal->assigned_to);
        $this->assertDatabaseCount('leads', 2);
        $this->assertDatabaseCount('lead_assignment_histories', 1);
    }

    public function test_management_lead_sales_do_not_credit_the_creator_as_a_lead_miner(): void
    {
        $this->post(route('leads.direct.store'), $this->payload())->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();
        $endorsement = SalesEndorsement::create(['brand_id' => $this->brand->id, 'agent_id' => $this->agent->id,
            'lead_id' => $lead->id, 'author_name' => $lead->author_name, 'book_title' => $lead->book_title,
            'contact_number' => '5551234567', 'email' => 'direct@example.com', 'street_name' => 'Street',
            'city_state' => 'City', 'zip_code' => '1000', 'isbn' => '123', 'payment' => 'Full Payment', 'remarks' => '',
            'services' => 'Direct service', 'amount' => 1000]);
        $payment = SalesPayment::create(['brand_id' => $this->brand->id, 'sales_endorsement_id' => $endorsement->id,
            'amount' => 1000, 'payment_method' => 'Card', 'status' => 'Payment Success', 'sold_date' => today()]);
        SalesActivitySync::sync($payment);
        $activity = SalesActivity::where('sales_payment_id', $payment->id)->firstOrFail();
        $this->assertNull($activity->lead_miner_id);
        $this->assertEquals($this->agent->id, $activity->agent_id);
        $this->assertEquals(1000, $activity->amount);
    }

    public function test_managers_can_build_an_unassigned_pool_and_save_another_without_mining_credit_or_notifications(): void
    {
        foreach (['Admin', 'CEO', 'COO'] as $index => $role) {
            $manager = $role === 'Admin' ? $this->manager : $this->user($role, $this->brand);
            $response = $this->actingAs($manager)->post(route('leads.direct.store'), $this->payload([
                'assigned_to' => null, 'add_another' => true, 'author_name' => 'Pool author '.$index,
                'book_title' => 'Pool book '.$index, 'phone_numbers' => '555888000'.$index, 'email' => 'pool'.$index.'@example.com',
            ]))->assertSessionHasNoErrors()->assertRedirect(route('leads.direct.create'));
            $lead = Lead::latest('id')->firstOrFail();
            $this->assertNull($lead->assigned_to);
            $this->assertNull($lead->assigned_date);
            $this->assertSame('management', $lead->lead_source);
            $this->assertEquals(0, $manager->minedLeads()->count());
        }
        $this->assertDatabaseCount('lead_assignment_histories', 0);
        Notification::assertNothingSent();
        $this->actingAs($this->manager)->get(route('leads.index'))->assertOk()->assertDontSee('Pool book');
        $page = $this->get(route('leads.direct'))->assertOk()->assertSee('Pool book 0');
        $this->assertEquals(3, $page->viewData('summaryCards')[1]['count']);
        $this->actingAs($this->agent)->get(route('leads.new'))->assertOk()->assertDontSee('Pool book');
    }

    private function unassigned(array $extra = []): Lead
    {
        return Lead::create($extra + ['brand_id' => $this->brand->id, 'created_by' => $this->manager->id,
            'lead_source' => 'management', 'book_title' => 'Unassigned Direct Book', 'author_name' => 'Pool author',
            'phone_numbers' => ['5554444444']]);
    }

    public function test_ceo_can_bulk_assign_unverified_direct_leads_with_audit_history_and_agent_visibility(): void
    {
        $first = $this->unassigned(['book_title' => 'First Direct Book']);
        $second = $this->unassigned(['book_title' => 'Second Direct Book']);
        $ceo = $this->user('CEO', $this->brand);
        $data = ['lead_ids' => [$first->id, $second->id], 'assigned_to' => $this->agent->id];
        $this->actingAs($ceo)->get(route('leads.direct'))->assertOk()->assertSee(route('leads.direct.assign'), false);
        $this->post(route('leads.direct.assign'), $data)->assertSessionHasNoErrors()->assertRedirect(route('leads.direct'));
        foreach ([$first, $second] as $lead) {
            $this->assertEquals($this->agent->id, $lead->fresh()->assigned_to);
            $this->assertNull($lead->fresh()->verified_at);
            $this->assertSame('management', $lead->fresh()->lead_source);
            $this->assertDatabaseHas('lead_assignment_histories', ['lead_id' => $lead->id, 'agent_id' => $this->agent->id, 'assigned_by' => $ceo->id]);
        }
        $this->post(route('leads.direct.assign'), $data)->assertSessionHasErrors('lead_ids');
        $this->assertDatabaseCount('lead_assignment_histories', 2);
        Notification::assertSentToTimes($this->agent, \App\Notifications\LeadAssignedNotification::class, 1);
        $this->actingAs($this->agent)->get(route('leads.new'))->assertOk()->assertSee('First Direct Book')->assertSee('Second Direct Book');
    }

    public function test_bulk_assignment_rejects_mined_or_inactive_leads_without_partially_assigning_the_batch(): void
    {
        $direct = $this->unassigned();
        $mined = $this->unassigned(['lead_source' => 'mined']);
        $this->post(route('leads.direct.assign'), ['lead_ids' => [$direct->id, $mined->id], 'assigned_to' => $this->agent->id])
            ->assertSessionHasErrors('lead_ids');
        $mined->update(['lead_source' => 'management', 'archived_at' => now()]);
        $this->post(route('leads.direct.assign'), ['lead_ids' => [$direct->id, $mined->id], 'assigned_to' => $this->agent->id])
            ->assertSessionHasErrors('lead_ids');
        $this->assertNull($direct->fresh()->assigned_to);
        $this->assertNull($mined->fresh()->assigned_to);
        $this->assertDatabaseCount('lead_assignment_histories', 0);
    }

    public function test_bulk_assignment_requires_management_and_brand_eligibility_for_every_selected_lead(): void
    {
        $direct = $this->unassigned();
        $other = $this->unassigned(['brand_id' => $this->other->id]);
        $data = ['lead_ids' => [$direct->id, $other->id], 'assigned_to' => $this->agent->id];
        $this->actingAs($this->agent)->post(route('leads.direct.assign'), $data)->assertForbidden();
        $this->actingAs($this->manager)->post(route('leads.direct.assign'), $data)->assertSessionHasErrors('assigned_to');
        $this->agent->update(['multiple_brands_enabled' => true]);
        $this->agent->accessibleBrands()->sync([$this->brand->id, $this->other->id]);
        $ceo = $this->user('CEO', $this->brand);
        $this->actingAs($ceo)->post(route('leads.direct.assign'), $data)->assertForbidden();
        $this->assertNull($direct->fresh()->assigned_to);
        $this->assertDatabaseCount('lead_assignment_histories', 0);
        $this->actingAs($this->manager)->post(route('leads.direct.assign'), $data)->assertSessionHasNoErrors();
        $this->assertEquals($this->agent->id, $other->fresh()->assigned_to);
        $this->assertEquals($this->other->id, $other->fresh()->brand_id);
    }

    public function test_bulk_assignment_rejects_ineligible_or_suspended_employees_and_duplicate_ids(): void
    {
        $direct = $this->unassigned();
        $data = ['lead_ids' => [$direct->id], 'assigned_to' => $this->agent->id];
        $this->agent->update(['is_commission_eligible' => false]);
        $this->post(route('leads.direct.assign'), $data)->assertSessionHasErrors('assigned_to');
        $this->agent->update(['is_commission_eligible' => true, 'suspended_at' => now()]);
        $this->post(route('leads.direct.assign'), $data)->assertSessionHasErrors('assigned_to');
        $this->post(route('leads.direct.assign'), array_replace($data, ['lead_ids' => [$direct->id, $direct->id]]))
            ->assertSessionHasErrors('lead_ids.0');
        $this->assertNull($direct->fresh()->assigned_to);
        $this->assertDatabaseCount('lead_assignment_histories', 0);
        Notification::assertNothingSent();
    }

    private function csv(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('direct-leads.csv', $contents);
    }

    public function test_management_can_import_unassigned_leads_with_fixed_source_and_a_downloadable_template(): void
    {
        foreach (['Admin', 'CEO', 'COO'] as $index => $role) {
            $actor = $role === 'Admin' ? $this->manager : $this->user($role, $this->brand);
            $this->actingAs($actor)->get(route('leads.direct.import'))->assertOk()->assertSee('Brand for this upload');
            $this->get(route('leads.direct.import.template'))->assertOk()->assertDownload('direct-lead-import-template.csv');
            $csv = "Book Title,Author Name,Phone Numbers,Email,assigned_to,lead_source,created_by,brand_id\n"
                ."CSV Book $index,CSV Author $index,555666000$index,csv$index@example.com,{$this->agent->id},mined,{$this->agent->id},{$this->other->id}\n";
            $this->post(route('leads.direct.import.store'), ['brand_id' => $this->brand->id, 'lead_csv' => $this->csv($csv),
                'assigned_to' => $this->agent->id, 'lead_source' => 'mined', 'return_to' => route('leads.my')])
                ->assertSessionHasNoErrors()->assertRedirect(route('leads.direct'))
                ->assertSessionHas('import_summary', ['total' => 1, 'imported' => 1, 'skipped' => 0]);
            $lead = Lead::where('book_title', 'CSV Book '.$index)->firstOrFail();
            $this->assertEquals($this->brand->id, $lead->brand_id);
            $this->assertEquals($actor->id, $lead->created_by);
            $this->assertSame('management', $lead->lead_source);
            $this->assertNull($lead->assigned_to);
            $this->assertNull($lead->assigned_date);
            $this->assertEquals(0, $actor->minedLeads()->count());
        }
        $this->assertDatabaseCount('lead_assignment_histories', 0);
        Notification::assertNothingSent();
        $this->actingAs($this->manager)->get(route('leads.index'))->assertOk()->assertDontSee('CSV Book');
        $this->get(route('leads.direct'))->assertOk()->assertSee('CSV Book 0')->assertSee('Import CSV');
        $this->actingAs($this->agent)->get(route('leads.new'))->assertOk()->assertDontSee('CSV Book');
    }

    public function test_direct_csv_import_rejects_non_management_and_unpermitted_or_non_sales_brands(): void
    {
        $csv = "Book Title,Author Name,Phone Numbers\nRestricted Book,Restricted Author,5553333333\n";
        $this->actingAs($this->agent)->get(route('leads.direct.import'))->assertForbidden();
        $this->get(route('leads.direct.import.template'))->assertForbidden();
        $this->post(route('leads.direct.import.store'), ['brand_id' => $this->brand->id, 'lead_csv' => $this->csv($csv)])->assertForbidden();
        $ceo = $this->user('CEO', $this->brand);
        $this->actingAs($ceo)->post(route('leads.direct.import.store'), ['brand_id' => $this->other->id, 'lead_csv' => $this->csv($csv)])->assertForbidden();
        $parent = Brand::create(['imprint_name' => 'Direct Import Parent', 'is_sales_brand' => false]);
        $this->actingAs($this->manager)->post(route('leads.direct.import.store'), ['brand_id' => $parent->id, 'lead_csv' => $this->csv($csv)])
            ->assertSessionHasErrors('brand_id');
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_direct_csv_import_reports_duplicates_and_invalid_rows_and_imports_only_valid_rows(): void
    {
        $this->unassigned(['phone_numbers' => ['5551111111']]);
        $csv = "Book Title,Author Name,Phone Numbers,Email\n"
            ."Existing phone,Author A,5551111111,a@example.com\n"
            ."Valid CSV Book,Author B,5552222222,b@example.com\n"
            ."Invalid CSV Book,Author C,5553333333,invalid-email\n"
            ."Repeated phone,Author D,5552222222,d@example.com\n";
        $this->post(route('leads.direct.import.store'), ['brand_id' => $this->brand->id, 'lead_csv' => $this->csv($csv)])
            ->assertSessionHasNoErrors()->assertRedirect(route('leads.direct'))
            ->assertSessionHas('import_summary', ['total' => 4, 'imported' => 1, 'skipped' => 3]);
        $this->assertDatabaseCount('leads', 2);
        $this->assertCount(3, session('import_skipped_rows'));
        $this->assertNull(Lead::where('book_title', 'Valid CSV Book')->firstOrFail()->assigned_to);
        $this->assertDatabaseCount('lead_assignment_histories', 0);
    }

    public function test_csv_bom_is_supported_and_missing_headers_or_empty_files_do_not_create_leads(): void
    {
        $this->post(route('leads.direct.import.store'), ['brand_id' => $this->brand->id,
            'lead_csv' => $this->csv("Book Title,Author Name\nBad Book,Author\n")])->assertSessionHasErrors('lead_csv');
        $this->post(route('leads.direct.import.store'), ['brand_id' => $this->brand->id,
            'lead_csv' => $this->csv("Book Title,Author Name,Phone Numbers\n")])->assertSessionHasErrors('lead_csv');
        $this->assertDatabaseCount('leads', 0);
        $this->post(route('leads.direct.import.store'), ['brand_id' => $this->brand->id,
            'lead_csv' => $this->csv("\xEF\xBB\xBFBook Title,Author Name,Phone Numbers\nBOM Book,BOM Author,5551112222\n")])
            ->assertSessionHasNoErrors()->assertSessionHas('import_summary', ['total' => 1, 'imported' => 1, 'skipped' => 0]);
        $this->assertDatabaseHas('leads', ['book_title' => 'BOM Book', 'lead_source' => 'management']);
    }

    public function test_regular_csv_import_keeps_mined_source_even_if_direct_fields_are_submitted(): void
    {
        $csv = "Book Title,Author Name,Phone Numbers\nRegular CSV Book,Regular Author,5552221111\n";
        $this->post(route('leads.import.store'), ['lead_csv' => $this->csv($csv), 'brand_id' => $this->other->id,
            'lead_source' => 'management', 'assigned_to' => $this->agent->id])->assertSessionHasNoErrors();
        $lead = Lead::firstOrFail();
        $this->assertSame('mined', $lead->lead_source);
        $this->assertEquals($this->manager->brand_id, $lead->brand_id);
        $this->assertNull($lead->assigned_to);
    }

    public function test_commission_eligible_managers_in_other_departments_are_listed_and_can_receive_direct_leads(): void
    {
        $manager = $this->user('Manager', $this->brand, ['department' => 'Administration', 'is_commission_eligible' => true]);
        $form = $this->get(route('leads.direct.create'))->assertOk();
        $this->assertTrue($form->viewData('directAssignees')->contains('id', $manager->id));
        $page = $this->get(route('leads.direct'))->assertOk();
        $this->assertTrue($page->viewData('salesAssignees')->contains('id', $manager->id));
        $first = $this->unassigned();
        $this->post(route('leads.direct.assign'), ['lead_ids' => [$first->id], 'assigned_to' => $manager->id])->assertSessionHasNoErrors();
        $this->assertEquals($manager->id, $first->fresh()->assigned_to);
        $this->post(route('leads.direct.store'), $this->payload(['assigned_to' => $manager->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('leads', ['book_title' => 'Direct Lead Book', 'assigned_to' => $manager->id]);
        $manager->update(['is_commission_eligible' => false]);
        $this->assertFalse($this->get(route('leads.direct'))->assertOk()->viewData('salesAssignees')->contains('id', $manager->id));
    }
}
