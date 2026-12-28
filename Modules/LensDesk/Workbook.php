<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

final class Workbook
{
    public const HEADERS = [
        'master' => ['Brand','Product','Base','Addition','Eye','SKU'],
        'blank' => ['Brand','Product','Base','Addition','Eye','Quantity'],
        'finished' => ['Order ref','Line ref','Brand','Product','Eye','SPH','CYL','AXIS','ADD','Quantity'],
        'prices' => ['Customer ID','SKU','Pair rate','From','To'],
    ];

    private const SAMPLES = [
        'master' => ['LB','Progressive','2','1.25','R','LB-P-2-125-R'],
        'blank' => ['LB','Progressive','2','1.25','R','60'],
        'finished' => ['SO-101','2','LB','Bifocal','L','-2.00','-0.50','90','1.50','1'],
        'prices' => ['11','LB-P','420','2026-01-01','2026-12-31'],
    ];

    public static function download(string $type): StreamedResponse
    {
        abort_unless(isset(self::HEADERS[$type]), 404);
        return response()->streamDownload(function () use ($type) {
            $book = new Spreadsheet();
            foreach (['Data','Example'] as $i => $title) {
                $sheet = ($i ? $book->createSheet() : $book->getActiveSheet())->setTitle($title);
                $sheet->fromArray(self::HEADERS[$type]);
                foreach (self::SAMPLES[$type] as $j => $value) {
                    $sheet->getColumnDimension(chr(65+$j))->setWidth(21);
                    if ($i) {
                        $sheet->setCellValueExplicit([$j+1,2], $value, DataType::TYPE_STRING);
                    }
                }
            }
            (new Writer($book))->save('php://output');
            $book->disconnectWorksheets();
        }, "lens-$type.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public static function read(string $path, string $type): array
    {
        $bad = static fn (string $msg) => throw ValidationException::withMessages(['file' => $msg]);
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            $bad('Use an XLSX workbook.');
        }
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $size += $zip->statIndex($i)['size'];
            if ($size > 12000000 || $i > 200 || preg_match('/vbaProject|externalLinks/i', $zip->getNameIndex($i))) {
                $bad('Use a small workbook without macros or external links.');
            }
        }
        $zip->close();
        $reader = new Xlsx();
        $reader->setLoadSheetsOnly(['Data']);
        $reader->setReadEmptyCells(false);
        $book = $reader->load($path);
        try {
            $sheet = $book->getSheetByName('Data');
            $headers = self::HEADERS[$type];
            if (!$sheet || $sheet->getHighestDataRow() > 2001 ||
                $sheet->getHighestDataColumn() !== chr(64+count($headers))) {
                $bad('Use the Data sheet with the template columns and up to 2,000 rows.');
            }
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $values = [];
                foreach ($row->getCellIterator('A', chr(64+count($headers))) as $cell) {
                    if ($cell->isFormula() || $cell->getDataType() === DataType::TYPE_ERROR) {
                        $bad('Remove formulas and errors at '.$cell->getCoordinate());
                    }
                    $values[] = trim((string) $cell->getValue());
                }
                if ($row->getRowIndex() === 1) {
                    if ($values !== $headers) {
                        $bad('Unexpected column names. Use the downloaded template.');
                    }
                } elseif (implode('', $values) !== '') {
                    $rows[$row->getRowIndex()] = $values;
                }
            }
            return $rows ?: $bad('Add rows to Data. Example is ignored.');
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
