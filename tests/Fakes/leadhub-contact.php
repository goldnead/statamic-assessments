<?php

/*
 * Stands in for LeadHub's contact model: the columns the opt-out check reads,
 * on the sibling's real table name.
 */

namespace Goldnead\Leadhub\Models;

use Illuminate\Database\Eloquent\Model;

if (! class_exists(Contact::class)) {
    class Contact extends Model
    {
        public $timestamps = false;

        protected $table = 'leadhub_contacts';

        protected $guarded = [];

        protected $casts = ['do_not_contact' => 'boolean'];
    }
}
