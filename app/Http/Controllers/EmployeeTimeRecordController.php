<?php

namespace App\Http\Controllers;

use App\Exports\EmployeeTimeRecordExport;
use App\Http\Requests\EmployeeTimeRecord\EmployeeTimeRecordIndexRequest;
use App\Http\Requests\EmployeeTimeRecord\EmployeeTimeRecordUpdateRequest;
use App\Models\AssignedHour;
use App\Models\Client;
use App\Models\Employee;
use App\Models\EmployeeTimeRecord;
use App\Models\Note;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use OwenIt\Auditing\Events\AuditCustom;
use OwenIt\Auditing\Models\Audit;

class EmployeeTimeRecordController extends Controller
{
    public function index(EmployeeTimeRecordIndexRequest $request)
    {
        $view = $request->validated('view') ?? 'list';
        $employeeOptions = $this->employeeOptions();

        if ($view === 'calendar') {
            return $this->indexCalendar($request, $employeeOptions);
        }

        $requestedSort = $request->validated('sort');
        $requestedDir = $request->validated('dir');
        $sort = $requestedSort ?? 'id';
        $dir = $requestedDir ?? 'desc';
        $filters = [
            'filter_search' => $request->validated('filter_search'),
            'filter_start' => $request->validated('filter_start'),
            'filter_end' => $request->validated('filter_end'),
            'group_by' => $request->validated('group_by') ?? 'employee',
            'view' => 'list',
        ];
        $export = $request->validated('export') ?? false;

        if ($export) {
            return $this->downloadExport($filters);
        }

        if ($filters['group_by'] === 'client') {
            return $this->indexByClient($filters, $sort, $dir, $requestedSort, $requestedDir, $employeeOptions, (int) ($request->validated('per_page') ?? 15));
        }

        return $this->indexByEmployee($filters, $sort, $dir, $requestedSort, $requestedDir, $employeeOptions, (int) ($request->validated('per_page') ?? 15));
    }

    public function update(EmployeeTimeRecordUpdateRequest $request, EmployeeTimeRecord $employeeTimeRecord): RedirectResponse
    {
        DB::transaction(function () use ($employeeTimeRecord, $request): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeTimeRecord->employee_id);
            $record = $employee->timeRecords()->lockForUpdate()->findOrFail($employeeTimeRecord->id);
            $data = $request->validatedFor($record);
            $this->ensureCorrectionAllowed($employee, $record, $data);
            $this->saveCorrection($record, $data);
        });

        return back()->with('success', 'Registro de tiempo actualizado correctamente.');
    }

    /** @param  array{date_in: string, time_in: string, date_out?: ?string, time_out?: ?string, modification_reason: string}  $data */
    private function ensureCorrectionAllowed(Employee $employee, EmployeeTimeRecord $record, array $data): void
    {
        $start = Carbon::parse($data['date_in'].' '.$data['time_in']);
        $end = isset($data['time_out']) ? Carbon::parse($data['date_out'].' '.$data['time_out']) : null;
        $otherRecords = $employee->timeRecords()->whereKeyNot($record->id);

        if ($end) {
            if ($end->lt($start)) {
                throw ValidationException::withMessages(['time_out' => __('employee_time_records.negative_duration')]);
            }
            if ($record->assigned_hour_id && ! $record->time_out) {
                throw ValidationException::withMessages(['time_out' => __('employee_time_records.employee_must_close_record')]);
            }
            if ($end->eq($start)) {
                return;
            }

            $otherRecords->where('date_in', '<=', $end->toDateString());
        } else {
            $recordMode = $record->assigned_hour_id ? Employee::TIME_RECORD_WORK : Employee::TIME_RECORD_FREE;
            if (! $employee->user->is_active) {
                throw ValidationException::withMessages(['time_out' => __('employee_time_records.reopen_inactive')]);
            }

            if ($employee->time_record_mode !== $recordMode) {
                throw ValidationException::withMessages(['time_out' => __('employee_time_records.reopen_mode_mismatch')]);
            }

            if ((clone $otherRecords)->whereNull('time_out')->exists()) {
                throw ValidationException::withMessages(['time_out' => __('employee_time_records.active_record_warning')]);
            }

            if ($start->isFuture()) {
                throw ValidationException::withMessages(['time_in' => __('employee_time_records.future_entry')]);
            }
        }

        $overlaps = $otherRecords
            ->where(fn ($query) => $query->whereNull('date_out')->orWhere('date_out', '>=', $start->toDateString()))
            ->select(['date_in', 'time_in', 'date_out', 'time_out'])
            ->cursor()->contains(function (EmployeeTimeRecord $other) use ($start, $end): bool {
                $otherStart = $other->date_in->setTimeFromTimeString($other->time_in);
                $otherEnd = $other->date_out?->setTimeFromTimeString($other->time_out);

                return (! $end || $otherStart->lt($end))
                    && (! $otherEnd || ($otherEnd->gt($otherStart) && $otherEnd->gt($start)));
            });

        if ($overlaps) {
            throw ValidationException::withMessages(['time_out' => __('employee_time_records.overlap')]);
        }
    }

    /** @param  array{date_in: string, time_in: string, date_out?: ?string, time_out?: ?string, modification_reason: string}  $data */
    private function saveCorrection(EmployeeTimeRecord $employeeTimeRecord, array $data): void
    {
        $reason = $data['modification_reason'];
        unset($data['modification_reason']);

        $originalValues = $this->trackedTimeRecordValues($employeeTimeRecord);
        $updatedValues = $this->normalizeTimeRecordValues($data);

        EmployeeTimeRecord::withoutAuditing(function () use ($employeeTimeRecord, $updatedValues): void {
            $employeeTimeRecord->update($updatedValues);
        });

        $changedOldValues = [];
        $changedNewValues = [];

        foreach ($updatedValues as $field => $newValue) {
            $oldValue = $originalValues[$field] ?? null;

            if ($oldValue !== $newValue) {
                $changedOldValues[$field] = $oldValue;
                $changedNewValues[$field] = $newValue;
            }
        }

        $employeeTimeRecord->refresh();
        $employeeTimeRecord->auditEvent = 'updated';
        $employeeTimeRecord->isCustomEvent = true;
        $employeeTimeRecord->auditCustomOld = $changedOldValues;
        $employeeTimeRecord->auditCustomNew = [
            ...$changedNewValues,
            'modification_reason' => $reason,
        ];

        Event::dispatch(new AuditCustom($employeeTimeRecord));
    }

    private function indexByEmployee(array $filters, string $sort, string $dir, ?string $requestedSort, ?string $requestedDir, array $employeeOptions, int $perPage)
    {
        $employees = $this->employeeTimeRecordEmployeesQuery($filters)
            ->filter($filters, ['user.name'])
            ->orderBy($sort, $dir);

        $employees = $this->transformEmployeePaginator($employees->paginate($perPage)->withQueryString());

        return Inertia::render('employeeTimeRecords/List', [
            'view' => 'list',
            'data' => $employees,
            'filters' => $filters,
            'sort' => $requestedSort,
            'dir' => $requestedDir,
            'employee_options' => $employeeOptions,
            'calendar' => null,
        ]);
    }

    private function indexByClient(array $filters, string $sort, string $dir, ?string $requestedSort, ?string $requestedDir, array $employeeOptions, int $perPage)
    {
        $clients = $this->employeeTimeRecordClientsQuery($filters)
            ->filter($filters, ['name'])
            ->orderBy($sort, $dir);

        $freeGroup = $this->administrativeClientGroup($filters);
        $includeFreeGroup = $freeGroup && (! $filters['filter_search'] || str_contains(mb_strtolower($freeGroup->name), mb_strtolower($filters['filter_search'])));
        $page = \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPage();
        $clientCount = (clone $clients)->count();
        $offset = ($page - 1) * $perPage;
        $rows = $this->transformClientCollection($clients->skip($offset)->take($perPage)->get());
        if ($includeFreeGroup && $clientCount >= $offset && $clientCount < $offset + $perPage) {
            $rows->push($freeGroup);
        }
        $clients = new \Illuminate\Pagination\LengthAwarePaginator(
            $rows, $clientCount + ($includeFreeGroup ? 1 : 0), $perPage, $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return Inertia::render('employeeTimeRecords/List', [
            'view' => 'list',
            'data' => $clients,
            'filters' => $filters,
            'sort' => $requestedSort,
            'dir' => $requestedDir,
            'employee_options' => $employeeOptions,
            'calendar' => null,
        ]);
    }

    private function indexCalendar(EmployeeTimeRecordIndexRequest $request, array $employeeOptions)
    {
        $selectedDate = $request->validated('filter_date') ?? Carbon::now()->toDateString();
        $selectedDateCarbon = Carbon::createFromFormat('Y-m-d', $selectedDate);
        $selectedEmployeeId = $request->validated('employee_id') ?? ($employeeOptions[0]['value'] ?? null);

        $selectedEmployee = $selectedEmployeeId
            ? Employee::withTrashed()->with('user:id,name,avatar')->find($selectedEmployeeId)
            : null;

        $records = collect();

        if ($selectedEmployee) {
            $records = EmployeeTimeRecord::query()
                ->whereBelongsTo($selectedEmployee)
                ->forReport(
                    $selectedDateCarbon->copy()->startOfMonth()->toDateString(),
                    $selectedDateCarbon->copy()->endOfMonth()->toDateString(),
                )
                ->with([
                    'assignedHour.client:id,name',
                    'assignedHour.service:id,name',
                    'locationIn',
                    'locationOut',
                    'notes.user:id,name,avatar',
                ])
                ->orderBy('date_in')
                ->orderBy('time_in')
                ->get();
        }

        $latestAuditsByRecordId = $this->latestAuditsByRecordId($records);

        return Inertia::render('employeeTimeRecords/List', [
            'view' => 'calendar',
            'data' => null,
            'filters' => [
                'view' => 'calendar',
                'employee_id' => $selectedEmployeeId,
                'filter_date' => $selectedDate,
            ],
            'sort' => null,
            'dir' => null,
            'employee_options' => $employeeOptions,
            'calendar' => [
                'selected_employee_id' => $selectedEmployeeId,
                'selected_employee' => $selectedEmployee ? [
                    'id' => $selectedEmployee->id,
                    'can_edit' => ! $selectedEmployee->trashed(),
                    'name' => $selectedEmployee->user?->name,
                    'avatar' => $selectedEmployee->user?->avatar,
                ] : null,
                'selected_date' => $selectedDate,
                'records' => $this->transformCalendarRecords($records, $latestAuditsByRecordId),
            ],
        ]);
    }

    private function transformEmployeePaginator(LengthAwarePaginator $employees): LengthAwarePaginator
    {
        return $employees->through(fn ($employee) => $this->mapEmployeeWithGroupedDetails($employee));
    }

    private function transformEmployeeCollection(EloquentCollection $employees): EloquentCollection
    {
        return $employees->map(fn ($employee) => $this->mapEmployeeWithGroupedDetails($employee));
    }

    private function transformClientCollection(EloquentCollection $clients): EloquentCollection
    {
        return $clients->map(fn (Client $client) => $this->mapClientWithGroupedDetails($client));
    }

    private function mapEmployeeWithGroupedDetails(Employee $employee): Employee
    {
        $details = $this->groupedDetails($employee);
        $freeRecords = $employee->timeRecords->whereNull('assigned_hour_id');
        if ($freeRecords->isNotEmpty()) {
            $details->push([
                'detail_key' => 'administrative',
                'client_name' => __('employee_time_records.without_client'),
                'service_name' => __('employee_time_records.administrative_day'),
                'programmed_hours' => __('employee_time_records.not_applicable'),
                'registered_hours' => $this->formatMinutes($freeRecords->sum('registered_hours')),
                'incident_notes' => [],
            ]);
        }
        $employee->grouped_details = $details;

        return $employee->makeHidden(['assignedHours', 'timeRecords'])->append(['programmed_hours', 'registered_hours']);
    }

    private function mapClientWithGroupedDetails(Client $client): Client
    {
        $client->grouped_details = $this->groupedDetails($client);
        $client->programmed_hours = $this->formatMinutes($client->assignedHours->sum('programmed_hours'));
        $client->registered_hours = $this->formatMinutes($client->timeRecords->sum('registered_hours'));

        return $client->makeHidden(['assignedHours', 'timeRecords']);
    }

    /**
     * A corrected clock entry may fall outside the month of its scheduled visit.
     * Group the two independent sets by the same client/employee and service.
     */
    private function groupedDetails(Employee|Client $owner): Collection
    {
        $byEmployee = $owner instanceof Employee;
        $visits = $owner->assignedHours->groupBy(fn (AssignedHour $visit): string => ($byEmployee ? $visit->client_id : $visit->employee_id).'-'.$visit->service_id);
        $records = $owner->timeRecords->whereNotNull('assigned_hour_id')
            ->groupBy(fn (EmployeeTimeRecord $record): string => ($byEmployee ? $record->assignedHour->client_id : $record->employee_id).'-'.$record->assignedHour->service_id);

        return $visits->keys()->concat($records->keys())->unique()->values()
            ->map(function (string $key) use ($visits, $records, $byEmployee): array {
                $scheduled = $visits->get($key, collect());
                $worked = $records->get($key, collect());
                $visit = $scheduled->first() ?? $worked->first()->assignedHour;
                $person = $byEmployee ? $visit->client : ($scheduled->first()?->employee ?? $worked->first()->employee);

                return [
                    'detail_key' => $key,
                    ...($byEmployee ? ['client_name' => $person->name] : [
                        'employee_name' => $person->user?->name,
                        'employee_avatar' => $person->user?->avatar,
                    ]),
                    'service_name' => $visit->service->name,
                    'programmed_hours' => $this->formatMinutes($scheduled->sum('programmed_hours')),
                    'registered_hours' => $this->formatMinutes($worked->sum('registered_hours')),
                    'incident_notes' => $this->mapIncidentNotes($worked),
                ];
            });
    }

    private function formatMinutes(int $minutes): string
    {
        return sprintf('%02d:%02d', floor($minutes / 60), $minutes % 60);
    }

    private function downloadExport(array $filters)
    {
        $employees = $this->transformEmployeeCollection($this->employeeTimeRecordEmployeesQuery($filters)->get());
        $clients = $this->transformClientCollection($this->employeeTimeRecordClientsQuery($filters)->get());
        if ($freeGroup = $this->administrativeClientGroup($filters)) {
            $clients->push($freeGroup);
        }
        $exportPreRows = [
            ['Fecha inicio:', $filters['filter_start']],
            ['Fecha fin:', $filters['filter_end']],
        ];

        return Excel::download(
            new EmployeeTimeRecordExport($employees, $clients, $exportPreRows),
            'time_records.xlsx'
        );
    }

    private function employeeTimeRecordEmployeesQuery(array $filters): Builder
    {
        return $this->reportQuery(Employee::withTrashed(), $filters)
            ->with('user:id,name,avatar');
    }

    private function employeeTimeRecordClientsQuery(array $filters): Builder
    {
        return $this->reportQuery(Client::withTrashed(), $filters);
    }

    /** @param  array{filter_start: string, filter_end: string}  $filters */
    private function reportQuery(Builder $owners, array $filters): Builder
    {
        $from = $filters['filter_start'];
        $to = $filters['filter_end'];
        $byEmployee = $owners->getModel() instanceof Employee;
        $visits = fn ($query) => $query->whereBetween('date', [$from, $to]);

        return $owners
            ->where(fn (Builder $query) => $query->whereNull('deleted_at')
                ->orWhereHas('assignedHours', $visits)
                ->orWhereHas('timeRecords', fn (Builder $records) => $records->inPeriod($from, $to)))
            ->with([
                'assignedHours' => fn ($query) => $visits($query)->with([
                    'service:id,name',
                    $byEmployee ? 'client:id,name' : 'employee.user:id,name,avatar',
                ]),
                'timeRecords' => fn ($query) => $query->forReport($from, $to)->with([
                    'assignedHour:id,client_id,service_id',
                    'assignedHour.service:id,name',
                    'employee' => fn ($employee) => $employee->withTrashed()->select('id', 'user_id'),
                    'employee.user:id,name,avatar',
                    'notes.user:id,name,avatar',
                    ...($byEmployee ? ['assignedHour.client:id,name'] : []),
                ]),
            ]);
    }

    private function administrativeClientGroup(array $filters): ?Client
    {
        $records = EmployeeTimeRecord::query()->whereNull('assigned_hour_id')
            ->forReport($filters['filter_start'], $filters['filter_end'])
            ->with(['employee' => fn ($query) => $query->withTrashed()->with('user:id,name,avatar')])->get();
        if ($records->isEmpty()) {
            return null;
        }
        $group = new Client;
        $group->id = 'administrative';
        $group->name = __('employee_time_records.without_client').' · '.__('employee_time_records.administrative_day');
        $group->programmed_hours = __('employee_time_records.not_applicable');
        $group->registered_hours = $this->formatMinutes((int) $records->sum('registered_hours'));
        $group->grouped_details = $records->groupBy('employee_id')->map(fn ($items) => [
            'detail_key' => $items->first()->employee_id,
            'employee_name' => $items->first()->employee?->user?->name,
            'employee_avatar' => $items->first()->employee?->user?->avatar,
            'service_name' => __('employee_time_records.administrative_day'),
            'programmed_hours' => __('employee_time_records.not_applicable'),
            'registered_hours' => $this->formatMinutes((int) $items->sum('registered_hours')),
            'incident_notes' => [],
        ])->values();

        return $group;
    }

    private function mapIncidentNotes(Collection $records): array
    {
        return $records
            ->flatMap(function (EmployeeTimeRecord $timeRecord) {
                return $timeRecord->notes
                    ->where('type', Note::TYPE_INCIDENT)
                    ->map(function (Note $note) use ($timeRecord): array {
                        return [
                            'id' => $note->id,
                            'content' => $note->content,
                            'created_at' => $note->created_at,
                            'employee_name' => $timeRecord->employee?->user?->name,
                            'record_date' => $timeRecord->date_in?->format('d-m-Y'),
                            'record_time_in' => $timeRecord->time_in,
                            'record_time_out' => $timeRecord->time_out,
                        ];
                    });
            })
            ->unique('id')
            ->values()
            ->all();
    }

    private function transformCalendarRecords(EloquentCollection $records, Collection $latestAuditsByRecordId): array
    {
        return $records
            ->map(function (EmployeeTimeRecord $timeRecord) use ($latestAuditsByRecordId) {
                $latestAudit = $latestAuditsByRecordId->get($timeRecord->id);

                return [
                    'id' => $timeRecord->id,
                    'date_in' => $timeRecord->getRawOriginal('date_in'),
                    'date_out' => $timeRecord->getRawOriginal('date_out'),
                    'time_in' => $this->formatTime($timeRecord->time_in),
                    'time_out' => $this->formatTime($timeRecord->time_out),
                    'is_open' => ! $timeRecord->time_out,
                    'is_administrative' => $timeRecord->assigned_hour_id === null,
                    'registered_hours' => $timeRecord->time_out && $timeRecord->date_out
                        ? $timeRecord->registered_hours
                        : null,
                    'date_in_formatted' => $timeRecord->date_in?->format('d/m/Y'),
                    'date_out_formatted' => $timeRecord->date_out?->format('d/m/Y'),
                    'client_name' => $timeRecord->assignedHour?->client?->name ?? __('employee_time_records.without_client'),
                    'service_name' => $timeRecord->assignedHour?->service?->name ?? __('employee_time_records.administrative_day'),
                    'location_in' => $this->mapLocation($timeRecord->locationIn),
                    'location_out' => $this->mapLocation($timeRecord->locationOut),
                    'notes_count' => $timeRecord->notes->where('type', Note::TYPE_INCIDENT)->count(),
                    'latest_modification' => $latestAudit ? [
                        'audit_id' => $latestAudit->id,
                        'reason' => data_get($latestAudit->new_values, 'modification_reason'),
                        'user_name' => $latestAudit->user?->name,
                        'created_at_formatted' => $latestAudit->created_at->format('d/m/Y H:i:s'),
                    ] : null,
                ];
            })
            ->values()
            ->all();
    }

    private function latestAuditsByRecordId(EloquentCollection $records): Collection
    {
        $recordIds = $records->pluck('id')->all();

        if ($recordIds === []) {
            return collect();
        }

        return Audit::query()
            ->where('auditable_type', EmployeeTimeRecord::class)
            ->where('event', 'updated')
            ->whereIn('auditable_id', $recordIds)
            ->with('user:id,name')
            ->latest('created_at')
            ->get()
            ->filter(fn (Audit $audit) => filled(data_get($audit->new_values, 'modification_reason')))
            ->unique('auditable_id')
            ->keyBy('auditable_id');
    }

    private function mapLocation($location): ?array
    {
        if (! $location) {
            return null;
        }

        return [
            'latitude' => (float) $location->latitude,
            'longitude' => (float) $location->longitude,
            'accuracy_meters' => $location->accuracy_meters !== null ? (float) $location->accuracy_meters : null,
            'position_captured_at' => $location->position_captured_at?->format('d/m/Y H:i:s'),
        ];
    }

    private function employeeOptions(): array
    {
        return Employee::withTrashed()
            ->where(fn ($employees) => $employees->whereNull('deleted_at')->orWhereHas('timeRecords'))
            ->with('user:id,name')
            ->get()
            ->filter(fn (Employee $employee) => $employee->user)
            ->sortBy(fn (Employee $employee) => $employee->user?->name)
            ->values()
            ->map(fn (Employee $employee) => [
                'value' => $employee->id,
                'label' => $employee->user?->name,
            ])
            ->all();
    }

    private function trackedTimeRecordValues(EmployeeTimeRecord $employeeTimeRecord): array
    {
        return [
            'date_in' => $employeeTimeRecord->getRawOriginal('date_in'),
            'date_out' => $employeeTimeRecord->getRawOriginal('date_out'),
            'time_in' => $employeeTimeRecord->getRawOriginal('time_in'),
            'time_out' => $employeeTimeRecord->getRawOriginal('time_out'),
        ];
    }

    private function normalizeTimeRecordValues(array $data): array
    {
        return [
            'date_in' => $data['date_in'],
            'date_out' => $data['date_out'] ?? null,
            'time_in' => $data['time_in'],
            'time_out' => $data['time_out'] ?? null,
        ];
    }

    private function formatTime(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }
}
