<?php

namespace App\Modules\Lead\Services;

/** CSV (UTF-8 with BOM so Excel reads it right) and Excel (SpreadsheetML 2003 XML — opens in Excel without any library). */
class TabularExport
{
    public static function csv(array $columns, array $rows): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, $columns);
        foreach ($rows as $r) { fputcsv($f, array_map(fn ($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : $v, $r)); }
        rewind($f);
        $out = "\xEF\xBB\xBF" . stream_get_contents($f);
        fclose($f);
        return $out;
    }

    public static function xls(string $sheet, array $columns, array $rows): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $cell = fn ($v) => is_int($v) || is_float($v) ? '<Cell><Data ss:Type="Number">' . $v . '</Data></Cell>' : '<Cell><Data ss:Type="String">' . $e(is_bool($v) ? ($v ? 'Yes' : 'No') : $v) . '</Data></Cell>';
        $xml = '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>'
            . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="' . $e(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $sheet), 0, 31)) . '"><Table>';
        $xml .= '<Row>' . implode('', array_map(fn ($c) => '<Cell><Data ss:Type="String">' . $e($c) . '</Data></Cell>', $columns)) . '</Row>';
        foreach ($rows as $r) { $xml .= '<Row>' . implode('', array_map($cell, $r)) . '</Row>'; }
        return $xml . '</Table></Worksheet></Workbook>';
    }
}
