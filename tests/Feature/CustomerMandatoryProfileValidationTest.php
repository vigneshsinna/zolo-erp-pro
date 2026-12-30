<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Services\Tax\Gstin;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

final class CustomerMandatoryProfileValidationTest extends TestCase
{
    use UsesAiMysql;

    public function test_web_customer_store_enforces_mandatory_fields_zero_credit_and_gst_status(): void
    {
        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => 'Admin', 'is_active' => true, 'guard_name' => 'web']);

        $user = User::query()->where('role_id', 1)->first() ?? User::create([
            'name' => 'Customer Req Admin',
            'email' => 'cust_req_admin_'.uniqid().'@example.test',
            'phone' => '9666666611',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $company = Company::create([
            'legal_name' => 'Mandatory Cust Co '.uniqid(),
            'code' => 'MCUST_'.random_int(1000, 99999),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '32',
        ]);
        $branch = $company->branches()->create(['code' => 'MAIN', 'name' => 'Main Branch', 'branch_type' => 'branch']);
        $fy = $company->fiscalYears()->create([
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
            'is_closed' => false,
        ]);
        $company->users()->syncWithoutDetaching([$user->id => ['is_default' => true]]);
        DB::table('company_user_branches')->updateOrInsert(
            ['company_id' => $company->id, 'user_id' => $user->id, 'branch_id' => $branch->id]
        );
        $groupId = DB::table('customer_groups')->insertGetId([
            'company_id' => $company->id,
            'name' => 'General',
            'percentage' => '0.00',
            'is_active' => true,
        ]);

        $this->actingAs($user)->withSession([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'financial_year_id' => $fy->id,
        ]);

        // 1. Bare payload missing contact, address, GST registration, and credit fields fails validation.
        $this->from('/customer/create')->post(route('customer.store'), [
            'customer_group_id' => $groupId,
            'customer_name' => 'Incomplete Test Customer',
            'phone_number' => '9876543210',
            'pos' => 1,
        ])->assertSessionHasErrors([
            'wa_number', 'email', 'gst_registration_type', 'tax_no',
            'address', 'city', 'state', 'postal_code', 'country',
            'credit_limit', 'credit_days',
        ]);

        // 2. Registered customer without GSTIN is rejected.
        $base = [
            'customer_group_id' => $groupId,
            'customer_name' => 'Mandatory Registered '.uniqid(),
            'phone_number' => '91'.random_int(10000000, 99999999),
            'wa_number' => '91'.random_int(10000000, 99999999),
            'email' => 'reg-'.uniqid().'@example.test',
            'address' => '12 Main Road',
            'city' => 'Kochi',
            'state' => 'Kerala',
            'postal_code' => '682001',
            'country' => 'India',
            'credit_limit' => '0',
            'credit_days' => '0',
            'pos' => 1,
        ];

        $this->postJson(route('customer.store'), $base + ['gst_registration_type' => 'registered'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tax_no']);

        // 3. Registered customer with valid GSTIN and 0 credit limit/days succeeds.
        $gstin = Gstin::make('32ABCDE1234F1Z');
        $regRes = $this->postJson(route('customer.store'), $base + [
            'gst_registration_type' => 'registered',
            'tax_no' => $gstin,
        ])->assertOk();
        $regId = (int) $regRes->json('id');

        $this->assertDatabaseHas('customers', ['id' => $regId, 'company_id' => $company->id, 'tax_no' => $gstin, 'credit_days' => 0]);
        $this->assertDatabaseHas('party_tax_profiles', [
            'company_id' => $company->id, 'party_type' => 'customer', 'party_id' => $regId,
            'gstin' => $gstin, 'registration_type' => 'regular',
        ]);

        // 4. Unregistered customer without GSTIN and 0 credit limit/days succeeds and stores unregistered profile.
        $unregPayload = $base;
        $unregPayload['customer_name'] = 'Mandatory Unregistered '.uniqid();
        $unregPayload['phone_number'] = '92'.random_int(10000000, 99999999);
        $unregPayload['gst_registration_type'] = 'unregistered';
        $unregRes = $this->postJson(route('customer.store'), $unregPayload)->assertOk();
        $unregId = (int) $unregRes->json('id');

        $this->assertDatabaseHas('customers', ['id' => $unregId, 'company_id' => $company->id, 'tax_no' => null, 'credit_days' => 0]);
        $this->assertDatabaseHas('party_tax_profiles', [
            'company_id' => $company->id, 'party_type' => 'customer', 'party_id' => $unregId,
            'gstin' => null, 'registration_type' => 'unregistered',
        ]);

        // 5. Updating registered customer to unregistered clears GSTIN and flips profile.
        $this->put(route('customer.update', $regId), [
            'customer_group_id' => $groupId,
            'customer_name' => $base['customer_name'],
            'phone_number' => $base['phone_number'],
            'wa_number' => $base['wa_number'],
            'email' => $base['email'],
            'gst_registration_type' => 'unregistered',
            'tax_no' => $gstin,
            'address' => $base['address'],
            'city' => $base['city'],
            'state' => $base['state'],
            'postal_code' => $base['postal_code'],
            'country' => $base['country'],
            'credit_limit' => '0',
            'credit_days' => '0',
        ])->assertRedirect('customer');

        $this->assertDatabaseHas('customers', ['id' => $regId, 'tax_no' => null]);
        $this->assertDatabaseHas('party_tax_profiles', [
            'company_id' => $company->id, 'party_type' => 'customer', 'party_id' => $regId,
            'gstin' => null, 'registration_type' => 'unregistered',
        ]);
    }
}
