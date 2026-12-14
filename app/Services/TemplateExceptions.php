<?php

namespace App\Services;

use App\Models\AssignedHour;
use App\Models\AssignedHoursTemplate;
use Carbon\CarbonImmutable;

class TemplateExceptions
{
    public function __construct(private readonly RecurrenceCalculator $calculator) {}

    /**
     * Older series only record the generation horizon. Recover missing dates and
     * changed visits before the first edit, while the original schedule is known.
     *
     * @return array{dates: list<string>, hour_ids: list<string>}
     */
    public function forTemplate(AssignedHoursTemplate $template): array
    {
        $today = CarbonImmutable::today();
        $exceptions = $template->occurrence_exceptions;
        if ($exceptions !== null) {
            return $exceptions;
        }

        $hours = $template->assignedHours()->where('date', '>=', $today->toDateString())->get();
        $start = $template->date_start ? CarbonImmutable::instance($template->date_start)->max($today) : $today;
        $end = $template->generated_until ?? $hours->max('date');
        $dates = $end ? $this->calculator->dates(
            (int) $template->recurrency, $template->days_of_week ?? [], $start, $end, $template->recurrenceAnchorDate(),
        )->map->toDateString()->flip() : collect();

        $manual = [];
        foreach ($hours as $hour) {
            $date = $hour->date->toDateString();
            if ($dates->has($date)
                && $hour->employee_id === $template->employee_id
                && $hour->service_id === $template->service_id
                && $hour->time_start->format('H:i') === $template->time_start->format('H:i')
                && $hour->time_end->format('H:i') === $template->time_end->format('H:i')) {
                $dates->forget($date);
            } else {
                $manual[] = $hour->id;
            }
        }

        return ['dates' => $dates->keys()->all(), 'hour_ids' => $manual];
    }

    public function record(AssignedHoursTemplate $template, AssignedHour $hour, bool $deleted): void
    {
        $exceptions = $this->forTemplate($template);
        if (! in_array($hour->id, $exceptions['hour_ids'], true)) {
            $exceptions['dates'][] = $hour->date->toDateString();
            $exceptions['hour_ids'][] = $hour->id;
        }

        if ($deleted) {
            $exceptions['hour_ids'] = array_values(array_diff($exceptions['hour_ids'], [$hour->id]));
        }

        $template->forceFill(['occurrence_exceptions' => $exceptions])->saveQuietly();
    }

    /**
     * Keep each manual visit independently editable when its recurring parent
     * is removed or becomes a single appointment. Preserve the visit ID and clock records.
     *
     * @param  list<string>  $hourIds
     */
    public function separateVisits(AssignedHoursTemplate $template, array $hourIds): void
    {
        if ($hourIds === []) {
            return;
        }

        $hours = $template->assignedHours()->whereIn('id', $hourIds)
            ->where('date', '>=', today()->toDateString())->lockForUpdate()->get();
        foreach ($hours as $hour) {
            $single = new AssignedHoursTemplate([
                'recurrency' => 0,
                'client_id' => $hour->client_id,
                'employee_id' => $hour->employee_id,
                'service_id' => $hour->service_id,
                'date' => $hour->date->toDateString(),
                'time_start' => $hour->time_start->format('H:i'),
                'time_end' => $hour->time_end->format('H:i'),
            ]);
            $single->saveQuietly();
            $hour->assignedHourTemplate()->associate($single);
            $hour->save();
        }
    }
}
