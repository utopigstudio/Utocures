<?php

namespace App\Http\Requests\EmployeeTimeRecord;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeTimeRecordIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('view') === 'calendar') {
            return;
        }

        $this->merge([
            'filter_start' => $this->input('filter_start') ?? today()->startOfMonth()->toDateString(),
            'filter_end' => $this->input('filter_end') ?? today()->endOfMonth()->toDateString(),
        ]);
    }

    public function rules(): array
    {
        return [
            'per_page' => 'nullable|integer|in:10,15,25,50,100',
            'sort' => 'in:id,nif,name,email,phone,created_at',
            'dir' => 'in:asc,desc',
            'filter_search' => 'nullable|string',
            'filter_start' => 'nullable|date_format:Y-m-d',
            'filter_end' => 'nullable|date_format:Y-m-d|after_or_equal:filter_start',
            'filter_date' => 'nullable|date_format:Y-m-d',
            'group_by' => 'nullable|in:employee,client',
            'view' => 'nullable|in:list,calendar',
            'employee_id' => 'nullable|uuid|exists:employees,id',
            'export' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'sort.in' => 'El campo sort debe ser employee_id.',
            'dir.in' => 'El campo dir debe ser asc o desc.',
            'group_by.in' => 'La agrupación debe ser por empleado o por cliente.',
            'view.in' => 'La vista debe ser lista o calendario.',
        ];
    }
}
