<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Looser than StoreGenerationRequest on purpose: an estimate is asked for while the
 * user is still typing, so an empty prompt is fine here.
 */
class EstimateGenerationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['nullable', 'string', 'max:'.config('pixelforge.max_prompt_characters')],
            'size' => ['required', 'string', Rule::in(config('pixelforge.sizes'))],
            'quality' => ['required', 'string', Rule::in(config('pixelforge.qualities'))],
            'reference_image_count' => ['required', 'integer', 'min:0', 'max:'.config('pixelforge.max_reference_images')],
        ];
    }
}
