<?php

namespace App\Http\Controllers;

use App\Models\LessonProgress;
use App\Models\QuestionAttempt;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommunityController extends Controller
{
    public function index(Request $request): View
    {
        $viewer = $request->user();

        abort_unless($viewer->canAccessStudentArea(), 403);

        $term = Str::of((string) $request->query('q', ''))->squish()->substr(0, 80)->value();
        $state = in_array($request->query('uf'), UserProfile::STATES, true) ? (string) $request->query('uf') : '';

        $profiles = UserProfile::query()
            ->where('is_public', true)
            ->with('user:id,name')
            ->when($term !== '', function (Builder $query) use ($term): void {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term).'%';

                $query->where(fn (Builder $query) => $query
                    ->where('username', 'like', $like)
                    ->orWhere('display_name', 'like', $like)
                    ->orWhere('target_exam', 'like', $like)
                    ->orWhere('study_area', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhereHas('user', fn (Builder $query) => $query->where('name', 'like', $like)));
            })
            ->when($state !== '', fn (Builder $query) => $query->where('state', $state))
            ->latest()
            ->paginate(24)
            ->withQueryString();

        $followerCounts = DB::table('user_follows')
            ->whereIn('followed_id', $profiles->pluck('user_id'))
            ->groupBy('followed_id')
            ->pluck(DB::raw('count(*)'), 'followed_id');

        return view('community.index', [
            'profiles' => $profiles,
            'followerCounts' => $followerCounts,
            'term' => $term,
            'state' => $state,
            'states' => UserProfile::STATES,
            'viewerProfile' => $viewer->profile,
            'followingIds' => $viewer->following()->pluck('users.id'),
        ]);
    }

    public function show(Request $request, UserProfile $profile): View
    {
        $viewer = $request->user();

        abort_unless($viewer->canAccessStudentArea(), 403);

        $isOwner = $profile->user_id === $viewer->id;

        abort_unless($profile->is_public || $isOwner || $viewer->isAdmin(), 404);

        $member = $profile->user;
        $member->loadCount(['followers', 'following']);

        return view('community.show', [
            'profile' => $profile,
            'member' => $member,
            'isOwner' => $isOwner,
            'isFollowing' => ! $isOwner && $viewer->isFollowing($member),
            'stats' => $profile->show_stats || $isOwner ? $this->statsFor($member) : null,
        ]);
    }

    public function follow(Request $request, UserProfile $profile): RedirectResponse
    {
        $viewer = $request->user();

        abort_unless($viewer->canAccessStudentArea(), 403);
        abort_unless($profile->is_public, 404);
        abort_if($profile->user_id === $viewer->id, 422);

        $viewer->following()->syncWithoutDetaching([$profile->user_id]);

        return back()->with('status', 'Agora você segue @'.$profile->username.'.');
    }

    public function unfollow(Request $request, UserProfile $profile): RedirectResponse
    {
        $request->user()->following()->detach($profile->user_id);

        return back()->with('status', 'Você deixou de seguir @'.$profile->username.'.');
    }

    /**
     * @return array{lessons_completed: int, questions_answered: int, accuracy: int|null}
     */
    protected function statsFor(User $member): array
    {
        $attempts = QuestionAttempt::query()
            ->where('user_id', $member->id)
            ->orderBy('answered_at')
            ->orderBy('id')
            ->get(['question_id', 'is_correct'])
            ->keyBy('question_id');

        $answered = $attempts->count();
        $correct = $attempts->where('is_correct', true)->count();

        return [
            'lessons_completed' => LessonProgress::query()
                ->where('user_id', $member->id)
                ->where('status', 'completed')
                ->count(),
            'questions_answered' => $answered,
            'accuracy' => $answered > 0 ? (int) round(($correct / $answered) * 100) : null,
        ];
    }
}
