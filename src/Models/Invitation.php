<?php

namespace Goldnead\Assessments\Models;

use Goldnead\BrandContext\Concerns\HasBrand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One request to answer an assessment, about one thing (`reference`).
 *
 * With an address it is personal: answered once, by that person. Without one
 * it is a link for a group, a workshop for example, and takes many answers.
 *
 * @property int $id
 * @property int $assessment_id
 * @property int $brand_id
 * @property string $reference
 * @property string|null $label
 * @property string|null $email
 * @property string|null $name
 * @property string $token
 * @property Carbon|null $answered_at
 * @property Carbon|null $created_at
 * @property-read Assessment|null $assessment
 * @property-read int|null $responses_count
 */
class Invitation extends Model
{
    use HasBrand;

    public const UPDATED_AT = null;

    protected $table = 'assessment_invitations';

    protected $guarded = [];

    protected $casts = [
        'answered_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<Assessment, $this> */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class, 'assessment_id');
    }

    /** @return HasMany<Response, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(Response::class, 'invitation_id');
    }

    public function isPersonal(): bool
    {
        return $this->email !== null;
    }

    /**
     * Forget the request and what came back on it.
     *
     * The mark that this package was asked about goes too. Somebody who does
     * not want to be asked again belongs on the opt-out list.
     */
    public function erase(): void
    {
        DB::transaction(function (): void {
            $this->responses()->delete();
            $this->delete();
        });
    }

    public function url(): string
    {
        return route('assessments.show', [$this->assessment->handle, 'i' => $this->token]);
    }
}
