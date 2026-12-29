<?php

namespace App\Models;

use App\Notifications\CourseAccessGrantedNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use App\Notifications\SubscriptionActivatedNotification;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password', 'role', 'access_expires_at', 'phone', 'cpf', 'trial_demo', 'tutory_customer_id', 'last_login_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'access_expires_at' => 'datetime',
            'trial_demo' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public static function normalizeEmail(?string $email): string
    {
        return Str::lower(trim((string) $email));
    }

    public static function findByEmail(?string $email): ?self
    {
        $email = self::normalizeEmail($email);

        if ($email === '') {
            return null;
        }

        return self::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->first();
    }

    public static function firstOrNewByEmail(?string $email): self
    {
        return self::findByEmail($email) ?? new self(['email' => self::normalizeEmail($email)]);
    }

    public function setEmailAttribute(?string $email): void
    {
        $this->attributes['email'] = self::normalizeEmail($email);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Professores só entram no painel próprio, que tem apenas os simulados deles.
        return $this->isAdmin() || ($panel->getId() === 'professor' && $this->isTeacher());
    }

    public function isTeacher(): bool
    {
        return $this->role === 'teacher';
    }

    /** Página inicial conforme o perfil. */
    public function homeUrl(): string
    {
        return match (true) {
            $this->isAdmin() => '/admin',
            $this->isTeacher() => '/professor',
            default => route('dashboard'),
        };
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isStudent(): bool
    {
        return $this->role === 'student';
    }

    public function isSubscriber(): bool
    {
        return $this->role === 'subscriber';
    }

    public function canAccessStudentArea(): bool
    {
        return $this->isAdmin() || $this->isStudent() || $this->isSubscriber();
    }

    public function isTestStudent(): bool
    {
        return $this->email === 'aluno@teste.com';
    }

    /**
     * Assinante com prazo em dia (ou sem prazo definido pelo admin).
     */
    public function hasActiveSubscription(): bool
    {
        return $this->isSubscriber()
            && ($this->access_expires_at === null || $this->access_expires_at->isFuture());
    }

    public function subscriptionExpired(): bool
    {
        return $this->isSubscriber() && ! $this->hasActiveSubscription();
    }

    /**
     * Renova a assinatura até $until (padrão: 1 ano a partir de agora), sem encurtar o prazo atual.
     * Quem acabou de virar assinante sempre recebe o prazo; um assinante que o admin
     * deixou sem prazo continua sem prazo.
     */
    public function renewSubscriberAccess(bool $wasSubscriber, ?Carbon $until = null): void
    {
        if ($wasSubscriber && $this->access_expires_at === null) {
            return;
        }

        $renewed = $until ?? StudentCourse::defaultExpiration();

        if ($this->access_expires_at === null || $renewed->greaterThan($this->access_expires_at)) {
            $this->forceFill(['access_expires_at' => $renewed])->save();
        }
    }

    /** Assinante sem prazo: comprou a vitalícia ou o admin deixou a validade em branco. */
    public function hasLifetimeSubscription(): bool
    {
        return $this->isSubscriber() && $this->access_expires_at === null;
    }

    /**
     * Cursos do aluno cujo prazo de acesso já venceu.
     *
     * @return Collection<int, Course>
     */
    public function expiredCourses(): Collection
    {
        return $this->courses()
            ->whereNotNull('student_courses.expires_at')
            ->where('student_courses.expires_at', '<=', now())
            ->orderBy('courses.name')
            ->get(['courses.id', 'courses.name', 'courses.slug']);
    }

    /**
     * Cursos que o usuário pode acessar agora. Por padrão inclui o curso em teste grátis;
     * passe false para considerar só acesso pago/liberado (matrícula, assinatura, admin).
     */
    public function availableCoursesQuery(bool $includeTrial = true): Builder
    {
        if ($this->isAdmin() || $this->hasActiveSubscription()) {
            return Course::query()
                ->where('is_active', true);
        }

        $linkedCourses = $this->activeCourses()
            ->select(['courses.id', 'courses.name', 'courses.slug', 'courses.tutory_product_id', 'courses.combo_name'])
            ->get();

        $linkedCourseIds = $linkedCourses->pluck('id')->all();
        $linkedProductIds = $linkedCourses->pluck('tutory_product_id')->filter()->unique()->values()->all();
        $linkedNames = $linkedCourses->pluck('name')->filter()->unique()->values()->all();
        $linkedSlugs = $linkedCourses->pluck('slug')->filter()->unique()->values()->all();
        $linkedComboNames = $linkedCourses->pluck('combo_name')->filter()->unique()->values()->all();
        $trialCourseId = $includeTrial ? $this->activeTrialCourseId() : null;

        return Course::query()
            ->where('is_active', true)
            ->where(function (Builder $query) use ($linkedCourseIds, $linkedProductIds, $linkedNames, $linkedSlugs, $linkedComboNames, $trialCourseId): void {
                $query->whereHas('studentCourses', fn (Builder $query) => $query
                    ->where('student_courses.user_id', $this->getKey())
                    ->active());

                if ($linkedCourseIds !== []) {
                    $query->orWhereIn('id', $linkedCourseIds);
                }

                if ($linkedProductIds !== []) {
                    $query->orWhereIn('tutory_product_id', $linkedProductIds);
                }

                if ($linkedNames !== []) {
                    $query->orWhereIn('name', $linkedNames);
                }

                if ($linkedSlugs !== []) {
                    $query->orWhereIn('slug', $linkedSlugs);
                }

                if ($linkedComboNames !== []) {
                    $query->orWhereIn('combo_name', $linkedComboNames);
                }

                if ($trialCourseId !== null) {
                    $query->orWhere('id', $trialCourseId);
                }
            });
    }

    public function courseTrial(): HasOne
    {
        // chaperone: o teste já sabe de quem é (conta de demonstração) sem nova consulta.
        return $this->hasOne(CourseTrial::class)->chaperone();
    }

    /**
     * Conta de demonstração: teste grátis sem prazo e que pode trocar de curso.
     */
    public function isTrialDemo(): bool
    {
        return $this->isStudent() && (bool) $this->trial_demo;
    }

    public function hasUsedTrial(): bool
    {
        return $this->courseTrial()->exists();
    }

    public function activeTrialCourseId(): ?int
    {
        $trial = $this->courseTrial;

        return $trial && $trial->course_id && $trial->isActive() ? (int) $trial->course_id : null;
    }

    public function hasPaidAccessToCourse(Course $course): bool
    {
        return $this->availableCoursesQuery(includeTrial: false)
            ->whereKey($course->getKey())
            ->exists();
    }

    /**
     * Verdadeiro quando o único vínculo do usuário com o curso é o teste grátis
     * (ativo ou vencido). Nesse caso os materiais não podem ser baixados.
     */
    public function isTrialOnlyForCourse(Course $course): bool
    {
        if ($this->isAdmin()) {
            return false;
        }

        $trial = $this->courseTrial;

        if (! $trial || (int) $trial->course_id !== (int) $course->getKey()) {
            return false;
        }

        return ! $this->hasPaidAccessToCourse($course);
    }

    public function canDownloadCourseMaterial(Course $course): bool
    {
        return ! $this->isTrialOnlyForCourse($course);
    }

    public function studentCourses(): HasMany
    {
        return $this->hasMany(StudentCourse::class);
    }

    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'student_courses')
            ->using(StudentCourse::class)
            ->withPivot(['id', 'source', 'external_purchase_id', 'expires_at'])
            ->withTimestamps();
    }

    /**
     * Cursos vinculados com prazo de acesso em dia.
     */
    public function activeCourses(): BelongsToMany
    {
        return $this->courses()->where(fn (Builder $query) => $query
            ->whereNull('student_courses.expires_at')
            ->orWhere('student_courses.expires_at', '>', now()));
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    /**
     * Perfil da comunidade, criado na primeira vez com um @usuario sugerido a partir do nome.
     */
    public function communityProfile(): UserProfile
    {
        if ($this->profile) {
            return $this->profile;
        }

        $profile = $this->profile()->create([
            'username' => UserProfile::suggestUsername($this->name, $this->id),
        ]);

        $this->setRelation('profile', $profile);

        return $profile;
    }

    /** Pessoas que este usuário segue. */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'user_follows', 'follower_id', 'followed_id')->withTimestamps();
    }

    /** Pessoas que seguem este usuário. */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'user_follows', 'followed_id', 'follower_id')->withTimestamps();
    }

    public function isFollowing(User $user): bool
    {
        return $this->following()->whereKey($user->getKey())->exists();
    }

    public function studyPlans(): HasMany
    {
        return $this->hasMany(StudyPlan::class);
    }

    public function lessonProgress(): HasMany
    {
        return $this->hasMany(LessonProgress::class);
    }

    public function lessonComments(): HasMany
    {
        return $this->hasMany(LessonComment::class);
    }

    public function sendSetPasswordNotification(string $token): void
    {
        $this->notify(new SetPasswordNotification($token));
    }

    /**
     * @param  Collection<int, Course>  $courses
     */
    public function sendSubscriptionActivatedNotification(): void
    {
        $this->notify(new SubscriptionActivatedNotification);
    }

    public function sendCourseAccessGrantedNotification(Collection $courses): void
    {
        $this->notify(new CourseAccessGrantedNotification($courses));
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
