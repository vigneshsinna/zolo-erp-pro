<?php

declare(strict_types=1);

namespace Modules\LensDesk\Tests;

use Illuminate\Validation\ValidationException;
use Modules\LensDesk\Workbook;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class WorkbookTest extends TestCase
{
    public function test_desk_reads_large_blank_file_without_evaluating_formulas(): void
    {
        $file = tempnam(sys_get_temp_dir(),'lens');
        $book = new Spreadsheet();
        try {
            $sheet = $book->getActiveSheet()->setTitle('Data');
            $sheet->fromArray(Workbook::HEADERS['blank']);
            for ($i = 2; $i <= 1201; $i++) {
                $sheet->fromArray(['LB','Progressive '.$i,'0','1.25','R','1'], null, 'A'.$i, true);
            }
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $writer->save($file);
            $rows = Workbook::read($file,'blank');
            self::assertCount(1200,$rows);
            self::assertSame('0',$rows[2][2]);
            self::assertSame('Progressive 1201',$rows[1201][1]);
            $sheet->setCellValue('F2','=1+2');
            $writer->save($file);
            $this->expectException(ValidationException::class);
            Workbook::read($file,'blank');
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
    }
}
