<?php

namespace App\Services;

use App\Models\AssignedHour;
use App\Models\AssignedHoursTemplate;
use App\Models\Client;
use App\Models\Employee;
use App\Models\EmployeeStatusPeriod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AssignedHoursSchedulingService
{
    public function __construct(
        private readonly RecurrenceCalculator $recurrenceCalculator,
        private readonly TemplateExceptions $exceptions,
    ) {}

    public function normalizeTemplateData(array $data, ?AssignedHoursTemplate $existing = null): array
    {
        $recurrency = (int) $data['recurrency'];
        $data['recurrency'] = $recurrency;

        if ($existing && (int) $existing->recurrency > 0) {
            $data['occurrence_exceptions'] = $this->exceptions->forTemplate($existing);
        }

        if ($recurrency === 0) {
            $data['days_of_week'] = null;
            $data['date_start'] = null;
            $data['recurrence_anchor_date'] = null;
            $data['date_end'] = null;

            return $data;
        }

        $dateStart = $data['date_start'] ?? null;
        $existingDateStart = $existing?->date_start?->toDateString();
        $preserveAnchor = $existing
            && (int) $existing->recurrency === $recurrency
            && ($dateStart === $existingDateStart || (! $dateStart && $existingDateStart <= today()->toDateString()));

        $data['date'] = null;
        $normalizedDays = collect($data['days_of_week'] ?? [])
            ->map(fn ($day) => (string) (int) $day)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $existingDays = $existing
            ? collect($existing->days_of_week ?? [])->map(fn ($day) => (string) (int) $day)->sort()->values()->all()
            : null;
        $data['days_of_week'] = $existing && $existingDays === $normalizedDays
            ? $existing->days_of_week
            : $normalizedDays;
        $data['date_start'] = $dateStart ?: today()->toDateString();
        $data['recurrence_anchor_date'] = $preserveAnchor
            ? $existing->recurrenceAnchorDate()->toDateString()
            : $data['date_start'];

        return $data;
    }

    public function ensureTemplateCanBeAssigned(
        Client $client,
        array $data,
        ?AssignedHoursTemplate $ignoreTemplate = null,
        ?AssignedHour $ignoreHour = null,
    ): void {
        $serviceId = (string) $data['service_id'];
        $employeeId = (string) $data['employee_id'];

        if (! $client->services()->whereKey($serviceId)->exists()) {
            throw ValidationException::withMessages([
                ($ignoreHour ? 'employee_id' : 'service_id') => __('clients.schedule_service_not_assigned'),
            ]);
        }

        $this->ensureOccurrenceExists($data);

        $employee = Employee::query()
            ->where('time_record_mode', Employee::TIME_RECORD_WORK)
            ->with('availableHours')
            ->whereKey($employeeId)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->whereHas('services', fn ($query) => $query->where('services.id', $serviceId))
            ->first();

        if (! $employee) {
            throw ValidationException::withMessages([
                'employee_id' => __('employees.assigned_hour_employee_service_mismatch'),
            ]);
        }

        if (! $this->hasAvailability($employee, $data)) {
            throw ValidationException::withMessages([
                'employee_id' => __('clients.schedule_employee_outside_availability'),
            ]);
        }

        if ((int) $data['recurrency'] === 0 && $employee->statusPeriods()
            ->where('start_at', '<', $data['date'].' '.$this->databaseTime($data['time_end']))
            ->where('end_at', '>', $data['date'].' '.$this->databaseTime($data['time_start']))->exists()) {
            throw ValidationException::withMessages(['employee_id' => __('clients.schedule_absent')]);
        }

        if ($this->hasConflict(
            employeeId: $employeeId,
            data: $data,
            ignoreTemplateId: $ignoreTemplate?->id,
            ignoreAssignedHourId: $ignoreHour?->id,
        )) {
            throw ValidationException::withMessages([
                'time_start' => __('employees.assigned_hour_overlap'),
            ]);
        }
    }

    public function hasAvailability(Employee $employee, array $data): bool
    {
        return $this->unavailableDays($employee, $data) === [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, int>
     */
    public function unavailableDays(Employee $employee, array $data): array
    {
        $recurrency = (int) $data['recurrency'];
        $days = $recurrency === 0
            ? [CarbonImmutable::parse($data['date'])->dayOfWeek]
            : array_map('intval', $data['days_of_week'] ?? []);

        $unavailableDays = [];
        foreach (array_unique($days) as $day) {
            $isAvailable = $employee->availableHours->contains(function ($availableHour) use ($day, $data) {
                return (int) $availableHour->day_of_week === $day
                    && $availableHour->time_start->format('H:i') <= $data['time_start']
                    && $availableHour->time_end->format('H:i') >= $data['time_end'];
            });

            if (! $isAvailable) {
                $unavailableDays[] = $day;
            }
        }

        return $unavailableDays;
    }

    public function ensureOccurrenceExists(array $data): void
    {
        if ((int) $data['recurrency'] === 0 || empty($data['date_end'])) {
            return;
        }

        $start = $this->effectiveStart($data);
        $end = $start->addDays(13)->min(CarbonImmutable::parse($data['date_end']));
        if ($this->recurrenceCalculator->dates((int) $data['recurrency'], $data['days_of_week'], $start, $end, $this->requestedAnchor($data))->isEmpty()) {
            throw ValidationException::withMessages(['date_end' => __('clients.schedule_no_dates')]);
        }
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public function statusRange(array $data): array
    {
        if ((int) $data['recurrency'] === 0) {
            return [CarbonImmutable::parse($data['date'].' '.$data['time_start']), CarbonImmutable::parse($data['date'].' '.$data['time_end'])];
        }

        $start = $this->effectiveStart($data);
        $end = empty($data['date_end']) ? $start->addDays(AssignedHoursTemplate::DAYS_GENERATE) : CarbonImmutable::parse($data['date_end']);

        return [$start->setTimeFromTimeString($data['time_start']), $end->setTimeFromTimeString($data['time_end'])];
    }

    public function overlapsPeriod(array $data, EmployeeStatusPeriod $period): bool
    {
        [$start, $end] = $this->statusRange($data);
        $day = $start->max($period->start_at)->startOfDay();
        $lastDay = $end->min($period->end_at)->startOfDay();

        while ($day->lte($lastDay)) {
            if ($this->requestedScheduleOccursOn($data, $day)
                && $day->setTimeFromTimeString($data['time_start'])->lt($period->end_at)
                && $day->setTimeFromTimeString($data['time_end'])->gt($period->start_at)) {
                return true;
            }
            $day = $day->addDay();
        }

        return false;
    }

    public function hasConflict(
        string $employeeId,
        array $data,
        ?string $ignoreTemplateId = null,
        ?string $ignoreAssignedHourId = null,
    ): bool {
        return $this->conflictsForEmployees([$employeeId], $data, $ignoreTemplateId, $ignoreAssignedHourId)->isNotEmpty();
    }

    /**
     * Within the generation horizon only real visits reserve time. Beyond it
     * the projection takes over, including when moving one visit of that series.
     *
     * @param  array<int, string>  $employeeIds
     * @return Collection<string, Collection<int, array<string, mixed>>>
     */
    public function conflictsForEmployees(array $employeeIds, array $data, ?string $ignoreTemplateId = null, ?string $ignoreAssignedHourId = null): Collection
    {
        $editingSeries = $ignoreTemplateId && ! $ignoreAssignedHourId;
        $single = (int) $data['recurrency'] === 0;
        $from = $single ? $data['date'] : $this->effectiveStart($data)->toDateString();
        $until = $single ? $data['date'] : ($data['date_end'] ?? null);
        $timeEnd = $data['time_end'];
        $timeStart = $this->databaseTime($data['time_start']);
        $templates = AssignedHoursTemplate::query()
            ->with(['client:id,name', 'service:id,name'])
            ->whereHas('client')
            ->whereIn('employee_id', $employeeIds)
            ->where('recurrency', '>', 0)
            ->when($editingSeries, fn ($query) => $query->whereKeyNot($ignoreTemplateId))
            ->when($until, fn ($query) => $query->where(fn ($range) => $range->whereNull('generated_until')->orWhere('generated_until', '<', $until)))
            ->where('time_start', '<', $timeEnd)
            ->where('time_end', '>', $timeStart)
            ->get();

        $conflicts = collect();
        foreach ($templates as $template) {
            $date = $this->firstTemplateConflictDate($data, $template);
            if ($date !== null) {
                $conflicts->push($this->describeConflict($template, $date->toDateString(), 'template'));
            }
        }

        $hours = AssignedHour::query()
            ->with(['client:id,name', 'service:id,name'])
            ->whereHas('client', fn ($query) => $query->withoutTrashed())
            ->whereIn('employee_id', $employeeIds)
            ->when($ignoreAssignedHourId, fn ($query) => $query->whereKeyNot($ignoreAssignedHourId))
            ->when($editingSeries, fn ($query) => $query->where(fn ($other) => $other
                ->where('assigned_hours_template_id', '!=', $ignoreTemplateId)
                ->orWhereIn('id', $data['occurrence_exceptions']['hour_ids'] ?? [])))
            ->where('time_start', '<', $timeEnd)
            ->where('time_end', '>', $timeStart)
            ->where('date', '>=', $from)
            ->when($until, fn ($query) => $query->where('date', '<=', $until))
            ->orderBy('date')->get();

        foreach ($hours as $hour) {
            if ($this->requestedScheduleOccursOn($data, CarbonImmutable::instance($hour->date))) {
                $conflicts->push($this->describeConflict($hour, $hour->date->toDateString(), 'assigned_hour'));
            }
        }

        return $conflicts->sortBy('date')
            ->unique(fn (array $conflict) => implode('|', [
                $conflict['employee_id'], $conflict['template_id'], $conflict['service_id'], $conflict['time_start'], $conflict['time_end'],
            ]))
            ->groupBy('employee_id');
    }

    /** @return array<string, mixed> */
    private function describeConflict(AssignedHoursTemplate|AssignedHour $schedule, string $date, string $type): array
    {
        return [
            'id' => $schedule->id,
            'type' => $type,
            'template_id' => $schedule instanceof AssignedHour ? $schedule->assigned_hours_template_id : $schedule->id,
            'employee_id' => $schedule->employee_id,
            'client_id' => $schedule->client?->id,
            'service_id' => $schedule->service_id,
            'client_name' => $schedule->client?->name,
            'service_name' => $schedule->service?->name,
            'date' => $date,
            'time_start' => $schedule->time_start->format('H:i'),
            'time_end' => $schedule->time_end->format('H:i'),
        ];
    }

    private function firstTemplateConflictDate(array $requested, AssignedHoursTemplate $existing): ?CarbonImmutable
    {
        $start = $existing->date_start ? CarbonImmutable::instance($existing->date_start) : $existing->recurrenceAnchorDate();
        if ($existing->generated_until) {
            $start = $start->max(CarbonImmutable::instance($existing->generated_until)->addDay());
        }

        if ((int) $requested['recurrency'] === 0) {
            $date = CarbonImmutable::parse($requested['date']);

            return $date->gte($start) && $this->templateOccursOn($existing, $date) ? $date : null;
        }

        $start = $start->max($this->effectiveStart($requested))->max($existing->recurrenceAnchorDate())->max($this->requestedAnchor($requested));
        $cycleEnd = $start->addDays(13);
        $excluded = array_flip(array_merge($existing->occurrence_exceptions['dates'] ?? [], $requested['occurrence_exceptions']['dates'] ?? []));
        $requestedDates = $this->recurrenceCalculator->dates(
            (int) $requested['recurrency'], $requested['days_of_week'], $start, $cycleEnd, $this->requestedAnchor($requested),
        )->map->toDateString()->flip();
        $existingDates = $this->recurrenceCalculator->dates(
            (int) $existing->recurrency, $existing->days_of_week ?? [], $start, $cycleEnd, $existing->recurrenceAnchorDate(),
        );
        $first = null;
        foreach ($existingDates as $date) {
            if (! $requestedDates->has($date->toDateString())) {
                continue;
            }
            while (isset($excluded[$date->toDateString()])) {
                $date = $date->addDays(14);
            }
            if (($existing->date_end && $date->gt($existing->date_end))
                || (! empty($requested['date_end']) && $date->toDateString() > $requested['date_end'])) {
                continue;
            }
            $first = $first ? $first->min($date) : $date;
        }

        return $first;
    }

    private function requestedScheduleOccursOn(array $data, CarbonImmutable $date): bool
    {
        if ((int) $data['recurrency'] === 0) {
            return $date->isSameDay(CarbonImmutable::parse($data['date']));
        }

        return $date->greaterThanOrEqualTo($this->effectiveStart($data))
            && ! in_array($date->toDateString(), $data['occurrence_exceptions']['dates'] ?? [], true)
            && $this->recurrenceCalculator->occursOn(
                recurrency: (int) $data['recurrency'],
                daysOfWeek: $data['days_of_week'] ?? [],
                date: $date,
                anchorDate: $this->requestedAnchor($data),
                dateEnd: $data['date_end'] ?? null,
            );
    }

    private function templateOccursOn(AssignedHoursTemplate $template, CarbonImmutable $date): bool
    {
        $effectiveStart = $template->date_start
            ? CarbonImmutable::instance($template->date_start)
            : $template->recurrenceAnchorDate();

        return ! in_array($date->toDateString(), $template->occurrence_exceptions['dates'] ?? [], true)
            && $date->greaterThanOrEqualTo($effectiveStart)
            && $this->recurrenceCalculator->occursOn(
                recurrency: (int) $template->recurrency,
                daysOfWeek: $template->days_of_week ?? [],
                date: $date,
                anchorDate: $template->recurrenceAnchorDate(),
                dateEnd: $template->date_end,
            );
    }

    private function effectiveStart(array $data): CarbonImmutable
    {
        $start = CarbonImmutable::parse($data['date_start'] ?? $this->requestedAnchor($data));
        $today = CarbonImmutable::today();

        return $start->greaterThan($today) ? $start : $today;
    }

    private function requestedAnchor(array $data): CarbonImmutable
    {
        return CarbonImmutable::parse(
            $data['recurrence_anchor_date']
                ?? $data['date_start']
                ?? today(),
        );
    }

    private function databaseTime(string $time): string
    {
        return Carbon::parse($time)->format('H:i:s');
    }
}
