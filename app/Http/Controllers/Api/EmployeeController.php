<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Employee\EmployeeIndexRequest;
use App\Models\AssignedHoursTemplate;
use App\Models\Employee;
use App\Models\EmployeeStatusPeriod;
use App\Services\AssignedHoursSchedulingService;
use Illuminate\Http\JsonResponse;

class EmployeeController extends Controller
{
    public function __construct(private readonly AssignedHoursSchedulingService $schedulingService) {}

    public function index(EmployeeIndexRequest $request): JsonResponse
    {
        $data = $request->validated();
        $assignedHourId = $data['assigned_hour_id'] ?? null;
        $eventId = $data['event_id'] ?? null;
        $existing = $eventId && ! $assignedHourId ? AssignedHoursTemplate::find($eventId) : null;
        $scheduleData = $this->schedulingService->normalizeTemplateData($data, $existing);
        $this->schedulingService->ensureOccurrenceExists($scheduleData);
        [$statusCheckStart, $statusCheckEnd] = $this->schedulingService->statusRange($scheduleData);
        $serviceId = $data['service_id'];

        $employees = Employee::select(['id', 'user_id', 'phone'])
            ->with([
                'user:id,name,email,avatar',
                'availableHours',
                'statusPeriods' => fn ($query) => $query
                    ->where('start_at', '<', $statusCheckEnd)
                    ->where('end_at', '>', $statusCheckStart)
                    ->orderBy('start_at'),
            ])
            ->where('time_record_mode', Employee::TIME_RECORD_WORK)
            ->whereHas('user', function ($q) {
                $q->where('is_active', true);
            })
            ->whereHas('services', function ($q) use ($serviceId) {
                $q->where('services.id', $serviceId);
            });

        $employees = $employees->get();
        $conflicts = $this->schedulingService->conflictsForEmployees(
            $employees->modelKeys(), $scheduleData, $eventId, $assignedHourId,
        );
        $employees = $employees
            ->values()
            ->map(function (Employee $employee) use ($scheduleData, $conflicts) {
                /** @var EmployeeStatusPeriod|null $blockingPeriod */
                $blockingPeriod = $employee->statusPeriods->first(
                    fn (EmployeeStatusPeriod $period) => $this->schedulingService->overlapsPeriod($scheduleData, $period)
                );

                $employeeConflicts = $conflicts->get($employee->id, collect())->values();
                $unavailableDays = $this->schedulingService->unavailableDays($employee, $scheduleData);

                return [
                    'conflicts' => $employeeConflicts,
                    'outside_availability' => $unavailableDays !== [],
                    'unavailable_days' => $unavailableDays,
                    'id' => $employee->id,
                    'phone' => $employee->phone,
                    'user' => $employee->user,
                    'is_selectable' => $unavailableDays === [] && $employeeConflicts->isEmpty()
                        && ($scheduleData['recurrency'] !== 0 || ! $blockingPeriod),
                    'unavailability_reason' => $blockingPeriod
                        ? $this->formatUnavailabilityReason($blockingPeriod)
                        : null,
                    'blocking_status_period' => $blockingPeriod,
                ];
            })
            ->values();

        return response()->json([
            'data' => $employees->where('is_selectable', true)->values(),
            'unavailable' => $employees->where('is_selectable', false)->values(),
        ]);
    }

    private function formatUnavailabilityReason(EmployeeStatusPeriod $period): string
    {
        $startDate = $period->start_at->format('d/m/Y');
        $endDate = $period->end_at->format('d/m/Y');

        if ($period->start_at->isSameDay($period->end_at)) {
            return __('clients.employee_absent_on', [
                'date' => $startDate,
            ]);
        }

        return __('clients.employee_absent_between', [
            'start' => $startDate,
            'end' => $endDate,
        ]);
    }
}
