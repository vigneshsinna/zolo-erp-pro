<?php

declare(strict_types=1);

namespace Tests\Unit\Ai\Multimodal;

use App\Ai\Multimodal\Schemas\InvoiceExtractionV1;
use App\Services\Optical\OpticalNameMatcher;
use App\Services\Optical\OpticalRegisterRules;
use App\Services\Platform\CompanyContext;
use Tests\TestCase;

final class OpticalRegisterExtractionTest extends TestCase
{
    public function test_optical_response_schema_supports_orders_and_lines(): void
    {
        $schema = InvoiceExtractionV1::opticalResponseSchema();

        $this->assertSame('object', $schema['type']);
        $this->assertSame(['document_type'], $schema['required']);
        $this->assertArrayHasKey('orders', $schema['properties']);
        $this->assertArrayHasKey('lines', $schema['properties']);
        $this->assertContains('confidence', $schema['properties']['orders']['items']['required']);
        $this->assertContains('uncertain_fields', $schema['properties']['orders']['items']['required']);
    }

    public function test_register_reads_overhead_signs_without_propagation_or_defaulting_blanks(): void
    {
        $raw = ['RE' => ['＋ 050', '+225', '170', null], 'LE' => ['+050', '−200', '120', '250']];
        $result = (new InvoiceExtractionV1())->validateAndNormalize(companyId: 80,
            raw: ['document_type' => 'lab_slip', 'orders' => [$raw]], isOpticalProfile: true);
        $order = $result['optical_orders'][0];
        self::assertSame([], $order['rx_warnings']);
        $read = [\App\Ai\Skills\OpticalPrescription::class, 'reading'];
        self::assertSame(['+0.50', '+2.25'], array_map($read, array_slice($order['RE'], 0, 2)));
        self::assertSame(['+0.50', '-2.00'], array_map($read, array_slice($order['LE'], 0, 2)));
        self::assertSame([null, '0.00', '0.00', '0.75', '-10.25'], array_map($read, [null, 'PL', '000', '075', '-1025']));
        self::assertFalse(\App\Ai\Skills\OpticalPrescription::signedPower($read('075')));
        self::assertFalse(\App\Ai\Skills\OpticalPrescription::signedPower('+50.01'));
    }

    public function test_register_normalization_preserves_literals_and_computes_rx_warnings(): void
    {
        $schema = new InvoiceExtractionV1();
        $result = $schema->validateAndNormalize(
            companyId: 80,
            raw: [
                'document_type' => 'lab_slip',
                'date' => '2026-12-14',
                'orders' => [
                    [
                        'no' => '01',
                        'customer' => 'hen-max peroorkada',
                        'type' => 'KBF',
                        'qty' => '1/2',
                        'finish' => '65 thin',
                        'remark' => '6670',
                        'RE' => [null, '+0.75', null, null],
                        'LE' => ['-200', '-200', '90', '+300'],
                        'confidence' => 0.62,
                        'uncertain_fields' => ['customer', 'bogus_field', 'LE.sph'],
                        'customer_id' => 999,
                    ],
                ],
            ],
            isOpticalProfile: true,
        );

        $order = $result['optical_orders'][0];
        $this->assertSame('-200', $order['LE'][0]);
        $this->assertArrayNotHasKey('customer_id', $order);
        $this->assertSame(0.62, $order['confidence']);
        $this->assertSame(['customer', 'LE.sph'], $order['uncertain_fields']);
        $this->assertNotEmpty($order['rx_warnings']);
        $joined = implode(' | ', $order['rx_warnings']);
        $this->assertStringContainsString('Low extraction confidence (62%)', $joined);
        $this->assertStringContainsString('RE has CYL (+0.75) without AXIS', $joined);
        $this->assertStringContainsString('shorthand digits', $joined);
        $this->assertNotEmpty($result['warnings']);
    }

    public function test_company_name_evidence_protects_against_location_only_and_type_code_collisions(): void
    {
        $pool = collect();
        for ($id = 1; $id <= 251; $id++) {
            $pool->push((object) ['id' => $id, 'name' => 'ABC '.$id, 'city' => 'Peroorkada']);
        }
        $pool->push((object) ['id' => 252, 'name' => 'ABC Peroorkada']);
        $pool->push((object) ['id' => 253, 'name' => 'Unrelated Peroorkada']);
        $pool->push((object) ['id' => 254, 'name' => 'Lensmax', 'city' => 'Peroorkada']);
        $match = OpticalNameMatcher::resolve('hen-max peroorkada', $pool);
        $this->assertNull($match['id']);
        $this->assertSame([254], array_column($match['candidates'], 'id'));
        $this->assertSame('unmatched', OpticalNameMatcher::resolve('Peroorkada', $pool)['status']);
        $pool->push((object) ['id' => 255, 'name' => 'Lensmax', 'city' => 'Chennai']);
        $this->assertNull(OpticalNameMatcher::resolve('Lensmax', $pool)['id']);
        $this->assertSame(254, OpticalNameMatcher::resolve('Lensmax Peroorkada', $pool)['id']);
        foreach ([['OB', 'DB'], ['KBF', 'KBP'], ['Progressive UC', 'Progressive HMC'], ['Semi Thin', 'Max Thin']] as [$a, $b]) {
            $type = OpticalNameMatcher::resolve($a, collect([(object) ['id' => 1, 'name' => $b]]), 'product_type');
            $this->assertSame('unmatched', $type['status']);
        }
    }

    public function test_fuzzy_customer_suggestions_match_handwriting_typos_without_confusing_numbered_shops(): void
    {
        $rules = new OpticalRegisterRules();
        $ctx = new CompanyContext(80, 61, 61);
        $pool = collect([
            (object) ['id' => 1, 'name' => 'lensmax peroorkada', 'city' => 'Trivandrum', 'company_name' => ''],
            (object) ['id' => 2, 'name' => 'Aditya Statue', 'city' => '', 'company_name' => ''],
            (object) ['id' => 3, 'name' => 'Thoppil', 'city' => '', 'company_name' => ''],
            (object) ['id' => 4, 'name' => 'Shop 1', 'city' => '', 'company_name' => ''],
            (object) ['id' => 5, 'name' => 'Shop 2', 'city' => '', 'company_name' => ''],
        ]);

        $henMax = $rules->suggestCustomers($ctx, 'hen-max peroorkada', 3, $pool);
        $this->assertNotEmpty($henMax);
        $this->assertSame('lensmax peroorkada', $henMax[0]['name']);

        $lensMan = $rules->suggestCustomers($ctx, 'lensman peroorkada', 3, $pool);
        $this->assertNotEmpty($lensMan);
        $this->assertSame('lensmax peroorkada', $lensMan[0]['name']);

        $aditya = $rules->suggestCustomers($ctx, 'aditya stathe', 3, $pool);
        $this->assertNotEmpty($aditya);
        $this->assertSame('Aditya Statue', $aditya[0]['name']);

        $numbered = $rules->suggestCustomers($ctx, 'Shop 1', 3, $pool);
        $this->assertSame([], $numbered);
    }
}
