<?php

namespace App\Console\Commands;

use App\Models\AssignedHoursTemplate;
use App\Models\Client;
use App\Models\Employee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateAssignedHours extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'assigned-hours:generate';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate assigned hours from templates.';

    public function handle(): int
    {
        $this->info('Generating assigned hours...');

        $templates = AssignedHoursTemplate::query()
            ->where('recurrency', '>', 0)
            ->whereHas('client')
            ->whereHas('employee', fn ($query) => $query->withoutTrashed()
                ->where('time_record_mode', Employee::TIME_RECORD_WORK)
                ->whereHas('user', fn ($user) => $user->where('is_active', true)))
            ->select(['id', 'client_id'])
            ->lazyById(200);

        foreach ($templates as $candidate) {
            DB::transaction(function () use ($candidate): void {
                $client = Client::whereKey($candidate->client_id)->lockForUpdate()->first();
                $template = $client?->assignedHoursTemplates()->where('recurrency', '>', 0)
                    ->lockForUpdate()->find($candidate->id);
                if (! $template) {
                    return;
                }
                $employee = Employee::whereKey($template->employee_id)->lockForUpdate()->first();
                if ($employee?->time_record_mode === Employee::TIME_RECORD_WORK && $employee->user->is_active) {
                    $template->generateAssignedHours();
                }
            });
        }

        $this->info('Assigned hours generated successfully.');

        return 0;
    }
}
