<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aula aberta ou questão respondida durante o teste grátis (limites diários).
 */
class CourseTrialUsage extends Model
{
    protected $fillable = ['course_trial_id', 'kind', 'item_id', 'used_on'];

    protected function casts(): array
    {
        return ['used_on' => 'date'];
    }

    public function trial(): BelongsTo
    {
        return $this->belongsTo(CourseTrial::class, 'course_trial_id');
    }
}
