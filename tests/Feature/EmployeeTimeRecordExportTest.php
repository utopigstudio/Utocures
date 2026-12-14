<?php

use App\Exports\EmployeeTimeRecordExport;
use App\Models\Client;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Writer;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

test('time record workbooks preserve numeric durations over 24 hours, zero and non-applicable text', function () {
    app()->setLocale('es');
    config(['excel.temporary_files.local_path' => sys_get_temp_dir()]);
    $user = User::factory()->create(['email' => 'employee@test.es']);
    $employee = Employee::factory()->make(['time_record_mode' => Employee::TIME_RECORD_FREE]);
    $employee->setRelation('user', $user)
        ->setRelation('assignedHours', new Collection)
        ->setRelation('timeRecords', new Collection);
    $employee->grouped_details = [['programmed_hours' => 'No aplica', 'registered_hours' => '00:00']];
    $client = Client::factory()->make(['programmed_hours' => '160:30', 'registered_hours' => '140:15']);
    $client->grouped_details = [['employee_name' => $user->name, 'programmed_hours' => '160:30', 'registered_hours' => '140:15']];
    $export = new EmployeeTimeRecordExport(collect([$employee]), collect([$client]), [
        ['Fecha inicio:', '2026-10-01'], ['Fecha fin:', '2026-10-31'],
    ]);

    $file = app(Writer::class)->export($export, Excel::XLSX);
    try {
        $workbook = IOFactory::load($file->getLocalPath());
    } finally {
        $file->delete();
    }

    expect($workbook->getSheetNames())->toBe(['Empleadas y clientes', 'Clientes y empleadas', 'Empleadas']);
    expect($workbook->getSheet(2)->getCell('B2')->getValue())->toBe('2026-10-31');
    expect($workbook->getSheet(2)->getCell('B4')->getValue())->toBe('Horas programadas');
    foreach ([[0, 'D', 'E'], [2, 'B', 'C']] as [$sheetIndex, $planned, $registered]) {
        $sheet = $workbook->getSheet($sheetIndex);
        expect($sheet->getCell($planned.'5')->getValue())->toBe('No aplica');
        expect($sheet->getCell($registered.'5')->getDataType())->toBe(DataType::TYPE_NUMERIC);
        expect($sheet->getCell($registered.'5')->getValue())->toEqual(0);
        expect($sheet->getStyle($registered.'5')->getNumberFormat()->getFormatCode())->toBe('[h]:mm');
    }

    $clients = $workbook->getSheet(1);
    foreach (['D5' => 160.5, 'E5' => 140.25, 'D6' => 160.5, 'E6' => 140.25] as $address => $hours) {
        expect($clients->getCell($address)->getDataType())->toBe(DataType::TYPE_NUMERIC);
        expect($clients->getCell($address)->getValue() * 24)->toEqualWithDelta($hours, 0.000001);
        expect($clients->getStyle($address)->getNumberFormat()->getFormatCode())->toBe('[h]:mm');
    }
});
