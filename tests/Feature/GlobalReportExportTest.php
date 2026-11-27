<?php

namespace Tests\Feature;

use App\Services\Reports\GlobalReportExportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\CommercialTestCase;

class GlobalReportExportTest extends CommercialTestCase
{
    public function test_global_report_export_service_generates_formatted_excel_workbook(): void
    {
        $exporter = app(GlobalReportExportService::class);
        $context = $this->context();
        $headers = ['Date', 'Reference', 'Customer', 'Phone', 'Grand Total', 'Paid', 'Due'];
        $rows = [
            ['26/11/2026', 'MJ-00001', 'Alpha Optics', '9876543210', '12500.00', '5000.00', '7500.00'],
            ['27/11/2026', '=CMD', 'Beta Lens', '9988776655', '3500.50', '0.00', '3500.50'],
        ];
        $totals = ['TOTALS', '', '', '', '16000.50', '5000.00', '11000.50'];

        $response = $exporter->downloadExcel(
            'Sales Register',
            $headers,
            $rows,
            $totals,
            ['Period' => 'Nov 2026'],
            $context,
            $this->company
        );

        ob_start();
        $response->sendContent();
        $binary = ob_get_clean();

        $this->assertNotEmpty($binary);
        $tmp = tempnam(sys_get_temp_dir(), 'zolo_xlsx_');
        file_put_contents($tmp, $binary);
        try {
            $spreadsheet = IOFactory::load($tmp);
            $sheet = $spreadsheet->getActiveSheet();

            $this->assertSame('A7', $sheet->getFreezePane());
            $this->assertSame('SALES REGISTER', $sheet->getCell('A3')->getValue());
            $this->assertSame('Date', $sheet->getCell('A6')->getValue());
            $this->assertSame('Due', $sheet->getCell('G6')->getValue());

            // Numeric amounts stored as numeric types; identifiers and formulas stored safely as strings
            $this->assertSame('n', $sheet->getCell('E7')->getDataType());
            $this->assertEquals(12500.00, $sheet->getCell('E7')->getValue());
            $this->assertSame("'=CMD", $sheet->getCell('B8')->getValue());
            $this->assertSame('9876543210', (string) $sheet->getCell('D7')->getValue());
            $this->assertEquals(16000.50, $sheet->getCell('E9')->getValue());
        } finally {
            @unlink($tmp);
        }
    }

    public function test_global_report_export_service_generates_landscape_pdf_for_wide_reports(): void
    {
        $exporter = app(GlobalReportExportService::class);
        $context = $this->context();
        $headers = ['Date', 'Reference', 'Created By', 'Customer', 'Warehouse', 'Sale Status', 'Payment Status', 'Method', 'Grand Total', 'Paid', 'Due'];
        $rows = [
            ['26/11/2026', 'MJ-00001', 'admin', 'LenzBreeze Buyer', 'Main', 'Completed', 'Due', 'Credit', '70.00', '0.00', '70.00'],
        ];
        $totals = ['TOTAL', '', '', '', '', '', '', '', '70.00', '0.00', '70.00'];

        $response = $exporter->downloadPdf('Sales Bills', $headers, $rows, $totals, [], $context, $this->company);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
    }

    public function test_client_table_exports_builds_non_clipping_landscape_pdf_and_valid_xlsx(): void
    {
        $script = <<<'JS'
const path = require('path');
const fs = require('fs');
const JSZip = require(path.resolve('public/vendor/datatable/jszip.min.js'));
global.window = { JSZip };
const exp = require(path.resolve('public/js/table-exports.js'));

const head = ['Date', 'Reference', 'Created By', 'Customer', 'Warehouse', 'Sale Status', 'Payment Status', 'Payment Method', 'Grand Total', 'Paid', 'Due', 'Action'];
const body = [['26/11/2026', 'MJ-00001 Non-GST', 'admin', 'Test Customer Name', 'LenzBreeze - Main', 'Completed', 'Due', 'Credit', '70.00', '0.00', '70.00', 'Edit']];
const footer = ['Total', '', '', '', '', '', '', '', '70.00', '0.00', '70.00', ''];
const meta = { companyName: 'LenzBreeze', companyLines: ['GSTIN: 32ABCDE1234F1Z5'], stampLines: ['FY 2026-27'], reportTitle: 'Sales Bills Register', filters: ['Warehouse: Main'], filename: 'LenzBreeze_Sales_Bills' };

const pdf = exp.buildPdfDefinition(head, body, footer, meta);
if (pdf.pageOrientation !== 'landscape') throw new Error('Expected landscape for 11 columns');
const tableNode = pdf.content.find(n => n && n.table);
if (!tableNode) throw new Error('Missing table node');
if (tableNode.table.widths.length !== 11) throw new Error('Expected Action column stripped, got ' + tableNode.table.widths.length);
const totalWidth = Math.round(tableNode.table.widths.reduce((a, b) => a + b, 0) * 10) / 10;
if (Math.abs(totalWidth - 793.9) > 1.0) throw new Error('Width must fill A4 landscape printable area, got ' + totalWidth);

const files = exp.buildXlsxFiles(head, body, footer, meta);
const zip = new JSZip();
Object.keys(files).forEach(k => zip.file(k, files[k]));
zip.generateAsync({ type: 'nodebuffer' }).then(buf => {
  fs.writeFileSync(process.argv[2], buf);
  console.log('CLIENT_EXPORT_OK');
});
JS;

        $tmpXlsx = tempnam(sys_get_temp_dir(), 'zolo_client_xlsx_') . '.xlsx';
        $tmpJs = tempnam(sys_get_temp_dir(), 'zolo_export_test_') . '.js';
        file_put_contents($tmpJs, $script);

        try {
            $output = [];
            $code = 0;
            exec('node ' . escapeshellarg($tmpJs) . ' ' . escapeshellarg($tmpXlsx) . ' 2>&1', $output, $code);
            $this->assertSame(0, $code, implode("\n", $output));
            $this->assertContains('CLIENT_EXPORT_OK', $output);

            $spreadsheet = IOFactory::load($tmpXlsx);
            $sheet = $spreadsheet->getActiveSheet();
            $this->assertSame('LenzBreeze', (string) $sheet->getCell('A1')->getValue());
            $this->assertSame('SALES BILLS REGISTER', (string) $sheet->getCell('A3')->getValue());
            $this->assertSame('Due', (string) $sheet->getCell('K6')->getValue());
            // Action column (L) must be stripped completely
            $this->assertSame('', (string) $sheet->getCell('L6')->getValue());
            $this->assertEquals(70.0, $sheet->getCell('I7')->getValue());
        } finally {
            @unlink($tmpJs);
            @unlink($tmpXlsx);
        }
    }

    public function test_print_summary_views_use_global_print_layout_without_bespoke_css(): void
    {
        $cgHtml = view('backend.report.customer_group_summary_print', [
            'rows' => [['name' => 'Retailer One', 'phone' => '9876543210', 'bill_count' => 2, 'sales_total' => 500, 'paid_total' => 200, 'returns_total' => 0, 'balance_due' => 300]],
            'totals' => ['bill_count' => 2, 'sales_total' => 500, 'paid_total' => 200, 'returns_total' => 0, 'balance_due' => 300],
            'groupName' => 'Opticians',
            'startingDate' => '2026-04-01',
            'endingDate' => '2026-11-27',
            'company' => $this->company,
        ])->render();

        $this->assertStringContainsString('erp-print.css', $cgHtml);
        $this->assertStringContainsString('class="erp-print-header"', $cgHtml);
        $this->assertStringContainsString('class="erp-print-table"', $cgHtml);
        $this->assertStringNotContainsString('<style>', $cgHtml);

        $pbHtml = view('backend.warranty.reports.periodic_billing_print', [
            'rows' => [['period' => '2026-11', 'gst_count' => 1, 'gst_total' => 1000, 'estimate_count' => 0, 'estimate_total' => 0, 'returns_total' => 0, 'net_total' => 1000, 'paid_total' => 1000]],
            'totals' => ['bill_count' => 1, 'gst_total' => 1000, 'estimate_total' => 0, 'returns_total' => 0, 'net_total' => 1000, 'paid_total' => 1000],
            'mode' => 'monthly',
            'startDate' => '2026-11-01',
            'endDate' => '2026-11-30',
            'company' => $this->company,
        ])->render();

        $this->assertStringContainsString('erp-print.css', $pbHtml);
        $this->assertStringContainsString('class="erp-print-header"', $pbHtml);
        $this->assertStringContainsString('class="erp-print-table"', $pbHtml);
        $this->assertStringNotContainsString('<style>', $pbHtml);
    }
}
