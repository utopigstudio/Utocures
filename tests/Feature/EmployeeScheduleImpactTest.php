<?php

use App\Http\Middleware\SetupCheck;
use App\Models\AssignedHoursTemplate;
use App\Models\AvailableHour;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Service;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->withoutMiddleware(SetupCheck::class);
    $this->travelTo(now()->setDate(2026, 11, 2)->setTime(9, 0));
});

/** @return array{Employee, AvailableHour, AssignedHoursTemplate} */
function employeeScheduleImpactFixture(string $start = '2026-11-02', ?string $end = '2026-11-09'): array
{
    $user = User::factory()->create(['email' => 'employee@test.es', 'role' => UserRole::EMPLOYEE]);
    $employee = Employee::factory()->make(['user_id' => $user->id, 'gender_id' => 1, 'country_id' => 'es', 'time_record_mode' => 'work']);
    $employee->saveQuietly();
    $client = Client::factory()->make(['gender_id' => 1, 'country_id' => 'es']);
    $client->saveQuietly();
    $service = Service::factory()->make();
    $service->saveQuietly();
    $employee->services()->attach($service);
    $client->services()->attach($service);
    $hour = AvailableHour::factory()->for($employee, 'hourable')->create(['day_of_week' => 1]);
    $series = AssignedHoursTemplate::factory()->create([
        'employee_id' => $employee->id, 'client_id' => $client->id, 'service_id' => $service->id,
        'recurrency' => 1, 'days_of_week' => ['1'], 'date' => null, 'date_start' => $start,
        'recurrence_anchor_date' => $start, 'date_end' => $end, 'time_start' => '10:00', 'time_end' => '12:00',
    ]);
    test()->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));

    return [$employee, $hour, $series];
}

/** @return array<string, mixed> */
function scheduleImpactProfile(Employee $employee): array
{
    return [
        'name' => $employee->user->name, 'email' => $employee->user->email,
        'nif' => $employee->nif, 'gender_id' => '1', 'annual_vacation_days' => 30,
        'phone' => '600000000', 'address' => 'Test', 'city' => 'Test', 'zip_code' => '08001',
        'country_id' => 'es', 'is_active' => true, 'time_record_mode' => 'work',
        'services' => $employee->services->modelKeys(),
    ];
}

test('requires confirmation of employee changes and preserves the actual visits', function (array $changes) {
    [$employee, , $series] = employeeScheduleImpactFixture();
    $visits = $series->assignedHours()->orderBy('id')->pluck('id')->all();
    $payload = array_replace(scheduleImpactProfile($employee), $changes);
    $url = route('employees.update', $employee);

    $this->put($url, $payload)->assertSessionHasErrors([
        'schedule_warning' => 'Este cambio afecta a 2 visitas futuras de un cliente.', 'schedule_token',
    ]);
    $this->assertDatabaseHas('users', ['id' => $employee->user_id, 'is_active' => true]);
    $this->assertDatabaseHas('employees', ['id' => $employee->id, 'time_record_mode' => 'work']);
    expect($employee->services()->count())->toBe(1);

    $this->put($url, [...$payload, 'schedule_confirmation' => session('errors')->first('schedule_token')])
        ->assertRedirectToRoute('employees.index')->assertSessionHasNoErrors();

    $this->assertDatabaseHas('users', ['id' => $employee->user_id, 'is_active' => $payload['is_active']]);
    $this->assertDatabaseHas('employees', ['id' => $employee->id, 'time_record_mode' => $payload['time_record_mode']]);
    expect($employee->services()->count())->toBe(count($payload['services']));
    expect($series->assignedHours()->orderBy('id')->pluck('id')->all())->toBe($visits);
})->with([
    'deactivation' => [['is_active' => false]],
    'service removal' => [['services' => []]],
    'free mode' => [['time_record_mode' => 'free']],
]);

test('rejects inverted and empty availability periods', function (string $end) {
    [$employee, $hour] = employeeScheduleImpactFixture();
    $data = ['day_of_week' => 1, 'time_start' => '15:00', 'time_end' => $end];

    $this->post(route('employees.assigned-hours.store', $employee), $data)
        ->assertSessionHasErrors(['time_end' => __('employees.invalid_available_hours')]);
    $this->put(route('employees.assigned-hours.update', [$employee, $hour]), $data)
        ->assertSessionHasErrors(['time_end' => __('employees.invalid_available_hours')]);

    $this->assertDatabaseCount('available_hours', 1);
    expect($hour->fresh()->time_start->format('H:i'))->toBe('08:00');
})->with(['09:00', '15:00']);

test('warns only about visits losing coverage by an individual availability period and rechecks on confirmation', function () {
    [$employee, $hour, $series] = employeeScheduleImpactFixture();
    AvailableHour::factory()->for($employee, 'hourable')->create(['day_of_week' => 1, 'time_start' => '11:00']);
    $url = route('employees.assigned-hours.update', [$employee, $hour]);
    $data = ['day_of_week' => 1, 'time_start' => '08:00', 'time_end' => '11:00'];

    $this->put($url, $data)->assertSessionHasErrors(['schedule_warning' => 'Este cambio afecta a 2 visitas futuras de un cliente.']);
    $token = session('errors')->first('schedule_token');
    $series->assignedHours()->whereDate('date', '2026-11-09')->update(['time_start' => '11:00']);
    $this->put($url, [...$data, 'schedule_confirmation' => $token])
        ->assertSessionHasErrors(['schedule_warning' => 'Este cambio afecta a una visita futura de un cliente.']);
    expect($hour->fresh()->time_end->format('H:i'))->toBe('18:00');

    $this->put($url, [...$data, 'schedule_confirmation' => session('errors')->first('schedule_token')])->assertSessionHasNoErrors();
    expect($hour->fresh()->time_end->format('H:i'))->toBe('11:00');
    $this->assertDatabaseCount('assigned_hours', 2);
});

test('allows removing availability when another period covers the whole visit', function () {
    [$employee, $hour] = employeeScheduleImpactFixture();
    AvailableHour::factory()->for($employee, 'hourable')->create(['day_of_week' => 1, 'time_start' => '10:00', 'time_end' => '12:00']);

    $this->delete(route('employees.assigned-hours.destroy', [$employee, $hour]))->assertSessionHasNoErrors();

    $this->assertModelMissing($hour);
});

test('confirms removal of availability even for a series outside the generation horizon', function () {
    [$employee, $hour, $series] = employeeScheduleImpactFixture('2027-03-01', null);
    $url = route('employees.assigned-hours.destroy', [$employee, $hour]);

    $this->delete($url)->assertSessionHasErrors([
        'schedule_warning' => 'Hay una programación de un cliente con visitas pendientes de generar.',
    ]);
    $this->assertModelExists($hour);
    $this->delete($url, ['schedule_confirmation' => session('errors')->first('schedule_token')])->assertSessionHasNoErrors();

    $this->assertModelMissing($hour);
    $this->assertModelExists($series);
    $this->assertDatabaseCount('assigned_hours', 0);
});

test('prevents deleting an employee with pending work', function (string $start, ?string $end) {
    [$employee] = employeeScheduleImpactFixture($start, $end);

    $this->delete(route('employees.destroy', $employee))->assertSessionHasErrors(['employee' => __('employees.delete_pending_work')]);

    $this->assertNotSoftDeleted($employee);
    $this->assertDatabaseHas('users', ['id' => $employee->user_id, 'is_active' => true]);
})->with([
    'generated visits' => ['2026-11-02', '2026-11-09'],
    'pending series' => ['2027-03-01', null],
]);

test('past visits do not block deleting an employee and remain in the history', function () {
    [$employee] = employeeScheduleImpactFixture();
    $this->travelTo(now()->setDate(2026, 11, 9)->setTime(13, 0));

    $this->delete(route('employees.destroy', $employee))->assertSessionHasNoErrors();

    $this->assertSoftDeleted($employee);
    $this->assertDatabaseCount('assigned_hours', 2);
});

test('a removed client does not leave a pending recurrence that blocks deleting the employee', function () {
    [$employee, , $series] = employeeScheduleImpactFixture('2027-03-01', null);
    $series->client->delete();

    $this->delete(route('employees.destroy', $employee))->assertSessionHasNoErrors();

    $this->assertSoftDeleted($employee);
});

test('a cancelled occurrence is not counted as pending if it was the last planned date', function () {
    [$employee, $hour, $series] = employeeScheduleImpactFixture('2027-03-01', '2027-03-02');
    $series->forceFill(['occurrence_exceptions' => ['dates' => ['2027-03-01'], 'hour_ids' => []]])->saveQuietly();

    $this->delete(route('employees.assigned-hours.destroy', [$employee, $hour]))->assertSessionHasNoErrors();

    $this->assertModelMissing($hour);
});

test('requires confirmation before removing a service on the client and keeps the visits', function () {
    [, , $series] = employeeScheduleImpactFixture();
    $client = $series->client;
    $payload = [
        ...$client->only(['name', 'cif_nif', 'email', 'address', 'city', 'zip_code', 'country_id', 'tax_included', 'is_partner', 'automatic_invoice']),
        'gender_id' => '1', 'phone' => '600000000', 'services' => [],
    ];
    $url = route('clients.update', $client);

    $this->put($url, $payload)->assertSessionHasErrors([
        'schedule_warning' => 'Este cambio afecta a 2 visitas futuras de un cliente.', 'schedule_token',
    ]);
    expect($client->services()->count())->toBe(1);

    $this->put($url, [...$payload, 'schedule_confirmation' => session('errors')->first('schedule_token')])
        ->assertRedirectToRoute('clients.index')->assertSessionHasNoErrors();

    expect($client->services()->count())->toBe(0);
    $this->assertModelExists($series);
    $this->assertDatabaseCount('assigned_hours', 2);
});

test('protects an open clock after the last scheduled visit when deactivating or deleting an employee', function () {
    [$employee, , $series] = employeeScheduleImpactFixture('2026-11-02', '2026-11-02');
    $record = $series->assignedHours()->sole()->timeRecords()->create([
        'employee_id' => $employee->id, 'date_in' => '2026-11-02', 'time_in' => '10:00',
    ]);
    $this->travelTo(now()->setTime(13, 0));

    $this->put(route('employees.update', $employee), [...scheduleImpactProfile($employee), 'is_active' => false])
        ->assertSessionHasErrors(['is_active' => __('employees.close_record_before_deactivation')]);
    $this->delete(route('employees.destroy', $employee))
        ->assertSessionHasErrors(['employee' => __('employees.close_record_before_deactivation')]);

    $this->assertNotSoftDeleted($employee);
    $this->assertDatabaseHas('users', ['id' => $employee->user_id, 'is_active' => true]);
    $this->assertDatabaseHas('employee_time_records', ['id' => $record->id, 'time_out' => null]);
});
