<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Class Generation
 *
 * @property string $id
 * @property int|null $user_id
 * @property string|null $provider_id
 * @property string $status
 * @property string $prompt
 * @property string $size
 * @property string $quality
 * @property string $reference_images
 * @property int $markup_bps
 * @property int $estimated_price_nanos
 * @property int $max_price_nanos
 * @property int|null $input_text_tokens
 * @property int|null $input_image_tokens
 * @property int|null $output_tokens
 * @property int|null $reasoning_tokens
 * @property string|null $rates
 * @property int|null $provider_cost_nanos
 * @property int|null $price_nanos
 * @property string|null $image_url
 * @property Carbon|null $image_url_expires_at
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int $submit_attempts
 * @property Carbon|null $submission_uncertain_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property User $user
 * @property Collection|CreditLedgerEntry[] $creditLedgerEntries
 */
#[Table(
    name: 'generations',
    key: 'id',
    keyType: 'string',
    incrementing: false,
    timestamps: true,
)]
#[Fillable(['id', 'user_id', 'provider_id', 'status', 'prompt', 'size', 'quality', 'markup_bps', 'estimated_price_nanos', 'max_price_nanos', 'input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens', 'provider_cost_nanos', 'price_nanos', 'image_url', 'image_url_expires_at', 'error_code', 'error_message', 'submit_attempts', 'submission_uncertain_at', 'submitted_at', 'started_at', 'completed_at', 'synced_at'])]
class Generation extends Model
{
    use HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'queued',
        'submit_attempts' => '0',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'string',
            'user_id' => 'integer',
            'provider_id' => 'string',
            'status' => 'string',
            'prompt' => 'string',
            'size' => 'string',
            'quality' => 'string',
            'reference_images' => 'array',
            'markup_bps' => 'integer',
            'estimated_price_nanos' => 'integer',
            'max_price_nanos' => 'integer',
            'input_text_tokens' => 'integer',
            'input_image_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'rates' => 'array',
            'provider_cost_nanos' => 'integer',
            'price_nanos' => 'integer',
            'image_url' => 'string',
            'image_url_expires_at' => 'datetime',
            'error_code' => 'string',
            'error_message' => 'string',
            'submit_attempts' => 'integer',
            'submission_uncertain_at' => 'datetime',
            'submitted_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'synced_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<CreditLedgerEntry, $this>
     */
    public function creditLedgerEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class, 'generation_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
