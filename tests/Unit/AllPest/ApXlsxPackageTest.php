<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/core/XlsxWriter.php';

/** Excel rejects a workbook whose parts are out of the order the file format fixes, even though other tools open it. */
final class ApXlsxPackageTest extends TestCase
{
    private function part(string $name): string
    {
        $x = NuXlsx::create('Test');
        $x->sheet('One')->header(['A', 'B'])->row(['x', 1.5]);
        $tmp = sys_get_temp_dir() . '/ap_pkg_' . bin2hex(random_bytes(4)) . '.xlsx';
        file_put_contents($tmp, $x->toString());
        $z = new ZipArchive();
        $this->assertTrue($z->open($tmp) === true);
        $s = (string)$z->getFromName($name);
        $z->close(); unlink($tmp);
        return $s;
    }

    public function testWorkbookListsSheetsBeforeCalculationSettings(): void
    {
        $wb = $this->part('xl/workbook.xml');
        $this->assertTrue(strpos($wb, '<sheets>') !== false && strpos($wb, '<calcPr') !== false);
        $this->assertTrue(strpos($wb, '<sheets>') < strpos($wb, '<calcPr'), 'sheets must come before calcPr or Excel calls the file corrupt');
    }

    public function testWorksheetPartsAreInTheOrderExcelExpects(): void
    {
        $ws = $this->part('xl/worksheets/sheet1.xml');
        $order = ['<dimension', '<sheetViews', '<sheetFormatPr', '<cols', '<sheetData', '<autoFilter', '<mergeCells', '<pageMargins'];
        $last = -1;
        foreach ($order as $tag) {
            $p = strpos($ws, $tag);
            if ($p === false) { continue; }
            $this->assertTrue($p > $last, "$tag is out of order");
            $last = $p;
        }
    }
}
