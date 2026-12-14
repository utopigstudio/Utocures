<?php

use App\Http\Middleware\SetupCheck;
use App\Models\AssignedHour;
use App\Models\AvailableHour;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Service;
use App\Models\User;
use App\Models\UserRole;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutMiddleware(SetupCheck::class);
    $this->travelTo(now()->setDate(2026, 11, 2)->setTime(8, 0));
    $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
});

function schedulingWorker(Service $service, string $email = 'employee@test.es'): Employee
{
    $user = User::factory()->create(['email' => $email, 'role' => UserRole::EMPLOYEE]);
    $worker = Employee::factory()->make(['user_id' => $user->id, 'country_id' => 'es', 'gender_id' => 1]);
    $worker->saveQuietly();
    $worker->services()->attach($service);
    AvailableHour::factory()->for($worker, 'hourable')->create(['day_of_week' => 1]);

    return $worker;
}

/** @return array{Client, Employee, Service, array<string,mixed>} */
function schedulingAssignment(): array
{
    $service = Service::factory()->make();
    $service->saveQuietly();
    $client = Client::factory()->make(['gender_id' => 1, 'country_id' => 'es']);
    $client->saveQuietly();
    $client->services()->attach($service);
    $employee = schedulingWorker($service);

    return [$client, $employee, $service, [
        'service_id' => $service->id, 'employee_id' => $employee->id, 'recurrency' => 1,
        'days_of_week' => ['1'], 'date_start' => '2026-11-02', 'date_end' => null,
        'time_start' => '10:00', 'time_end' => '12:00',
    ]];
}

test('reassigning a visit releases the original worker and protects the replacement when splitting a series', function () {
    [$client, $worker, $service, $data] = schedulingAssignment();
    $substitute = schedulingWorker($service, 'substitute@test.es');
    $template = $client->assignedHoursTemplates()->create([...$data, 'recurrence_anchor_date' => $data['date_start']]);
    $this->travelTo(now()->setDate(2026, 11, 9));
    $visit = $template->assignedHours()->where('date', '2026-11-16')->sole();
    $slot = ['date' => '2026-11-16', 'time_start' => '10:00', 'time_end' => '12:00'];
    $this->put(route('employees.assigned-hour-events.update', [$worker, $visit]), [...$slot, 'employee_id' => $substitute->id])
        ->assertSessionHasNoErrors();

    $oneOff = [...$slot, 'service_id' => $service->id, 'recurrency' => 0];
    $this->getJson(route('api.employees.index', $oneOff))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $worker->id)
        ->assertJsonPath('unavailable.0.id', $substitute->id);
    $this->post(route('clients.assigned-hours-templates.store', $client), [...$oneOff, 'employee_id' => $substitute->id])
        ->assertSessionHasErrors('time_start');
    $this->post(route('clients.assigned-hours-templates.store', $client), [...$oneOff, 'employee_id' => $worker->id])
        ->assertSessionHasNoErrors();

    $this->put(route('clients.assigned-hours-templates.update', [$client, $template]),
        [...$data, 'time_start' => '09:00', 'time_end' => '11:00'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('assigned_hours', ['id' => $visit->id, 'employee_id' => $substitute->id, 'time_start' => '10:00']);
    expect(AssignedHour::where('date', '2026-11-16')->count())->toBe(2);
    $this->assertDatabaseHas('assigned_hours', ['date' => '2026-11-23', 'employee_id' => $worker->id, 'time_start' => '09:00']);
});

test('moving and cancelling visits releases the slot without recreating either visit on regeneration', function () {
    [$client, $employee, $service, $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create($data);
    $visit = $template->assignedHours()->where('date', '2026-11-09')->sole();
    $other = $template->assignedHours()->where('date', '2026-11-16')->sole();
    $this->put(route('employees.assigned-hour-events.update', [$employee, $visit]), [
        'employee_id' => $employee->id, 'date' => '2026-11-23', 'time_start' => '15:00', 'time_end' => '17:00',
    ])->assertSessionHasNoErrors();
    $this->delete(route('employees.assigned-hour-events.destroy', [$employee, $other]))->assertSessionHasNoErrors();

    foreach (['2026-11-09', '2026-11-16'] as $date) {
        $this->getJson(route('api.employees.index', [
            'service_id' => $service->id, 'recurrency' => 0, 'date' => $date, 'time_start' => '10:00', 'time_end' => '11:00',
        ]))->assertOk()->assertJsonPath('data.0.id', $employee->id);
    }
    $this->put(route('clients.assigned-hours-templates.update', [$client, $template]), [...$data, 'time_start' => '09:00'])
        ->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('assigned_hours', ['date' => '2026-11-09']);
    $this->assertDatabaseMissing('assigned_hours', ['date' => '2026-11-16']);
    $this->assertDatabaseHas('assigned_hours', ['id' => $visit->id, 'date' => '2026-11-23', 'time_start' => '15:00']);
    $this->assertDatabaseHas('assigned_hours', ['date' => '2026-11-23', 'time_start' => '09:00']);
});

test('a visit cannot be moved onto its own ungenerated recurrence', function () {
    [$client, $employee, $service, $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create($data);
    $visit = $template->assignedHours()->where('date', '2026-11-09')->sole();
    $slot = ['date' => '2027-03-01', 'time_start' => '11:00', 'time_end' => '12:00'];
    $this->getJson(route('api.employees.index', [
        ...$slot, 'event_id' => $template->id, 'assigned_hour_id' => $visit->id, 'service_id' => $service->id, 'recurrency' => 0,
    ]))->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('unavailable.0.conflicts.0.date', $slot['date']);
    $this->put(route('employees.assigned-hour-events.update', [$employee, $visit]), [...$slot, 'employee_id' => $employee->id])
        ->assertSessionHasErrors('time_start');
    $this->assertDatabaseHas('assigned_hours', ['id' => $visit->id, 'date' => '2026-11-09']);
});

test('both selection and saving reject a weekly range without an occurrence', function () {
    [$client, , , $data] = schedulingAssignment();
    $data['date_start'] = '2026-11-03';
    $data['date_end'] = '2026-11-06';
    $this->getJson(route('api.employees.index', $data))->assertUnprocessable()->assertJsonValidationErrors('date_end');
    $this->post(route('clients.assigned-hours-templates.store', $client), $data)->assertSessionHasErrors('date_end');
    $this->assertDatabaseCount('assigned_hours_templates', 0);
});

test('the generator keeps existing visits and only extends the schedule of eligible staff once', function (string $reason) {
    [$client, $employee, , $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create($data);
    if ($reason === 'inactive') {
        $employee->user->update(['is_active' => false]);
    } else {
        $employee->update(['time_record_mode' => 'free']);
    }

    $this->travelTo(now()->setDate(2026, 11, 16));
    $this->artisan('assigned-hours:generate')->assertSuccessful();
    $this->assertDatabaseHas('assigned_hours', ['assigned_hours_template_id' => $template->id, 'date' => '2026-11-23']);
    $this->assertDatabaseMissing('assigned_hours', ['date' => '2027-02-01']);

    $employee->user->update(['is_active' => true]);
    $employee->update(['time_record_mode' => 'work']);
    $this->artisan('assigned-hours:generate')->assertSuccessful();
    $this->artisan('assigned-hours:generate')->assertSuccessful();
    expect($template->assignedHours()->where('date', '2027-02-01')->count())->toBe(1);
})->with(['inactive', 'free']);

test('the first series edit preserves pre-existing exceptions and a visit saved unchanged follows the new hours', function () {
    [$client, $employee, , $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create($data);
    $template->assignedHours()->where('date', '2026-11-09')->delete();
    $template->assignedHours()->where('date', '2026-11-16')->update(['time_start' => '15:00', 'time_end' => '17:00']);
    $regular = $template->assignedHours()->where('date', '2026-11-23')->sole();
    $this->put(route('employees.assigned-hour-events.update', [$employee, $regular]), [
        'employee_id' => $employee->id, 'date' => '2026-11-23', 'time_start' => '10:00', 'time_end' => '12:00',
    ])->assertSessionHasNoErrors();
    $this->put(route('clients.assigned-hours-templates.update', [$client, $template]), [...$data, 'time_start' => '09:00'])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('assigned_hours', ['date' => '2026-11-09']);
    expect(AssignedHour::where('date', '2026-11-16')->sole()->time_start->format('H:i'))->toBe('15:00')
        ->and(AssignedHour::where('date', '2026-11-23')->sole()->time_start->format('H:i'))->toBe('09:00');
});

test('clearing a future start makes the first eligible day available immediately', function () {
    [$client, , , $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create([...$data, 'date_start' => '2027-02-01', 'recurrence_anchor_date' => '2027-02-01']);
    $this->put(route('clients.assigned-hours-templates.update', [$client, $template]), [...$data, 'date_start' => null])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('assigned_hours', ['date' => '2026-11-02', 'assigned_hours_template_id' => $template->id]);
});

test('beyond the generated visits the selector and saving agree on alternating fortnights', function () {
    [$client, , , $data] = schedulingAssignment();
    $store = route('clients.assigned-hours-templates.store', $client);
    $first = [...$data, 'recurrency' => 2, 'date_start' => '2027-03-01'];
    $this->post($store, $first)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('assigned_hours', 0);

    $overlap = [...$first, 'date_start' => '2027-03-15'];
    $this->getJson(route('api.employees.index', $overlap))->assertOk()
        ->assertJsonCount(0, 'data')->assertJsonPath('unavailable.0.conflicts.0.date', '2027-03-15');
    $this->post($store, $overlap)->assertSessionHasErrors('time_start');

    $alternate = [...$first, 'date_start' => '2027-03-08'];
    $this->getJson(route('api.employees.index', $alternate))->assertOk()->assertJsonCount(1, 'data');
    $this->post($store, $alternate)->assertSessionHasNoErrors();
    $this->travelTo(now()->setDate(2027, 3, 1));
    $this->artisan('assigned-hours:generate')->assertSuccessful();
    $visits = AssignedHour::orderBy('date')->limit(3)->get();
    expect($visits->map(fn (AssignedHour $visit) => $visit->date->toDateString())->all())
        ->toBe(['2027-03-01', '2027-03-08', '2027-03-15'])
        ->and($visits[0]->assigned_hours_template_id)->toBe($visits[2]->assigned_hours_template_id)
        ->and($visits[1]->assigned_hours_template_id)->not->toBe($visits[0]->assigned_hours_template_id);
});

test('a single absence blocks one-off assignments and daily edits, while a recurring assignment remains possible', function () {
    [$client, $employee, $service, $data] = schedulingAssignment();
    $employee->statusPeriods()->create(['type' => 'vacation', 'start_at' => '2026-11-09 11:00', 'end_at' => '2026-11-09 15:00']);
    $url = route('clients.assigned-hours-templates.store', $client);
    $single = ['employee_id' => $employee->id, 'service_id' => $service->id, 'recurrency' => 0, 'date' => '2026-11-09', 'time_start' => '12:00', 'time_end' => '13:00'];
    $this->post($url, $single)->assertSessionHasErrors('employee_id');
    $this->post($url, $data)->assertSessionHasNoErrors();
    $visit = AssignedHour::where('date', '2026-11-09')->sole();
    $this->put(route('employees.assigned-hour-events.update', [$employee, $visit]), $single)->assertSessionHasErrors('employee_id');
    $this->post($url, [...$single, 'time_start' => '15:00', 'time_end' => '16:00'])->assertSessionHasNoErrors();
});

test('administrative staff cannot be selected or assigned to a service', function () {
    [$client, $employee, , $data] = schedulingAssignment();
    $employee->update(['time_record_mode' => 'free']);
    $this->getJson(route('api.employees.index', $data))->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'unavailable');
    $this->post(route('clients.assigned-hours-templates.store', $client), $data)->assertSessionHasErrors('employee_id');
    $this->assertDatabaseCount('assigned_hours', 0);
});

test('client calendar keeps inactive and future schedules editable and respects the original fortnight', function () {
    [$client, $employee, $service, $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create([...$data, 'recurrency' => 2, 'date_start' => '2026-11-09', 'recurrence_anchor_date' => '2026-11-02']);
    $this->travelTo(now()->setDate(2026, 11, 9));
    $employee->statusPeriods()->create(['type' => 'absence', 'start_at' => '2026-11-16 10:00', 'end_at' => '2026-11-16 12:00']);
    $this->getJson(route('api.employees.index', [
        ...$data, 'event_id' => $template->id, 'date_start' => '2026-11-09', 'recurrency' => 2,
    ]))->assertOk()->assertJsonPath('data.0.blocking_status_period.type', 'absence');
    $employee->user->update(['is_active' => false]);
    $this->get(route('clients.show', $client))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('assigned_hours_templates.0.current_week_dates', [])
        ->where('assigned_hours_templates.0.employee.user.is_active', false));
    $this->travelTo(now()->setDate(2026, 11, 16));
    $this->get(route('clients.show', $client))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('assigned_hours_templates.0.current_week_dates', ['2026-11-16']));
});

test('deleting a client stops generation and retains historical visits and their client details', function () {
    [$client, $employee, $service, $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create($data);
    $past = $template->assignedHours()->where('date', '2026-11-02')->sole();
    $this->travelTo(now()->setDate(2026, 11, 9));
    $this->delete(route('services.destroy', $service))->assertSessionHasErrors('service');
    $this->delete(route('clients.destroy', $client))->assertSessionHasNoErrors();
    $this->travelTo(now()->setDate(2027, 1, 25));
    $this->artisan('assigned-hours:generate')->assertExitCode(0);
    $this->assertDatabaseCount('assigned_hours', 1);
    $this->actingAs($employee->user)->get(route('employee.work.show', $past))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('work.client.id', $client->id));
});

test('ending a series preserves manual visits as independently editable appointments', function (bool $convert) {
    [$client, $employee, $service, $data] = schedulingAssignment();
    $template = $client->assignedHoursTemplates()->create([...$data, 'date_start' => '2026-11-09']);
    $visit = $template->assignedHours()->where('date', '2026-11-16')->sole();
    $single = [
        'employee_id' => $employee->id, 'service_id' => $service->id, 'recurrency' => 0,
        'date' => '2026-11-16', 'time_start' => '14:00', 'time_end' => '16:00',
    ];
    $url = route('employees.assigned-hour-events.update', [$employee, $visit]);
    $this->put($url, $single)->assertSessionHasNoErrors();
    if ($convert) {
        $this->put(route('clients.assigned-hours-templates.update', [$client, $template]),
            [...$single, 'date' => '2026-11-23'])->assertSessionHasNoErrors();
    } else {
        $this->delete(route('clients.assigned-hours-templates.destroy', [$client, $template]))->assertSessionHasNoErrors();
    }

    $this->put($url, [...$single, 'time_start' => '15:00'])->assertSessionHasNoErrors();
    $visit->refresh();
    expect($visit->assigned_hours_template_id)->not->toBe($template->id)
        ->and($visit->assignedHourTemplate->time_start->format('H:i'))->toBe('15:00');
    $this->assertDatabaseCount('assigned_hours', $convert ? 2 : 1);
    if ($convert) {
        $this->assertDatabaseHas('assigned_hours_templates', ['id' => $template->id, 'date' => '2026-11-23', 'time_start' => '14:00']);
    }
})->with(['conversion' => true, 'removal' => false]);

test('adjacent availability intervals cannot be combined for one visit', function () {
    [$client, $employee, , $data] = schedulingAssignment();
    $employee->availableHours()->update(['time_start' => '09:00', 'time_end' => '12:00']);
    AvailableHour::factory()->for($employee, 'hourable')->create(['day_of_week' => 1, 'time_start' => '12:00', 'time_end' => '15:00']);
    $data['time_start'] = '11:00';
    $data['time_end'] = '13:00';
    $this->getJson(route('api.employees.index', $data))->assertOk()->assertJsonPath('unavailable.0.outside_availability', true);
    $this->post(route('clients.assigned-hours-templates.store', $client), $data)->assertSessionHasErrors('employee_id');
    $this->assertDatabaseCount('assigned_hours', 0);
});

test('a future single visit does not appear on the current week and moving it updates its template', function () {
    [$client, $employee, $service] = schedulingAssignment();
    $single = [
        'employee_id' => $employee->id, 'service_id' => $service->id, 'recurrency' => 0,
        'date' => '2026-11-16', 'time_start' => '14:00', 'time_end' => '16:00',
    ];
    $this->post(route('clients.assigned-hours-templates.store', $client), $single)->assertSessionHasNoErrors();
    $this->get(route('clients.show', $client))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('assigned_hours_templates.0.current_week_dates', []));
    $visit = AssignedHour::sole();
    $this->put(route('employees.assigned-hour-events.update', [$employee, $visit]), [...$single, 'date' => '2026-11-02'])
        ->assertSessionHasNoErrors();
    $this->get(route('clients.show', $client))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('assigned_hours_templates.0.current_week_dates', ['2026-11-02']));
    $this->delete(route('employees.assigned-hour-events.destroy', [$employee, $visit]))->assertSessionHasNoErrors();
    $this->assertDatabaseCount('assigned_hours_templates', 0);
});
