<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

class EmployeeTimeRecord extends Model implements AuditableContract
{
    use Auditable, HasFactory, HasUuids;

    protected $guarded = ['id'];

    protected $appends = ['registered_hours'];

    protected $hidden = ['period_minutes'];

    protected $casts = [
        'date_in' => 'date:d-m-Y',
        'date_out' => 'date:d-m-Y',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    /**
     * Get the user associated with the action event.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Get the assigned hours associated with the time record.
     */
    public function assignedHour(): BelongsTo
    {
        return $this->belongsTo(AssignedHour::class);
    }

    /**
     * Get the incident notes linked to the time record.
     */
    public function notes(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(EmployeeTimeRecordLocation::class);
    }

    public function locationIn(): HasOne
    {
        return $this->hasOne(EmployeeTimeRecordLocation::class)->where('event_type', EmployeeTimeRecordLocation::EVENT_IN);
    }

    public function locationOut(): HasOne
    {
        return $this->hasOne(EmployeeTimeRecordLocation::class)->where('event_type', EmployeeTimeRecordLocation::EVENT_OUT);
    }

    /** Open records belong to the day they started. Midnight ends the previous day. */
    public function scopeInPeriod(Builder $query, string $from, string $to): void
    {
        $query->where('date_in', '<=', $to)
            ->where(fn (Builder $dates) => $dates->where('date_in', '>=', $from)
                ->orWhere(fn (Builder $carry) => $carry->whereNotNull('time_out')
                    ->where(fn (Builder $end) => $end->where('date_out', '>', $from)
                        ->orWhere(fn (Builder $first) => $first->where('date_out', $from)->where('time_out', '>', '00:00:00')))));
    }

    /**
     * Use the same minute precision as the displayed clock times. Clip each
     * interval before summing so adjacent periods and all subtotals reconcile.
     */
    public function scopeForReport(Builder $query, string $from, string $to): void
    {
        $start = $from.' 00:00:00';
        $end = CarbonImmutable::parse($to)->addDay()->startOfDay()->toDateTimeString();
        [$duration, $bindings] = match ($query->getConnection()->getDriverName()) {
            'sqlite' => [
                "MAX(0, (strftime('%s', MIN(date_out || ' ' || substr(time_out, 1, 5), ?))
                    - strftime('%s', MAX(date_in || ' ' || substr(time_in, 1, 5), ?))) / 60)",
                [$end, $start],
            ],
            'pgsql' => [
                "GREATEST(0, EXTRACT(EPOCH FROM (LEAST(date_trunc('minute', date_out + time_out), CAST(? AS timestamp))
                    - GREATEST(date_trunc('minute', date_in + time_in), CAST(? AS timestamp)))) / 60)::integer",
                [$end, $start],
            ],
            default => [
                "GREATEST(0, TIMESTAMPDIFF(MINUTE,
                    GREATEST(TIMESTAMP(date_in, TIME_FORMAT(time_in, '%H:%i:00')), CAST(? AS DATETIME)),
                    LEAST(TIMESTAMP(date_out, TIME_FORMAT(time_out, '%H:%i:00')), CAST(? AS DATETIME))))",
                [$start, $end],
            ],
        };

        if ($query->getQuery()->columns === null) {
            $query->select('employee_time_records.*');
        }

        $query->inPeriod($from, $to)
            ->selectRaw("CASE WHEN date_out IS NULL OR time_out IS NULL THEN 0 ELSE {$duration} END AS period_minutes", $bindings);
    }

    public function getRegisteredHoursAttribute(): string
    {
        if (isset($this->attributes['period_minutes'])) {
            return (string) $this->attributes['period_minutes'];
        }

        if (! $this->date_out || ! $this->time_out) {
            return '0';
        }

        $start = CarbonImmutable::parse($this->date_in->toDateString().' '.$this->time_in, 'UTC')->startOfMinute();
        $end = CarbonImmutable::parse($this->date_out->toDateString().' '.$this->time_out, 'UTC')->startOfMinute();

        return (string) max(0, (int) $start->diffInMinutes($end, false));
    }
}
