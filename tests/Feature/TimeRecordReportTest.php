<?php

use App\Http\Middleware\SetupCheck;
use App\Models\AssignedHour;
use App\Models\AssignedHoursTemplate;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Service;
use App\Models\User;
use App\Models\UserRole;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->withoutMiddleware(SetupCheck::class);
    $this->travelTo(now()->setDate(2026, 11, 5)->setTime(12, 0));
    $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
});

function reportEmployee(): Employee
{
    $user = User::factory()->create(['role' => UserRole::EMPLOYEE, 'name' => 'Worker A', 'email' => 'employee@test.es']);

    $employee = Employee::factory()->make([
        'user_id' => $user->id, 'country_id' => 'es', 'gender_id' => 1, 'time_record_mode' => Employee::TIME_RECORD_WORK,
    ]);
    $employee->saveQuietly();

    return $employee;
}

function reportVisit(Employee $employee, string $date, string $clientName = 'Client A'): AssignedHour
{
    $client = Client::factory()->make(['name' => $clientName, 'country_id' => 'es', 'gender_id' => 1]);
    $client->saveQuietly();
    $service = Service::create(['name' => 'Support', 'icon_slug' => 'test', 'color' => 1, 'price' => 10, 'discount_partner' => 0]);

    $template = AssignedHoursTemplate::factory()->create([
        'employee_id' => $employee->id, 'client_id' => $client->id, 'service_id' => $service->id,
        'recurrency' => 0, 'date' => $date, 'time_start' => '09:00', 'time_end' => '16:00',
    ]);

    return $template->assignedHours()->sole();
}

test('twenty seven-hour visits and twenty eight-hour shifts keep separate totals in the list and workbook', function () {
    $this->travelTo(now()->setDate(2026, 10, 1)->setTime(8, 0));
    $employee = reportEmployee();
    $client = Client::factory()->make(['country_id' => 'es', 'gender_id' => 1]);
    $client->saveQuietly();
    $service = Service::create(['name' => 'Support', 'icon_slug' => 'test', 'color' => 1, 'price' => 10, 'discount_partner' => 0]);
    $template = $client->assignedHoursTemplates()->create([
        'employee_id' => $employee->id, 'service_id' => $service->id, 'recurrency' => 1,
        'days_of_week' => ['1', '2', '3', '4', '5'], 'date_start' => '2026-10-01', 'date_end' => '2026-10-28',
        'time_start' => '09:00', 'time_end' => '16:00',
    ]);
    expect($template->assignedHours)->toHaveCount(20);
    foreach ($template->assignedHours as $visit) {
        $employee->timeRecords()->create([
            'assigned_hour_id' => $visit->id,
            'date_in' => $visit->date->toDateString(), 'time_in' => '09:00:30',
            'date_out' => $visit->date->toDateString(), 'time_out' => '17:00:10',
        ]);
    }

    $this->travelTo(now()->setDate(2026, 10, 31));
    $this->get(route('employee-time-records.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('data.data.0.programmed_hours', '140:00')
        ->where('data.data.0.registered_hours', '160:00')
        ->has('data.data.0.grouped_details', 1));
    Excel::fake();
    $this->get(route('employee-time-records.index', ['export' => 1]))->assertOk();
    Excel::assertDownloaded('time_records.xlsx', function ($export): bool {
        foreach ($export->sheets() as $sheet) {
            foreach ($sheet->collection() as $row) {
                expect($row['programmed_hours'])->toBe('140:00')
                    ->and($row['registered_hours'])->toBe('160:00');
            }
        }

        return true;
    });
});

test('the same overnight shift is split across every monthly view and exported exactly once for the full range', function () {
    $employee = reportEmployee();
    $visit = reportVisit($employee, '2026-10-31');
    $employee->timeRecords()->create([
        'assigned_hour_id' => $visit->id,
        'date_in' => '2026-10-31', 'time_in' => '22:00:00', 'date_out' => '2026-11-01', 'time_out' => '02:00:00',
    ]);
    $admin = auth()->user();
    foreach ([10 => ['31', '07:00'], 11 => ['30', '00:00']] as $month => [$last, $planned]) {
        $dates = ['filter_start' => "2026-{$month}-01", 'filter_end' => "2026-{$month}-{$last}"];
        foreach (['employee', 'client'] as $group) {
            $this->actingAs($admin)->get(route('employee-time-records.index', [...$dates, 'group_by' => $group]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('data.data.0.programmed_hours', $planned)
                ->where('data.data.0.registered_hours', '02:00')
                ->where('data.data.0.grouped_details.0.registered_hours', '02:00')
                ->where('data.data.0.grouped_details.0.programmed_hours', $planned));
        }
        $this->get(route('dashboard', ['hours_period' => 'month', 'hours_month' => $month, 'hours_year' => 2026]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('hours_stats.worked_minutes', 120));
        $this->get(route('employee-time-records.index', ['view' => 'calendar', 'employee_id' => $employee->id, 'filter_date' => $dates['filter_start']]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('calendar.records', 1)
            ->where('calendar.records.0.registered_hours', '120')
            ->where('calendar.records.0.date_in', '2026-10-31')
            ->where('calendar.records.0.date_out', '2026-11-01'));
        $this->actingAs($employee->user)->get(route('employee.hours-worked', ['filter_month' => $month]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('time_records.data.0.registered_hours', '120')
            ->where('client_summary.0.registered_minutes', 120));
    }

    Excel::fake();
    $this->actingAs($admin)->get(route('employee-time-records.index', [
        'export' => 1, 'filter_start' => '2026-10-01', 'filter_end' => '2026-11-30',
    ]))->assertOk();
    Excel::assertDownloaded('time_records.xlsx', function ($export): bool {
        foreach ($export->sheets() as $sheet) {
            expect($sheet->collection()->first()['registered_hours'])->toBe('04:00')
                ->and($sheet->collection()->first()['programmed_hours'])->toBe('07:00');
        }

        return true;
    });
});

test('corrected records follow their actual dates and stay in both breakdowns after soft deletion', function () {
    $employee = reportEmployee();
    $visit = reportVisit($employee, '2026-09-30');
    $employee->timeRecords()->create([
        'assigned_hour_id' => $visit->id, 'date_in' => '2026-10-01', 'time_in' => '10:00:00',
        'date_out' => '2026-10-01', 'time_out' => '12:00:00',
    ]);
    $visit->client->delete();
    $employee->delete();

    $this->get(route('employee-time-records.index', ['view' => 'calendar', 'employee_id' => $employee->id, 'filter_date' => '2026-10-01']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('calendar.selected_employee.can_edit', false)
        ->where('calendar.records.0.client_name', 'Client A')
        ->where('calendar.records.0.registered_hours', '120'));

    foreach (['employee', 'client'] as $group) {
        foreach (['09' => ['30', '07:00', '00:00'], '10' => ['31', '00:00', '02:00']] as $month => [$last, $planned, $actual]) {
            $this->get(route('employee-time-records.index', [
                'group_by' => $group, 'filter_start' => "2026-{$month}-01", 'filter_end' => "2026-{$month}-{$last}",
            ]))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('data.total', 1)
                ->where('data.data.0.programmed_hours', $planned)
                ->where('data.data.0.registered_hours', $actual)
                ->where('data.data.0.grouped_details.0.programmed_hours', $planned)
                ->where('data.data.0.grouped_details.0.registered_hours', $actual)
                ->where('data.data.0.grouped_details.0.'.($group === 'employee' ? 'client_name' : 'employee_name'), $group === 'employee' ? 'Client A' : 'Worker A'));
        }
        $this->get(route('employee-time-records.index', ['group_by' => $group]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.total', 0));
    }
});

test('minutes match the visible times, invalid durations and open clocks cannot change totals', function () {
    $employee = reportEmployee();
    foreach (['2026-11-02' => 'Client A', '2026-11-03' => 'Client B'] as $date => $name) {
        $visit = reportVisit($employee, $date, $name);
        $employee->timeRecords()->create([
            'assigned_hour_id' => $visit->id, 'date_in' => $date, 'time_in' => '09:00:00',
            'date_out' => $date, 'time_out' => '10:00:40',
        ]);
    }
    $employee->timeRecords()->create(['date_in' => '2026-11-04', 'time_in' => '11:00:00', 'date_out' => '2026-11-04', 'time_out' => '07:00:00']);
    $employee->timeRecords()->create(['date_in' => '2026-11-05', 'time_in' => '11:00:00']);
    $this->get(route('employee-time-records.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('data.data.0.programmed_hours', '14:00')
        ->where('data.data.0.registered_hours', '02:00')
        ->where('data.data.0.grouped_details.0.registered_hours', '01:00')
        ->where('data.data.0.grouped_details.1.registered_hours', '01:00')
        ->where('data.data.0.grouped_details.2.registered_hours', '00:00'));
    $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('hours_stats.worked_minutes', 120));
});

test('administrative entries ending at midnight stay in the previous month only', function () {
    $employee = reportEmployee();
    $employee->update(['time_record_mode' => Employee::TIME_RECORD_FREE]);
    $employee->timeRecords()->create([
        'date_in' => '2026-10-31', 'time_in' => '23:30:25', 'date_out' => '2026-11-01', 'time_out' => '00:00:00',
    ]);
    $this->get(route('employee-time-records.index', ['group_by' => 'client']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.total', 0));
    $this->get(route('employee-time-records.index', ['group_by' => 'client', 'filter_start' => '2026-10-31', 'filter_end' => '2026-10-31']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.data.0.registered_hours', '00:30'));
    $this->actingAs($employee->user)->get(route('employee.hours-worked'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('time_records.total', 0));
});

test('the employee dashboard still shows an open shift from yesterday without counting any minutes', function () {
    $employee = reportEmployee();
    $employee->update(['time_record_mode' => Employee::TIME_RECORD_FREE]);
    $employee->timeRecords()->create(['date_in' => '2026-11-04', 'time_in' => '23:15:00']);
    $this->actingAs($employee->user)->get(route('dashboard'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('clock_today_minutes', 0)
        ->has('clock_records', 1)
        ->where('clock_records.0.registered_hours', '0'));
});

test('the list and export reject an invalid range', function (array $filters, string $field) {
    $this->get(route('employee-time-records.index', $filters))->assertSessionHasErrors($field);
})->with([
    [['filter_start' => '2026-11-15', 'filter_end' => '2026-11-14'], 'filter_end'],
    [['filter_start' => '2026-11-15', 'filter_end' => '2026-11-14', 'export' => 1], 'filter_end'],
    [['filter_end' => '2026-10-31'], 'filter_end'],
    [['filter_start' => '2026-11-31'], 'filter_start'],
]);
