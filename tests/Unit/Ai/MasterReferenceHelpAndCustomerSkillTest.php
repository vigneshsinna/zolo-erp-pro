<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\Deterministic\DeterministicReadRouter;
use App\Ai\Deterministic\MasterReferenceHelp;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Requirements\CustomerSetupRequirementsProvider;
use App\Ai\Requirements\CustomerUpdateRequirementsProvider;
use App\Ai\Skills\CustomerMasterSkill;
use App\Services\Platform\CompanyContext;
use Tests\TestCase;

final class MasterReferenceHelpAndCustomerSkillTest extends TestCase
{
    public function test_router_matches_read_only_field_help_and_never_swallows_writes(): void
    {
        $router = new DeterministicReadRouter();

        $plan = $router->plan('what is Customer group id?');
        $this->assertSame('master_help', $plan['type'] ?? null);
        $this->assertSame('customer_groups', $plan['topic'] ?? null);

        $this->assertSame('warehouses', $router->plan('list warehouses')['topic'] ?? null);
        $this->assertSame('customer_fields', $router->plan('what customer details are required?')['topic'] ?? null);
        $this->assertSame('customer_gst', $router->plan('what about unregistered customer?')['topic'] ?? null);
        $this->assertSame('customer_credit', $router->plan('what are credit terms?')['topic'] ?? null);
        $this->assertSame('customer_address', $router->plan('explain postal code')['topic'] ?? null);

        $this->assertNull(MasterReferenceHelp::match('create customer group VIP'));
        $this->assertNull(MasterReferenceHelp::match('update customer credit days to 30'));
        $this->assertNull(MasterReferenceHelp::match('delete customer group 30'));
    }

    public function test_customer_master_skill_handles_gst_registration_address_and_credit_terms(): void
    {
        $skill = new CustomerMasterSkill();

        $blank = $skill->missingDetails(['name' => 'Thoppil']);
        $this->assertSame([
            'Customer Group',
            'Phone Number',
            'WhatsApp Number',
            'Email',
            'GSTIN',
            'Address',
            'City',
            'State',
            'Postal Code',
            'Country',
            'Credit Limit',
            'Credit Days',
        ], $blank['missing_required']);
        $this->assertSame(['Search Alias'], $blank['missing_optional']);

        $registered = $skill->missingDetails([
            'name' => 'Thoppil',
            'customer_group_id' => 30,
            'phone_number' => '9876543210',
            'wa_number' => '9876543210',
            'email' => 'thoppil@example.test',
            'gst_registration_type' => 'registered',
            'address' => 'MG Road',
            'city' => 'Kochi',
            'state' => 'Kerala',
            'postal_code' => '682001',
            'country' => 'India',
            'credit_limit' => 0,
            'credit_days' => 0,
        ]);
        $this->assertSame(['GSTIN'], $registered['missing_required']);

        $unregistered = $skill->missingDetails([
            'name' => 'Thoppil',
            'customer_group_id' => 30,
            'phone_number' => '9876543210',
            'wa_number' => '9876543210',
            'email' => 'thoppil@example.test',
            'gst_registration_type' => 'unregistered',
            'address' => 'MG Road',
            'city' => 'Kochi',
            'state' => 'Kerala',
            'postal_code' => '682001',
            'country' => 'India',
            'credit_limit' => 0,
            'credit_days' => 0,
        ]);
        $this->assertSame([], $unregistered['missing_required']);
        $this->assertSame(['Search Alias'], $unregistered['missing_optional']);

        $this->assertSame('unregistered', $skill->parseGstStatus('Unregistered customer'));
        $this->assertSame('registered', $skill->parseGstStatus('GST registered'));
        $this->assertSame('registered', $skill->parseGstStatus('32ABCDE1234F1Z5', true));
        $this->assertSame('unknown', $skill->parseGstStatus('no gstin'));
    }

    public function test_customer_requirements_providers_expose_humanized_labels(): void
    {
        $principal = new AiPrincipal(
            actorId: 1,
            companyId: 80,
            branchId: 61,
            financialYearId: 61,
            permittedToolNames: ['setup.customer.create.v1'],
            requestId: '11111111-1111-1111-1111-111111111111',
            isActive: true,
        );
        $ctx = new WorkflowTaskContext($principal, new CompanyContext(80, 61, 61));

        foreach ([new CustomerSetupRequirementsProvider(), new CustomerUpdateRequirementsProvider()] as $provider) {
            $labels = [];
            foreach ($provider->requirements($ctx) as $req) {
                $labels[$req->fieldPath] = $req->label;
            }
            $this->assertSame('Customer Group', $labels['customer_group_id']);
            $this->assertSame('Postal Code', $labels['postal_code']);
            $this->assertSame('WhatsApp Number', $labels['wa_number']);
            $this->assertSame('Credit Limit', $labels['credit_limit']);
            $this->assertSame('Credit Days', $labels['credit_days']);
            $this->assertSame('Search Alias', $labels['search_alias']);
            $this->assertNotContains('Customer group id', $labels);
        }
    }
}
