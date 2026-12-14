<?php

namespace App\Http\Requests\EmployeeTimeRecord;

use App\Models\EmployeeTimeRecord;
use Illuminate\Foundation\Http\FormRequest;

class EmployeeTimeRecordUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date_in' => ['required', 'date_format:Y-m-d'],
            'date_out' => ['nullable', 'required_with:time_out', 'date_format:Y-m-d', 'after_or_equal:date_in'],
            'time_in' => ['required', 'date_format:H:i'],
            'time_out' => ['nullable', 'required_with:date_out', 'date_format:H:i'],
            'modification_reason' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * The editor shows minutes only. Preserve the recorded seconds of unchanged times.
     *
     * @return array{date_in: string, time_in: string, date_out?: ?string, time_out?: ?string, modification_reason: string}
     */
    public function validatedFor(EmployeeTimeRecord $record): array
    {
        $data = $this->validated();
        foreach (['time_in', 'time_out'] as $field) {
            if (! isset($data[$field])) {
                continue;
            }

            $original = $record->getRawOriginal($field);
            $data[$field] = $original && substr($original, 0, 5) === $data[$field] ? $original : $data[$field].':00';
        }

        return $data;
    }
}
