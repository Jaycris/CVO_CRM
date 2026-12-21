<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Lead;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesActivity;
use App\Models\SalesEndorsement;
use App\Models\Service;
use App\Models\User;
use App\Support\SalesMtdCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SalesEndorsementPricingTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;
    private Service $service;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) !== '2026_09_25_000003_add_monthly_period_to_reward_unlocks.php')), '--realpath' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $brand = Brand::create(['imprint_name' => 'Pricing Test Brand']);
        $role = Role::create(['name' => 'Pricing Agent', 'slug' => 'pricing-agent', 'department' => 'Sales']);
        $role->permissionRecords()->sync(Permission::whereIn('key', ['submit_sales_endorsement', 'view_own_sales_endorsements'])->pluck('id'));
        $this->agent = User::factory()->create([
            'brand_id' => $brand->id, 'role_id' => $role->id, 'department' => 'Sales',
            'is_commission_eligible' => true, 'is_commission_threshold_exempt' => true,
        ]);
        $this->service = Service::create(['brand_id' => $brand->id, 'name' => 'Pricing Service', 'category' => 'Marketing', 'price' => 2999, 'is_active' => true]);
        $this->actingAs($this->agent);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'service_id' => $this->service->id, 'services' => 'Forged service name', 'markup_amount' => '0',
            'author_name' => 'Pricing Author', 'contact_number' => '5550100', 'email' => 'author@example.test',
            'street_name' => 'Street', 'city_state' => 'City', 'zip_code' => '1000',
            'book_title' => 'Pricing Book', 'isbn' => '123', 'payment' => 'Installment Payment',
            'amount' => 2999, 'service_price_snapshot' => 1,
        ], $overrides);
    }

    private function submit(array $overrides = []): SalesEndorsement
    {
        $this->post(route('sales.endorsements.store'), $this->payload($overrides))
            ->assertSessionHasNoErrors()->assertRedirect(route('sales.endorsements.index'));
        return SalesEndorsement::latest('id')->firstOrFail();
    }

    public function test_entered_total_derives_zero_partial_and_maximum_markup_from_server_price(): void
    {
        foreach (['0' => '2999.00', '2998.99' => '5997.99', '2999.00' => '5998.00'] as $markup => $total) {
            $record = $this->submit(['amount' => $total, 'markup_amount' => '999999']);
            $this->assertSame('2999.00', $record->service_price_snapshot);
            $this->assertSame($this->service->name, $record->services);
            $this->assertSame($total, $record->amount);
            $this->assertSame($total, $record->amount_to_be_paid);
            $this->assertEquals($markup, $record->markup_amount);
        }
        $this->get(route('sales.endorsements.index'))->assertOk()->assertSee('Markup: $2,999.00')->assertSee('Service: $2,999.00');
    }

    public function test_excess_below_price_negative_missing_and_fractional_cent_totals_are_rejected(): void
    {
        foreach (['5998.01', '2998.99', '-1', '2999.001', 'text', null, '10000000000'] as $amount) {
            $this->post(route('sales.endorsements.store'), $this->payload(['amount' => $amount]))->assertSessionHasErrors('amount');
        }
        $this->assertDatabaseCount('sales_endorsements', 0);
    }

    public function test_custom_unpriced_disabled_deleted_and_other_brand_services_cannot_bypass_the_limit(): void
    {
        foreach ([['price' => null], ['is_active' => false]] as $change) {
            $this->service->update($change);
            $this->post(route('sales.endorsements.store'), $this->payload())->assertSessionHasErrors('service_id');
            $this->service->update(['price' => 2999, 'is_active' => true]);
        }
        foreach ([null, 999999] as $id) {
            $this->post(route('sales.endorsements.store'), $this->payload(['service_id' => $id]))->assertSessionHasErrors('service_id');
        }
        $other = Brand::create(['imprint_name' => 'Other Pricing Brand']);
        $this->service->update(['brand_id' => $other->id]);
        $this->post(route('sales.endorsements.store'), $this->payload())->assertSessionHasErrors('service_id');
        $this->service->delete();
        $this->post(route('sales.endorsements.store'), $this->payload())->assertSessionHasErrors('service_id');
        $this->assertDatabaseCount('sales_endorsements', 0);
    }

    public function test_current_service_price_is_checked_again_when_form_is_submitted(): void
    {
        $this->service->update(['price' => 100]);
        $this->post(route('sales.endorsements.store'), $this->payload(['amount' => 2999]))->assertSessionHasErrors('amount');
        $record = $this->submit(['amount' => '199.99']);
        $this->assertSame('199.99', $record->amount);
        $this->assertSame('100.00', $record->service_price_snapshot);
    }

    public function test_existing_endorsements_are_not_repriced_or_backfilled(): void
    {
        $legacy = SalesEndorsement::create(array_replace($this->payload(), [
            'brand_id' => $this->agent->brand_id, 'agent_id' => $this->agent->id,
            'amount' => 20000, 'amount_to_be_paid' => 20000, 'services' => $this->service->name,
            'service_price_snapshot' => null, 'markup_amount' => null,
        ]));
        $before = $legacy->fresh()->getAttributes();
        $this->submit(['amount' => 5998]);
        $this->get(route('sales.endorsements.index'))->assertOk()->assertSee('$20,000.00');
        $this->assertSame($before, $legacy->fresh()->getAttributes());
    }

    private function activity(SalesEndorsement $record, string $date, float $amount): SalesActivity
    {
        return SalesActivity::create([
            'brand_id' => $record->brand_id, 'agent_id' => $record->agent_id, 'sales_endorsement_id' => $record->id,
            'service_id' => $record->service_id, 'service_name' => $record->services,
            'author_name' => $record->author_name, 'book_title' => $record->book_title,
            'activity_type' => 'payment_success', 'amount' => $amount, 'agent_credit_amount' => $amount,
            'payment_method' => 'Card', 'payment_status' => 'Payment Success', 'sold_date' => $date,
        ]);
    }

    public function test_installments_use_saved_price_after_catalog_changes_and_do_not_share_other_contract_bases(): void
    {
        $this->service->update(['price' => 1000]);
        $first = $this->submit(['amount' => 1500]);
        $this->activity($first, '2026-10-01', 500);
        $nextPayment = $this->activity($first, '2026-11-01', 1000);
        $this->service->update(['price' => 9000]);
        $rows = SalesMtdCalculator::statementRows(collect([$nextPayment->fresh()]));
        $this->assertEquals(500, $rows->first()['service_amount']);
        $this->assertEquals(500, $rows->first()['markup_amount']);
        $this->assertSame('1500.00', $first->fresh()->amount);

        $second = $this->submit(['amount' => 9000]);
        $secondPayment = $this->activity($second, '2026-11-01', 9000);
        $rows = SalesMtdCalculator::statementRows(collect([$nextPayment->fresh(), $secondPayment->fresh()]));
        $this->assertEquals(9500, $rows->sum('service_amount'));
        $this->assertEquals(500, $rows->sum('markup_amount'));
    }

    public function test_form_options_include_pricing_and_support_assigned_leads_from_another_brand(): void
    {
        $other = Brand::create(['imprint_name' => 'Assigned Pricing Brand']);
        $service = Service::create(['brand_id' => $other->id, 'name' => 'Other service', 'category' => 'Marketing', 'price' => 123]);
        $lead = Lead::create(['brand_id' => $other->id, 'assigned_to' => $this->agent->id, 'created_by' => $this->agent->id,
            'author_name' => 'Assigned Author', 'book_title' => 'Assigned Book', 'phone_numbers' => ['5550100']]);
        $this->get(route('sales.endorsements.create'))->assertOk()
            ->assertViewHas('serviceOptions', fn ($options) => collect($options)->contains(fn ($option) => $option['id'] === $service->id && $option['price'] === '123.00'))
            ->assertSee('Maximum markup: $')->assertSee('name="amount"', false)->assertDontSee('name="markup_amount"', false);
        $record = $this->submit(['lead_id' => $lead->id, 'service_id' => $service->id, 'amount' => 246]);
        $this->assertSame('246.00', $record->amount);
        $this->assertSame('123.00', $record->markup_amount);
        $this->assertEquals($other->id, $record->brand_id);
    }

    public function test_only_saved_employee_exemption_allows_totals_above_twice_the_service_price(): void
    {
        $this->assertFalse($this->agent->fresh()->is_markup_limit_exempt);
        $this->post(route('sales.endorsements.store'), $this->payload(['amount' => 10000, 'markup_amount' => 0,
            'is_markup_limit_exempt' => true, 'service_price_snapshot' => 0]))->assertSessionHasErrors('amount');
        $this->agent->update(['is_markup_limit_exempt' => true]);
        $record = $this->submit(['amount' => 10000, 'markup_amount' => 0]);
        $this->assertSame('10000.00', $record->amount);
        $this->assertSame('7001.00', $record->markup_amount);
        $this->assertSame('2999.00', $record->service_price_snapshot);
        $this->agent->update(['is_markup_limit_exempt' => false]);
        $this->assertSame('10000.00', $record->fresh()->amount);
        $this->post(route('sales.endorsements.store'), $this->payload(['amount' => 10000]))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('sales_endorsements', 1);
    }

    public function test_exemption_does_not_allow_discounted_totals_invalid_services_or_values_outside_storage_limits(): void
    {
        $this->agent->update(['is_markup_limit_exempt' => true]);
        foreach ([2998.99, -1, '10000000000', '2999.001'] as $amount) {
            $this->post(route('sales.endorsements.store'), $this->payload(['amount' => $amount]))->assertSessionHasErrors('amount');
        }
        $this->service->update(['is_active' => false]);
        $this->post(route('sales.endorsements.store'), $this->payload(['amount' => 10000]))->assertSessionHasErrors('service_id');
        $this->assertDatabaseCount('sales_endorsements', 0);
    }

    public function test_zero_priced_services_and_cent_boundaries_use_the_same_server_rules(): void
    {
        $this->service->update(['price' => '0.01']);
        $record = $this->submit(['amount' => '0.02']);
        $this->assertSame('0.01', $record->markup_amount);
        $this->post(route('sales.endorsements.store'), $this->payload(['amount' => '0.03']))->assertSessionHasErrors('amount');
        $this->service->update(['price' => 0]);
        $this->assertSame('0.00', $this->submit(['amount' => 0])->markup_amount);
        $this->post(route('sales.endorsements.store'), $this->payload(['amount' => '0.01']))->assertSessionHasErrors('amount');
    }
}
