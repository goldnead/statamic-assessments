<?php

/*
 * Stands in for `goldnead/statamic-coaching`, which this addon does not
 * require. Only what the bridge touches: the event, and the way from a session
 * to its purchase and its student. Real Eloquent models on two small tables,
 * so the bridge's queries run as queries.
 */

namespace Goldnead\Coaching\Models {
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\BelongsTo;

    if (! class_exists(CoachingStudent::class)) {
        class CoachingStudent extends Model
        {
            public $timestamps = false;

            protected $table = 'coaching_students';

            protected $guarded = [];

            /** The login's address first, as in the real addon. */
            public function recipientEmail(): ?string
            {
                return $this->user_email ?: $this->email;
            }
        }

        class CoachingPackagePurchase extends Model
        {
            public $timestamps = false;

            protected $table = 'coaching_package_purchases';

            protected $guarded = [];

            public function student(): BelongsTo
            {
                return $this->belongsTo(CoachingStudent::class, 'student_id');
            }
        }

        class CoachingSession extends Model
        {
            protected $guarded = [];

            public function packagePurchase(): BelongsTo
            {
                return $this->belongsTo(CoachingPackagePurchase::class, 'package_purchase_id');
            }
        }
    }
}

namespace Goldnead\Coaching\Events {
    use Goldnead\Coaching\Models\CoachingSession;

    if (! class_exists(SessionCompleted::class)) {
        class SessionCompleted
        {
            public function __construct(public readonly CoachingSession $session) {}
        }
    }
}
