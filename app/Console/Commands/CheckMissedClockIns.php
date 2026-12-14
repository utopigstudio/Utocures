<?php

namespace App\Console\Commands;

use App\Models\AdminNotification;
use App\Models\AssignedHour;
use App\Models\Employee;
use App\Models\EmployeeStatusPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class CheckMissedClockIns extends Command
{
    public const GRACE_MINUTES = 10;

    protected $signature = 'notifications:check-missed-clock-ins';

    protected $description = 'Create admin notifications when an employee has not clocked in for a scheduled shift.';

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subMinutes(self::GRACE_MINUTES);
        $previousHour = $cutoff->startOfDay()->subHour();
        $created = 0;

        AssignedHour::query()
            ->where(function (Builder $query) use ($cutoff, $previousHour): void {
                $query->where('date', $cutoff->toDateString())
                    ->whereTime('time_start', '<=', $cutoff->format('H:i:s'));

                if ($cutoff->hour === 0) {
                    $query->orWhere(fn (Builder $late) => $late->where('date', $previousHour->toDateString())
                        ->whereTime('time_start', '>=', $previousHour->format('H:i:s')));
                }
            })
            ->whereDoesntHave('timeRecords')
            ->whereHas('client', fn (Builder $query) => $query->withoutTrashed())
            ->whereHas('service')
            ->whereHas('employee', fn (Builder $query) => $query->withoutTrashed()
                ->where('time_record_mode', Employee::TIME_RECORD_WORK)
                ->whereHas('user', fn (Builder $users) => $users->where('is_active', true)))
            ->with([
                'client:id,name',
                'service:id,name',
                'employee.user:id,name,is_active',
                'employee.statusPeriods' => fn ($query) => $query
                    ->where('start_at', '<=', $cutoff)
                    ->where('end_at', '>', $previousHour),
            ])
            ->chunkById(200, function (Collection $assignedHours) use (&$created): void {
                foreach ($assignedHours as $assignedHour) {
                    $scheduledStart = CarbonImmutable::parse(
                        $assignedHour->date->toDateString().' '.$assignedHour->time_start->format('H:i:s')
                    );

                    $employeeIsExcused = $assignedHour->employee->statusPeriods->contains(
                        fn (EmployeeStatusPeriod $period) => $period->start_at->lessThanOrEqualTo($scheduledStart)
                            && $period->end_at->greaterThan($scheduledStart)
                    );

                    if ($employeeIsExcused) {
                        continue;
                    }

                    $notification = AdminNotification::query()
                        ->where('data->employee_id', $assignedHour->employee_id)
                        ->where('data->scheduled_start', $scheduledStart->toIso8601String())
                        ->firstOrCreate(
                            [
                                'type' => 'employee_missed_clock_in',
                                'notifiable_type' => $assignedHour->getMorphClass(),
                                'notifiable_id' => $assignedHour->id,
                            ],
                            [
                                'title' => __('notifications.employee_missed_clock_in_title'),
                                'message' => __('notifications.employee_missed_clock_in_message', [
                                    'employee' => $assignedHour->employee->user->name,
                                    'time' => $scheduledStart->format('H:i'),
                                    'date' => $scheduledStart->format('d/m/Y'),
                                    'client' => $assignedHour->client->name,
                                ]),
                                'action_url' => route('employee-time-records.index', [
                                    'view' => 'calendar',
                                    'employee_id' => $assignedHour->employee_id,
                                    'filter_date' => $scheduledStart->toDateString(),
                                ]),
                                'data' => [
                                    'assigned_hour_id' => $assignedHour->id,
                                    'employee_id' => $assignedHour->employee_id,
                                    'employee_name' => $assignedHour->employee->user->name,
                                    'client_id' => $assignedHour->client_id,
                                    'client_name' => $assignedHour->client->name,
                                    'service_name' => $assignedHour->service->name,
                                    'scheduled_start' => $scheduledStart->toIso8601String(),
                                ],
                            ]
                        );

                    if ($notification->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });

        $this->info("Missed clock-in notifications created: {$created}");

        return self::SUCCESS;
    }
}
