<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Class WebhookEvent
 *
 * @property int $id
 * @property string $event_id
 * @property string $type
 * @property string|null $provider_generation_id
 * @property string $payload
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Table(
    name: 'webhook_events',
    key: 'id',
    timestamps: true,
)]
#[Fillable(['id', 'event_id', 'type', 'provider_generation_id'])]
class WebhookEvent extends Model
{
    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'event_id' => 'string',
            'type' => 'string',
            'provider_generation_id' => 'string',
            'payload' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
