<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AttendanceSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'workdays' => ['required', 'array', 'min:1', 'max:7'],
            'workdays.*' => ['integer', 'between:1,7', 'distinct'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'expected_minutes' => ['required', 'integer', 'between:60,960'],
            'grace_minutes' => ['required', 'integer', 'between:0,180'],
            'half_day_minutes' => ['required', 'integer', 'between:30,720', 'lte:expected_minutes'],
            'break_allowed_minutes' => ['required', 'integer', 'between:0,480'],
            'overtime_enabled' => ['required', 'boolean'],
            'overtime_threshold_minutes' => ['required', 'integer', 'between:0,240'],
            'auto_close_hours' => ['required', 'integer', 'between:1,24'],
            'reminders_enabled' => ['required', 'boolean'],
            'checkin_reminder_minutes' => ['required', 'integer', 'between:5,180'],
            'checkout_reminder_minutes' => ['required', 'integer', 'between:5,240'],
            'correction_window_days' => ['required', 'integer', 'between:1,90'],
        ];
    }
}
