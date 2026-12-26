<?php

namespace Goldnead\Assessments\Models;

use Goldnead\BrandContext\Concerns\HasBrand;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One completed questionnaire.
 *
 * `answers` is keyed by question id: an option index for `single`, a list of
 * option indexes for `multi`, an integer for `scale`. The score and the level
 * are stored, not recomputed: a rule edited later must not rewrite what
 * somebody was told at the time.
 *
 * @property int $id
 * @property int $assessment_id
 * @property int $brand_id
 * @property int|null $invitation_id
 * @property string|null $email
 * @property string|null $name
 * @property array<int|string, mixed> $answers
 * @property list<array{question: string, type: string, answer: string, points: int, quotable?: bool}>|null $answers_readable
 * @property int $score
 * @property string|null $result_key
 * @property int|null $contact_id
 * @property string $visit_token
 * @property string|null $quote_text
 * @property Carbon|null $quote_consent_at
 * @property Carbon|null $quote_revoked_at
 * @property Carbon|null $created_at
 */
class Response extends Model
{
    use HasBrand;

    public const UPDATED_AT = null;

    protected $table = 'assessment_responses';

    protected $guarded = [];

    protected $casts = [
        'answers' => 'array',
        'answers_readable' => 'array',
        'score' => 'integer',
        'quote_consent_at' => 'datetime',
        'quote_revoked_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * Only answers whose permission to quote was given and not taken back.
     *
     * @param  Builder<Response>  $query
     */
    public function scopeQuotable(Builder $query): void
    {
        $query->whereNotNull('quote_consent_at')->whereNull('quote_revoked_at');
    }

    public function mayBeQuoted(): bool
    {
        return $this->quote_consent_at !== null && $this->quote_revoked_at === null;
    }

    /**
     * The answers the permission covers, from the snapshot: a question marked
     * quotable later does not widen what somebody agreed to. Empty without
     * the permission, so a caller cannot forget to ask.
     *
     * @return list<string>
     */
    public function quotes(): array
    {
        if (! $this->mayBeQuoted()) {
            return [];
        }

        return array_values(array_column(array_filter(
            $this->answers_readable ?? [],
            fn (array $row) => ($row['quotable'] ?? false) && $row['answer'] !== ''
        ), 'answer'));
    }

    /** @return BelongsTo<Invitation, $this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class, 'invitation_id');
    }

    /** @return BelongsTo<Assessment, $this> */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class, 'assessment_id');
    }

    /** @return array{key: string, label: string, text: string|null, redirect: string|null}|null */
    public function level(): ?array
    {
        if ($this->result_key === null) {
            return null;
        }

        return $this->assessment?->levels()->byKey($this->result_key);
    }

    public function resultLabel(): ?string
    {
        return $this->level()['label'] ?? null;
    }
}
