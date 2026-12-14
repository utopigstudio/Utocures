<?php

namespace App\Services;

use App\Models\AssignedHour;
use App\Models\AssignedHoursTemplate;
use App\Models\Client;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignedHourService
{
    public function __construct(
        private readonly AssignedHoursSchedulingService $schedulingService,
        private readonly TemplateExceptions $exceptions,
    ) {}

    public function update(AssignedHour $assignedHour, array $data): AssignedHour
    {
        return DB::transaction(function () use ($assignedHour, $data): AssignedHour {
            [$client, $template, $hour] = $this->lockVisit($assignedHour, $data['employee_id']);
            if ($hour->employee_id === $data['employee_id'] && $hour->date->toDateString() === $data['date']
                && $hour->time_start->format('H:i') === $data['time_start'] && $hour->time_end->format('H:i') === $data['time_end']) {
                return $hour;
            }

            $this->schedulingService->ensureTemplateCanBeAssigned(
                $client,
                [...$data, 'recurrency' => 0, 'service_id' => $hour->service_id],
                $template, $hour,
            );

            if ((int) $template->recurrency === 0) {
                $template->fill($data)->saveQuietly();
            } else {
                $this->exceptions->record($template, $hour, deleted: false);
            }
            $hour->update($data);

            return $hour->refresh();
        });
    }

    public function delete(AssignedHour $assignedHour): void
    {
        DB::transaction(function () use ($assignedHour): void {
            [, $template, $hour] = $this->lockVisit($assignedHour);
            if ((int) $template->recurrency > 0) {
                $this->exceptions->record($template, $hour, deleted: true);
            }
            $hour->delete();
            if ((int) $template->recurrency === 0 && ! $template->assignedHours()->exists()) {
                $template->delete();
            }
        });
    }

    /** @return array{Client, AssignedHoursTemplate, AssignedHour} */
    private function lockVisit(AssignedHour $visit, ?string $newEmployeeId = null): array
    {
        $client = Client::whereKey($visit->client_id)->lockForUpdate()->firstOrFail();
        $template = AssignedHoursTemplate::withoutGlobalScopes()->lockForUpdate()->findOrFail($visit->assigned_hours_template_id);
        Employee::whereKey(array_filter([$visit->employee_id, $newEmployeeId]))->orderBy('id')->lockForUpdate()->get();
        $hour = $template->assignedHours()->where('employee_id', $visit->employee_id)->lockForUpdate()->findOrFail($visit->id);

        if ($hour->timeRecords()->exists()) {
            throw ValidationException::withMessages([
                'date' => __('employees.assigned_hour_locked'),
            ]);
        }

        return [$client, $template, $hour];
    }
}
