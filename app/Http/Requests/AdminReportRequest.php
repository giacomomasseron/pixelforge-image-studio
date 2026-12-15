<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Validator;

class AdminReportRequest extends FormRequest
{
    // The longest range GET /v1/usage accepts.
    private const MAX_DAYS = 92;

    private const DEFAULT_DAYS = 30;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'start_date' => ['nullable', 'date_format:Y-m-d', 'required_with:end_date'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'required_with:start_date', 'after_or_equal:start_date'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (Date::parse($this->startDate())->diffInDays(Date::parse($this->endDate())) >= self::MAX_DAYS) {
                    $validator->errors()->add('end_date', 'The report can cover at most '.self::MAX_DAYS.' days.');
                }
            },
        ];
    }

    /**
     * The first day of the report (UTC). Defaults to the last 30 days, like Pixelforge's usage.
     */
    public function startDate(): string
    {
        return $this->string('start_date')->toString()
            ?: Date::now('UTC')->subDays(self::DEFAULT_DAYS - 1)->toDateString();
    }

    public function endDate(): string
    {
        return $this->string('end_date')->toString() ?: Date::now('UTC')->toDateString();
    }
}
