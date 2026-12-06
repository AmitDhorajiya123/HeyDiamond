<?php

declare(strict_types=1);

namespace App\Services;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class StreamingExcelExport
{
    private const MAX_ROWS_PER_SHEET = 1_048_576;

    /** @param array<int, array{key: string, label: string}> $columns
     *  @param iterable<array<int, scalar|null>> $rows
     */
    public function download(string $fileName, string $sheetName, array $columns, iterable $rows): StreamedResponse
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'heydiamond-export-');
        if ($temporaryPath === false) {
            throw new \RuntimeException('Unable to allocate a temporary export file.');
        }

        $writer = new Writer();
        try {
            $writer->setCreator('Hey Diamond');
            $writer->openToFile($temporaryPath);

            $headers = array_column($columns, 'label');
            $lastColumnIndex = count($columns) - 1;
            $sheetIndex = 1;
            $sheet = $writer->getCurrentSheet();
            $this->configureSheet($sheet, $sheetName, $sheetIndex, $columns);
            $writer->addRow(Row::fromValues($headers));
            $sheetRowCount = 1;

            foreach ($rows as $values) {
                if ($sheetRowCount >= self::MAX_ROWS_PER_SHEET) {
                    $sheet->setAutoFilter(new AutoFilter(0, 1, $lastColumnIndex, $sheetRowCount));
                    $sheet = $writer->addNewSheetAndMakeItCurrent();
                    $this->configureSheet($sheet, $sheetName, ++$sheetIndex, $columns);
                    $writer->addRow(Row::fromValues($headers));
                    $sheetRowCount = 1;
                }

                $writer->addRow(Row::fromValues($values));
                ++$sheetRowCount;
            }

            $sheet->setAutoFilter(new AutoFilter(0, 1, $lastColumnIndex, $sheetRowCount));
            $writer->close();
        } catch (Throwable $exception) {
            try {
                $writer->close();
            } catch (Throwable) {
                // Preserve the original export failure.
            }

            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }

            throw $exception;
        }

        $fileSize = filesize($temporaryPath);

        return response()->streamDownload(static function () use ($temporaryPath): void {
            // A stray output buffer prefix corrupts ZIP-based XLSX files. Clear
            // buffered output before sending the workbook bytes.
            while (ob_get_level() > 0) {
                if (! ob_end_clean()) {
                    @ob_clean();
                    break;
                }
            }

            try {
                readfile($temporaryPath);
            } finally {
                if (is_file($temporaryPath)) {
                    unlink($temporaryPath);
                }
            }
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length' => (string) $fileSize,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<int, array{key: string, label: string}> $columns */
    private function configureSheet($sheet, string $baseName, int $index, array $columns): void
    {
        $suffix = $index > 1 ? ' '.(string) $index : '';
        $sheet->setName(mb_substr($baseName, 0, 31 - mb_strlen($suffix)).$suffix);
        $sheet->setSheetView((new SheetView())->setFreezeRow(1));

        foreach ($columns as $columnIndex => $column) {
            $sheet->setColumnWidth((float) min(max(mb_strlen($column['label']) + 3, 14), 42), $columnIndex + 1);
        }
    }
}
