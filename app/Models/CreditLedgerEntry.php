<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Class CreditLedgerEntry
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $type
 * @property int $amount_nanos
 * @property string|null $generation_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property User $user
 * @property Generation $generation
 */
#[Table(
    name: 'credit_ledger_entries',
    key: 'id',
    timestamps: true,
)]
#[Fillable(['id', 'user_id', 'type', 'amount_nanos', 'generation_id'])]
class CreditLedgerEntry extends Model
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
            'user_id' => 'integer',
            'type' => 'string',
            'amount_nanos' => 'integer',
            'generation_id' => 'string',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class, 'generation_id');
    }
}
