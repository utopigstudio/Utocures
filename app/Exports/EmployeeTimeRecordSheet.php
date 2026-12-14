<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class EmployeeTimeRecordSheet extends BaseExport implements WithColumnFormatting, WithMapping, WithStrictNullComparison
{
    private const DURATION_FIELDS = ['programmed_hours', 'registered_hours'];

    private const MINUTES_PER_DAY = 1440;

    /** @param  array<string, string|null>  $row */
    public function map(mixed $row): array
    {
        foreach (self::DURATION_FIELDS as $field) {
            if (preg_match('/^(\d+):([0-5]\d)$/', $row[$field] ?? '', $parts)) {
                $row[$field] = ((int) $parts[1] * 60 + (int) $parts[2]) / self::MINUTES_PER_DAY;
            }
        }

        return $row;
    }

    /** @return array<string, string> */
    public function columnFormats(): array
    {
        if ($this->items->isEmpty()) {
            return [];
        }

        $firstRow = Coordinate::coordinateFromString($this->startCell())[1] + 1;
        $lastRow = $firstRow + $this->items->count() - 1;
        $formats = [];
        foreach ($this->fields as $index => $field) {
            if (in_array($field, self::DURATION_FIELDS, true)) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $formats["{$column}{$firstRow}:{$column}{$lastRow}"] = '[h]:mm';
            }
        }

        return $formats;
    }
}
