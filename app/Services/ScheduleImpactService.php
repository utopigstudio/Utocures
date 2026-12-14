<?php

namespace App\Services;

use App\Models\AssignedHour;
use App\Models\AssignedHoursTemplate;
use App\Models\AvailableHour;
use App\Models\Client;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ScheduleImpactService
{
    public function __construct(
        private readonly RecurrenceCalculator $recurrences,
        private readonly AssignedHoursSchedulingService $scheduling,
    ) {}

    /**
     * @param  array{is_active: bool|int|string, time_record_mode?: string, services?: list<string>|null, schedule_confirmation?: string}  $data
     */
    public function confirmEmployeeChanges(Employee $employee, array $data): void
    {
        $deactivating = $employee->user->is_active && ! (bool) $data['is_active'];
        $switchingToFreeMode = $employee->time_record_mode !== Employee::TIME_RECORD_FREE
            && ($data['time_record_mode'] ?? null) === Employee::TIME_RECORD_FREE;
        $confirmation = $data['schedule_confirmation'] ?? null;

        if ($deactivating) {
            $this->ensureNoOpenTimeRecord($employee, 'is_active');
        }

        if ($deactivating || $switchingToFreeMode) {
            $this->checkImpact($employee, $confirmation, [$deactivating, $switchingToFreeMode, $data['services'] ?? []]);

            return;
        }

        $this->confirmServiceRemoval($employee, $data['services'] ?? [], $confirmation);
    }

    /** @param  list<string>  $newServiceIds */
    public function confirmServiceRemoval(Client|Employee $owner, array $newServiceIds, ?string $confirmation): void
    {
        $removed = $owner->services()->pluck('services.id')->diff($newServiceIds)->sort()->values();
        if ($removed->isNotEmpty()) {
            $this->checkImpact($owner, $confirmation, ['services', $removed],
                fn (AssignedHour|AssignedHoursTemplate $schedule): bool => $removed->contains($schedule->service_id));
        }
    }

    /** @param  array{time_start: string, time_end: string, day_of_week: int|string}|null  $replacement */
    public function confirmAvailabilityChange(Employee $employee, AvailableHour $hour, ?array $replacement, ?string $confirmation): void
    {
        $remaining = $employee->availableHours->except($hour->id);
        if ($replacement !== null) {
            $remaining->push((clone $hour)->fill($replacement));
        }
        $proposed = (clone $employee)->setRelation('availableHours', $remaining);

        $this->checkImpact($employee, $confirmation, ['availability', $hour->id, $replacement],
            function (AssignedHour|AssignedHoursTemplate $schedule, CarbonInterface $date) use ($employee, $proposed): bool {
                $data = [
                    'recurrency' => 0,
                    'date' => $date->toDateString(),
                    'time_start' => $schedule->time_start->format('H:i'),
                    'time_end' => $schedule->time_end->format('H:i'),
                ];

                return $this->scheduling->hasAvailability($employee, $data)
                    && ! $this->scheduling->hasAvailability($proposed, $data);
            });
    }

    public function ensureEmployeeCanBeDeleted(Employee $employee): void
    {
        $this->ensureNoOpenTimeRecord($employee, 'employee');
        $this->checkImpact($employee, null, ['delete'], deleting: true);
    }

    private function ensureNoOpenTimeRecord(Employee $employee, string $field): void
    {
        if ($employee->timeRecords()->whereNull('time_out')->exists()) {
            throw ValidationException::withMessages([$field => __('employees.close_record_before_deactivation')]);
        }
    }

    /**
     * @param  array<int, mixed>  $change
     * @param  (Closure(AssignedHour|AssignedHoursTemplate, CarbonInterface): bool)|null  $affected
     */
    private function checkImpact(Client|Employee $owner, ?string $confirmation, array $change, ?Closure $affected = null, bool $deleting = false): void
    {
        $now = CarbonImmutable::now();
        $visits = $owner->assignedHours()
            ->whereHas('client', fn ($query) => $query->withoutTrashed())
            ->where('date', '>=', $now->toDateString())
            ->orderBy('id')->get()
            ->filter(fn (AssignedHour $visit): bool => $visit->date->copy()->setTimeFrom($visit->time_end)->greaterThan($now)
                && (! $affected || $affected($visit, $visit->date)));

        $series = $owner->assignedHoursTemplates()
            ->whereHas('client')
            ->where('recurrency', '>', 0)
            ->orderBy('id')->get()
            ->filter(fn (AssignedHoursTemplate $template): bool => $this->firstPendingDatesByWeekday($template, $now)
                ->contains(fn (CarbonImmutable $date): bool => ! $affected || $affected($template, $date)));

        if ($visits->isEmpty() && $series->isEmpty()) {
            return;
        }

        if ($deleting) {
            throw ValidationException::withMessages(['employee' => __('employees.delete_pending_work')]);
        }

        $token = hash_hmac('sha256', json_encode([
            $owner->getMorphClass(), $owner->id, $change, $visits->modelKeys(), $series->modelKeys(),
        ], JSON_THROW_ON_ERROR), config('app.key'));

        if ($confirmation !== null && hash_equals($token, $confirmation)) {
            return;
        }

        $messages = [];
        foreach (['affected_visits' => $visits, 'affected_series' => $series] as $key => $items) {
            if ($items->isNotEmpty()) {
                $messages[] = trans_choice('employees.'.$key, $items->count(), [
                    'clients' => trans_choice('employees.affected_clients', $items->pluck('client_id')->unique()->count()),
                ]);
            }
        }

        throw ValidationException::withMessages([
            'schedule_warning' => implode(' ', $messages),
            'schedule_token' => $token,
        ]);
    }

    /** @return Collection<int, CarbonImmutable> */
    private function firstPendingDatesByWeekday(AssignedHoursTemplate $template, CarbonImmutable $now): Collection
    {
        $anchor = $template->recurrenceAnchorDate();
        $today = $now->setTimeFrom($template->time_end)->greaterThan($now) ? $now->startOfDay() : $now->addDay()->startOfDay();
        $start = max($today, $anchor, $template->date_start?->toImmutable(), $template->generated_until?->toImmutable()->addDay());
        $interval = (int) $template->recurrency === AssignedHoursTemplate::RECURRENCY_TYPE_BIWEEK ? 14 : 7;
        $skipped = array_flip($template->occurrence_exceptions['dates'] ?? []);

        return $this->recurrences->dates(
            (int) $template->recurrency,
            $template->days_of_week ?? [],
            $start,
            $start->addDays($interval - 1),
            $anchor,
        )->map(function (CarbonImmutable $date) use ($interval, $skipped): CarbonImmutable {
            while (isset($skipped[$date->toDateString()])) {
                $date = $date->addDays($interval);
            }

            return $date;
        })->filter(fn (CarbonImmutable $date): bool => ! $template->date_end || $date->lessThanOrEqualTo($template->date_end));
    }
}
