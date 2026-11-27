<?php

namespace App\Services\Reports;

use App\Models\Company;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyProfileService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Single authoritative exporter for server-side report PDFs, Excel (.xlsx) workbooks, and print letterheads.
 */
class GlobalReportExportService
{
    public const IDENTIFIER_HEADER_REGEX = '/phone|mobile|code|\bno\b|number|\bid\b|year|pin|gst|hsn|sac|ref|serial/i';

    public function __construct(
        private readonly CompanyProfileService $companyProfile,
    ) {
    }

    /**
     * Resolve active company letterhead metadata identical to layout/partials/print-letterhead.blade.php.
     *
     * @return array{name:string,legal_name:?string,address:?string,gstin:?string,contact_line:string,logo_url:?string,logo_data_uri:?string,fy:?string,printed_at:string,printed_by:?string,slug:string}
     */
    public function letterhead(?CompanyContext $context = null, ?Company $company = null): array
    {
        if (!$company && $context?->companyId) {
            $company = Company::find($context->companyId);
        }
        if (!$company) {
            $companyId = session('company_id');
            if ($companyId) {
                $company = Company::find($companyId);
            }
        }

        $generalSetting = Schema::hasTable('general_settings') ? DB::table('general_settings')->first() : null;
        $name = (string) ($generalSetting->company_name ?? $generalSetting->site_title ?? config('app.name', 'zoloERP'));
        $legal = null;
        $address = null;
        $gstin = null;
        $contact = [];
        $logoUrl = null;
        $logoDataUri = null;

        if ($company) {
            $registration = Schema::hasTable('tax_registrations')
                ? DB::table('tax_registrations')
                    ->where('company_id', $company->id)
                    ->where('status', 'active')
                    ->whereNotNull('gstin')
                    ->orderByDesc('effective_from')
                    ->first(['gstin', 'legal_name', 'trade_name', 'address'])
                : null;

            $legal = $registration->legal_name ?? $company->legal_name;
            $name = (string) (($registration->trade_name ?? null) ?: ($company->trade_name ?: ($legal ?: $name)));
            $address = ($registration->address ?? null) ?: $this->companyProfile->fullAddress($company);
            $gstin = $registration->gstin ?? null;
            $contact = array_filter([
                $company->phone ? 'Ph: ' . $company->phone : null,
                $company->email,
                $company->website,
            ]);
            if ($company->logo && is_file(public_path($company->logo))) {
                $logoUrl = asset($company->logo);
                $mime = @mime_content_type(public_path($company->logo)) ?: 'image/png';
                $raw = @file_get_contents(public_path($company->logo));
                if ($raw !== false) {
                    $logoDataUri = 'data:' . $mime . ';base64,' . base64_encode($raw);
                }
            }
        } elseif (!empty($generalSetting->site_logo) && is_file(public_path('logo/' . $generalSetting->site_logo))) {
            $logoUrl = url('logo', $generalSetting->site_logo);
            $mime = @mime_content_type(public_path('logo/' . $generalSetting->site_logo)) ?: 'image/png';
            $raw = @file_get_contents(public_path('logo/' . $generalSetting->site_logo));
            if ($raw !== false) {
                $logoDataUri = 'data:' . $mime . ';base64,' . base64_encode($raw);
            }
        }

        $fy = session('financial_year_label') ?: null;
        if (!$fy && Schema::hasTable('financial_years') && session('financial_year_id')) {
            $fy = DB::table('financial_years')->where('id', session('financial_year_id'))->value('label');
        }

        $metaParts = array_filter(array_merge([$gstin ? 'GSTIN: ' . $gstin : null], $contact));
        $slug = Str::slug($name, '_') ?: 'Company';

        return [
            'name' => $name,
            'legal_name' => $legal && strcasecmp($legal, $name) !== 0 ? $legal : null,
            'address' => $address ?: null,
            'gstin' => $gstin ?: null,
            'contact_line' => implode('  ·  ', $metaParts),
            'logo_url' => $logoUrl,
            'logo_data_uri' => $logoDataUri,
            'fy' => $fy ? (str_starts_with((string) $fy, 'FY') ? (string) $fy : 'FY ' . $fy) : null,
            'printed_at' => now()->format('d M Y, h:i A'),
            'printed_by' => auth()->check() ? auth()->user()->name : null,
            'slug' => $slug,
        ];
    }

    /**
     * Stream a uniformly formatted .xlsx workbook with merged letterhead, frozen table header, typed numeric cells, and A4 page setup.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>|null  $totals
     * @param  array<string, string>  $filters
     */
    public function downloadExcel(
        string $title,
        array $headers,
        array $rows,
        ?array $totals = null,
        array $filters = [],
        ?CompanyContext $context = null,
        ?Company $company = null,
        ?string $filename = null
    ): StreamedResponse {
        $letterhead = $this->letterhead($context, $company);
        $colCount = max(1, count($headers));
        $lastCol = Coordinate::stringFromColumnIndex($colCount);

        [$numericCols, $groupedCols, $decimalsByCol] = $this->analyzeColumns($headers, $rows, $totals);

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator($letterhead['name'])
            ->setTitle($title)
            ->setSubject($title);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[:\\\\\/?*\[\]]/', ' ', $title) ?: 'Report', 0, 31));
        $sheet->setShowGridlines(true);

        // Rows 1-4: Merged global letterhead + report title + filters
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', $letterhead['name']);
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $subLine = implode('  ·  ', array_filter([$letterhead['address'], $letterhead['contact_line']]));
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValue('A2', $subLine);
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['size' => 9, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(17);

        $sheet->mergeCells("A3:{$lastCol}3");
        $sheet->setCellValue('A3', mb_strtoupper($title));
        $sheet->getStyle("A3:{$lastCol}3")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '0F172A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(20);

        $filterParts = [];
        foreach ($filters as $k => $v) {
            if ($v !== '' && $v !== null) {
                $filterParts[] = "{$k}: {$v}";
            }
        }
        $filterParts[] = 'Generated: ' . $letterhead['printed_at'];
        if ($letterhead['printed_by']) {
            $filterParts[] = 'By: ' . $letterhead['printed_by'];
        }
        $sheet->mergeCells("A4:{$lastCol}4");
        $sheet->setCellValue('A4', implode('   |   ', $filterParts));
        $sheet->getStyle("A4:{$lastCol}4")->applyFromArray([
            'font' => ['size' => 9, 'italic' => true, 'color' => ['rgb' => '64748B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0F172A']]],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(18);
        $sheet->getRowDimension(5)->setRowHeight(8);

        // Row 6: Frozen table header
        $headerRowIndex = 6;
        $colWidths = [];
        foreach ($headers as $idx => $label) {
            $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValueExplicit("{$colLetter}{$headerRowIndex}", (string) $label, DataType::TYPE_STRING);
            $sheet->getStyle("{$colLetter}{$headerRowIndex}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '0F172A']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                'alignment' => [
                    'horizontal' => !empty($numericCols[$idx]) ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_LEFT,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                    'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']],
                    'left' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                    'right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                ],
            ]);
            $colWidths[$idx] = mb_strlen((string) $label) + 4;
        }
        $sheet->getRowDimension($headerRowIndex)->setRowHeight(21);
        $sheet->freezePane('A7');

        // Body rows
        $rowIndex = 7;
        foreach ($rows as $rowOffset => $rowValues) {
            $zebra = ($rowOffset % 2) === 1;
            $rowBg = $zebra ? 'F8FAFC' : 'FFFFFF';
            for ($c = 0; $c < $colCount; $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c + 1);
                $rawVal = $rowValues[$c] ?? '';
                $this->writeFormattedCell($sheet, "{$colLetter}{$rowIndex}", $rawVal, !empty($numericCols[$c]), !empty($groupedCols[$c]), $decimalsByCol[$c] ?? 2);
                $sheet->getStyle("{$colLetter}{$rowIndex}")->applyFromArray([
                    'font' => ['size' => 9.5, 'color' => ['rgb' => '0F172A']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $rowBg]],
                    'alignment' => [
                        'horizontal' => !empty($numericCols[$c]) ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_LEFT,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                        'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                        'left' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                        'right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                    ],
                ]);
                $colWidths[$c] = max($colWidths[$c], mb_strlen((string) $rawVal) + 3);
            }
            $sheet->getRowDimension($rowIndex)->setRowHeight(18);
            $rowIndex++;
        }

        // Optional totals row
        if ($totals !== null && count($totals) > 0) {
            for ($c = 0; $c < $colCount; $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c + 1);
                $rawVal = $totals[$c] ?? '';
                $this->writeFormattedCell($sheet, "{$colLetter}{$rowIndex}", $rawVal, !empty($numericCols[$c]), !empty($groupedCols[$c]), $decimalsByCol[$c] ?? 2);
                $sheet->getStyle("{$colLetter}{$rowIndex}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '0F172A']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                    'alignment' => [
                        'horizontal' => !empty($numericCols[$c]) ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_LEFT,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0F172A']],
                        'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                        'left' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                        'right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                    ],
                ]);
                $colWidths[$c] = max($colWidths[$c], mb_strlen((string) $rawVal) + 3);
            }
            $sheet->getRowDimension($rowIndex)->setRowHeight(20);
        }

        foreach ($colWidths as $c => $w) {
            $colLetter = Coordinate::stringFromColumnIndex($c + 1);
            $sheet->getColumnDimension($colLetter)->setWidth(min(44, max(10, $w)));
        }

        $pageSetup = $sheet->getPageSetup();
        $pageSetup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $pageSetup->setOrientation($colCount > 7 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $pageSetup->setFitToWidth(1);
        $pageSetup->setFitToHeight(0);
        $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.35)->setRight(0.35);

        $downloadName = $filename ?: ($letterhead['slug'] . '_' . (Str::slug($title, '_') ?: 'Report') . '_' . now()->format('Y-m-d') . '.xlsx');

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $downloadName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Render and stream a standardized DomPDF report matching the Global Report Design.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>|null  $totals
     * @param  array<string, string>  $filters
     */
    public function downloadPdf(
        string $title,
        array $headers,
        array $rows,
        ?array $totals = null,
        array $filters = [],
        ?CompanyContext $context = null,
        ?Company $company = null,
        ?string $filename = null
    ) {
        $letterhead = $this->letterhead($context, $company);
        [$numericCols, $groupedCols, $decimalsByCol] = $this->analyzeColumns($headers, $rows, $totals);
        $colCount = max(1, count($headers));
        $landscape = $colCount > 7;

        $html = view('backend.reports.layouts.global-pdf', [
            'title' => $title,
            'letterhead' => $letterhead,
            'headers' => $headers,
            'rows' => $rows,
            'totals' => $totals,
            'filters' => $filters,
            'numericCols' => $numericCols,
            'groupedCols' => $groupedCols,
            'decimalsByCol' => $decimalsByCol,
            'landscape' => $landscape,
        ])->render();

        $pdf = Pdf::loadHTML($html)->setPaper('a4', $landscape ? 'landscape' : 'portrait');
        $downloadName = $filename ?: ($letterhead['slug'] . '_' . (Str::slug($title, '_') ?: 'Report') . '_' . now()->format('Y-m-d') . '.pdf');

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $downloadName . '"',
        ]);
    }

    /**
     * @return array{0: array<int, bool>, 1: array<int, bool>, 2: array<int, int>}
     */
    private function analyzeColumns(array $headers, array $rows, ?array $totals): array
    {
        $colCount = count($headers);
        $numeric = array_fill(0, $colCount, false);
        $grouped = array_fill(0, $colCount, false);
        $decimals = array_fill(0, $colCount, 2);

        for ($c = 0; $c < $colCount; $c++) {
            $nonEmpty = [];
            foreach ($rows as $r) {
                $v = trim((string) ($r[$c] ?? ''));
                if ($v !== '' && $v !== '—' && $v !== '-') {
                    $nonEmpty[] = $v;
                }
            }
            if (empty($nonEmpty) && $totals && isset($totals[$c])) {
                $tv = trim((string) $totals[$c]);
                if ($tv !== '' && $tv !== '—' && $tv !== '-') {
                    $nonEmpty[] = $tv;
                }
            }
            if (!empty($nonEmpty)) {
                $allNumeric = true;
                $maxDec = 0;
                foreach ($nonEmpty as $val) {
                    $normalized = str_replace([',', '₹', 'Rs.', 'Rs', 'INR', ' '], '', $val);
                    if (!preg_match('/^-?\d+(\.\d+)?$/', $normalized)) {
                        $allNumeric = false;
                        break;
                    }
                    if (str_contains($normalized, '.')) {
                        $maxDec = max($maxDec, min(4, strlen(explode('.', $normalized)[1])));
                    }
                }
                $numeric[$c] = $allNumeric;
                $isIdentifier = (bool) preg_match(self::IDENTIFIER_HEADER_REGEX, (string) ($headers[$c] ?? ''));
                $grouped[$c] = $allNumeric && !$isIdentifier;
                $decimals[$c] = $maxDec > 0 ? $maxDec : 0;
            }
        }

        return [$numeric, $grouped, $decimals];
    }

    private function writeFormattedCell($sheet, string $coord, mixed $rawVal, bool $isNumeric, bool $isGrouped, int $decimals): void
    {
        $str = (string) ($rawVal ?? '');
        if ($isNumeric && $str !== '' && $str !== '—' && $str !== '-') {
            $normalized = str_replace([',', '₹', 'Rs.', 'Rs', 'INR', ' '], '', $str);
            if (preg_match('/^-?\d+(\.\d+)?$/', $normalized)) {
                $sheet->setCellValueExplicit($coord, (float) $normalized, DataType::TYPE_NUMERIC);
                $fmt = $isGrouped
                    ? ($decimals > 0 ? '#,##0.' . str_repeat('0', $decimals) : '#,##0')
                    : '0';
                $sheet->getStyle($coord)->getNumberFormat()->setFormatCode($fmt);

                return;
            }
        }

        $safe = preg_match('/^[=+@\-\t\r]/', $str) ? "'" . $str : $str;
        $sheet->setCellValueExplicit($coord, $safe, DataType::TYPE_STRING);
    }
}
