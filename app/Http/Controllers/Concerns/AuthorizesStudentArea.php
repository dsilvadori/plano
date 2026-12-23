<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Question;
use App\Models\User;
use Illuminate\Http\Request;

trait AuthorizesStudentArea
{
    protected function student(Request $request): User
    {
        abort_unless($request->user()->canAccessStudentArea(), 403);

        return $request->user();
    }

    protected function ensureAvailable(Question $question): void
    {
        abort_unless(Question::query()->available()->whereKey($question->id)->exists(), 404);
    }
}
