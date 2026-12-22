<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Models\StudyPlan;
use App\Models\StudyPlanItem;
use App\Models\StudyTrack;
use App\Models\User;
use App\Support\LessonTitleNormalizer;
use App\Support\StudyTime;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StudyPlanGenerator
{
    protected const POST_THEORY_RESERVE_WEEKS = 2;

    protected const REVIEW_SUBJECTS_PER_DAY = 2;

    protected array $publishedReadyCourseIds = [];

    /** Matérias estudadas em ordem de estudo, usadas para rodiziar revisões e questões. */
    protected array $reserveStudiedModules = [];

    /** Matérias com teoria no dia atual da geração. */
    protected array $reserveDayModules = [];

    /** Assuntos (trilhas) estudados no dia atual, por matéria. */
    protected array $reserveDayTopics = [];

    protected int $reserveRotationCursor = 0;

    public function generate(
        User $user,
        Course $course,
        ?StudyTrack $studyTrack,
        ?string $examDate,
        string $startDate,
        array $availableDays,
        array $availableMinutesByDay,
        string $intensity,
    ): StudyPlan {
        return DB::transaction(function () use ($user, $course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity) {
            $payload = $this->buildPlanPayload($course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity);

            $user->studyPlans()
                ->where('status', 'active')
                ->where('course_id', $course->id)
                ->update(['status' => 'archived']);

            $plan = StudyPlan::create(array_merge($payload['attributes'], [
                'user_id' => $user->id,
            ]));

            $this->generateItems(
                $plan,
                $payload['modules'],
                $payload['start'],
                $payload['exam'],
                $availableDays,
                $availableMinutesByDay,
                $intensity,
            );
            $this->syncPublishedLessonsForPlan($plan);

            return $plan->fresh(['items.courseModule', 'course', 'studyTrack', 'user']);
        });
    }

    public function regenerate(
        StudyPlan $studyPlan,
        Course $course,
        ?StudyTrack $studyTrack,
        ?string $examDate,
        string $startDate,
        array $availableDays,
        array $availableMinutesByDay,
        string $intensity,
    ): StudyPlan {
        return DB::transaction(function () use ($studyPlan, $course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity) {
            $studyPlan->loadMissing(['course', 'studyTrack', 'user', 'items.courseModule']);

            if ($studyPlan->items->whereNotNull('completed_at')->isNotEmpty()) {
                return $this->regeneratePreservingProgress(
                    $studyPlan,
                    $course,
                    $studyTrack,
                    $examDate,
                    $startDate,
                    $availableDays,
                    $availableMinutesByDay,
                    $intensity,
                );
            }

            $payload = $this->buildPlanPayload($course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity);

            $studyPlan->user
                ->studyPlans()
                ->where('status', 'active')
                ->where('course_id', $course->id)
                ->whereKeyNot($studyPlan->id)
                ->update(['status' => 'archived']);

            $studyPlan->items()->delete();
            $studyPlan->fill($payload['attributes']);
            $studyPlan->save();

            $this->generateItems(
                $studyPlan,
                $payload['modules'],
                $payload['start'],
                $payload['exam'],
                $availableDays,
                $availableMinutesByDay,
                $intensity,
            );
            $this->syncPublishedLessonsForPlan($studyPlan);

            return $studyPlan->fresh(['items.courseModule', 'course', 'studyTrack', 'user']);
        });
    }

    public function regenerateFromDate(
        StudyPlan $studyPlan,
        Course $course,
        ?StudyTrack $studyTrack,
        ?string $examDate,
        string $startDate,
        array $availableDays,
        array $availableMinutesByDay,
        string $intensity,
        string $regenerateFromDate,
        bool $reloadItems = true,
        ?string $replaceRemovedModulesFromDate = null,
    ): StudyPlan {
        return DB::transaction(function () use ($studyPlan, $course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity, $regenerateFromDate, $reloadItems, $replaceRemovedModulesFromDate) {
            $studyPlan->loadMissing(['course', 'studyTrack', 'user']);

            $payload = $this->buildPlanPayload($course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity);
            $modules = $payload['modules'];
            $moduleIds = $modules->pluck('id')->all();
            $cutoff = Carbon::parse($regenerateFromDate)->startOfDay();

            if (filled($replaceRemovedModulesFromDate)) {
                $replaceCutoff = Carbon::parse($replaceRemovedModulesFromDate)->startOfDay();

                if ($replaceCutoff->lt($cutoff)) {
                    $this->replaceRemovedModuleItemsBeforeCutoff($studyPlan, $modules, $replaceCutoff, $cutoff);
                }
            }

            $this->syncPublishedLessonsForPlan($studyPlan);

            $preservedItems = $studyPlan->items()
                ->where(function ($query) use ($cutoff) {
                    $query
                        ->whereDate('scheduled_date', '<', $cutoff->toDateString())
                        ->orWhereNotNull('completed_at');
                })
                ->with(['courseModule', 'lessons'])
                ->get()
                ->values();

            $preservedMinutesByModule = $preservedItems
                ->filter(fn (StudyPlanItem $item): bool => $this->isTheoryItem($item) && filled($item->course_module_id) && in_array($item->course_module_id, $moduleIds, true))
                ->groupBy('course_module_id')
                ->map(fn (Collection $items): int => (int) $items->sum('estimated_minutes'))
                ->all();

            $remainingByModule = $this->remainingMinutesByModule($modules, $preservedMinutesByModule);
            $consumedLessonIdsByModule = $this->consumedLessonIdsByModule($preservedItems, $moduleIds);

            $studyPlan->user
                ->studyPlans()
                ->where('status', 'active')
                ->where('course_id', $course->id)
                ->whereKeyNot($studyPlan->id)
                ->update(['status' => 'archived']);

            $studyPlan->items()
                ->whereDate('scheduled_date', '>=', $cutoff->toDateString())
                ->whereNull('completed_at')
                ->delete();

            $studyPlan->fill($payload['attributes']);
            $studyPlan->save();

            $completedModules = $preservedItems
                ->filter(fn (StudyPlanItem $item): bool => $this->isTheoryItem($item) && in_array($item->course_module_id, $moduleIds, true))
                ->sortBy([
                    ['scheduled_date', 'asc'],
                    ['sort_order', 'asc'],
                    ['id', 'asc'],
                ])
                ->map(fn (StudyPlanItem $item): ?string => $item->courseModule?->name)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($cutoff->lte($payload['exam'])) {
                $this->generateItems(
                    $studyPlan,
                    $modules,
                    $cutoff,
                    $payload['exam'],
                    $availableDays,
                    $availableMinutesByDay,
                    $intensity,
                    $payload['start'],
                    $remainingByModule,
                    $completedModules,
                    ((int) $studyPlan->items()->max('sort_order')) + 1,
                    $consumedLessonIdsByModule,
                );
            }

            $this->syncPublishedLessonsForPlan($studyPlan);

            return $reloadItems
                ? $studyPlan->fresh(['items.courseModule', 'course', 'studyTrack', 'user'])
                : $studyPlan->fresh(['course', 'studyTrack', 'user']);
        });
    }

    protected function regeneratePreservingProgress(
        StudyPlan $studyPlan,
        Course $course,
        ?StudyTrack $studyTrack,
        ?string $examDate,
        string $startDate,
        array $availableDays,
        array $availableMinutesByDay,
        string $intensity,
    ): StudyPlan {
        $payload = $this->buildPlanPayload($course, $studyTrack, $examDate, $startDate, $availableDays, $availableMinutesByDay, $intensity);
        $modules = $payload['modules'];
        $completedItems = $studyPlan->items->whereNotNull('completed_at')->values();
        $completedMinutesByModule = $completedItems
            ->filter(fn ($item) => $this->isTheoryItem($item) && filled($item->course_module_id))
            ->groupBy('course_module_id')
            ->map(fn (Collection $items) => (int) $items->sum('estimated_minutes'))
            ->all();

        $remainingByModule = $this->remainingMinutesByModule($modules, $completedMinutesByModule);

        $studyPlan->user
            ->studyPlans()
            ->where('status', 'active')
            ->where('course_id', $course->id)
            ->whereKeyNot($studyPlan->id)
            ->update(['status' => 'archived']);

        $studyPlan->items()->whereNull('completed_at')->delete();
        $studyPlan->fill($payload['attributes']);
        $studyPlan->save();

        $completedModules = $completedItems
            ->filter(fn ($item) => $this->isTheoryItem($item))
            ->sortBy([
                ['scheduled_date', 'asc'],
                ['sort_order', 'asc'],
                ['id', 'asc'],
            ])
            ->map(fn ($item) => $item->courseModule?->name)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (array_sum($remainingByModule) > 0) {
            $generationStart = Carbon::parse($startDate)->startOfDay()->max(now()->startOfDay());

            $this->generateItems(
                $studyPlan,
                $modules,
                $generationStart,
                $payload['exam'],
                $availableDays,
                $availableMinutesByDay,
                $intensity,
                $payload['start'],
                $remainingByModule,
                $completedModules,
                ((int) $studyPlan->items()->max('sort_order')) + 1,
            );
            $this->syncPublishedLessonsForPlan($studyPlan);
        }

        return $studyPlan->fresh(['items.courseModule', 'course', 'studyTrack', 'user']);
    }

    protected function replaceRemovedModuleItemsBeforeCutoff(StudyPlan $studyPlan, Collection $modules, Carbon $from, Carbon $until): void
    {
        $moduleIds = $modules->pluck('id')->all();

        if ($moduleIds === []) {
            $this->convertRemovedModuleItemsToReserve($studyPlan, $from, $until);

            return;
        }

        $removedItems = $studyPlan->items()
            ->whereDate('scheduled_date', '>=', $from->toDateString())
            ->whereDate('scheduled_date', '<', $until->toDateString())
            ->whereNull('completed_at')
            ->where(function ($query) use ($moduleIds): void {
                $query
                    ->where(function ($query) use ($moduleIds): void {
                        $query
                            ->whereNotNull('course_module_id')
                            ->whereNotIn('course_module_id', $moduleIds);
                    })
                    ->orWhere(function ($query): void {
                        $query
                            ->whereNull('course_module_id')
                            ->whereIn('type', ['basic', 'specific', 'complementary']);
                    });
            })
            ->orderBy('scheduled_date')
            ->orderBy('sort_order')
            ->get();

        if ($removedItems->isEmpty()) {
            return;
        }

        $scheduledMinutesByModule = $studyPlan->items()
            ->whereDate('scheduled_date', '<', $until->toDateString())
            ->whereIn('course_module_id', $moduleIds)
            ->selectRaw('course_module_id, sum(estimated_minutes) as minutes')
            ->groupBy('course_module_id')
            ->pluck('minutes', 'course_module_id')
            ->map(fn ($minutes): int => (int) $minutes)
            ->all();
        $remainingByModule = $this->remainingMinutesByModule($modules, $scheduledMinutesByModule);
        $orderedModules = $this->sortModulesForPlanning($modules);
        $reserveIndex = 0;

        foreach ($removedItems as $item) {
            $plannedMinutes = max(15, (int) $item->estimated_minutes);
            $blockNumber = $this->blockNumberFromItem($item);
            $replacementModule = $orderedModules->first(fn (CourseModule $module): bool => ($remainingByModule[$module->id] ?? 0) > 0);

            if ($replacementModule) {
                $type = $this->normalizeModuleType($replacementModule->type);
                $lessonNames = collect($replacementModule->planning_lessons)
                    ->pluck('name')
                    ->filter()
                    ->take(2)
                    ->values()
                    ->all();

                $item->forceFill([
                    'course_module_id' => $replacementModule->id,
                    'title' => $this->makeItemTitle($type, $replacementModule->name, $blockNumber),
                    'description' => $this->makeItemDescription($type, $replacementModule->name, (string) $item->day_of_week, $plannedMinutes, $lessonNames),
                    'type' => $type,
                    'estimated_minutes' => $plannedMinutes,
                ])->save();

                $remainingByModule[$replacementModule->id] = max(0, (int) ($remainingByModule[$replacementModule->id] ?? 0) - $plannedMinutes);

                continue;
            }

            $type = $reserveIndex % 2 === 0 ? 'questions' : 'review';
            $reserveIndex++;

            $item->forceFill([
                'course_module_id' => null,
                'title' => $type === 'questions'
                    ? 'Bloco '.$blockNumber.' · Questões'
                    : 'Bloco '.$blockNumber.' · Revisão',
                'description' => $type === 'questions'
                    ? 'Reserva de até '.$plannedMinutes.' minutos para resolver questões e manter a prática sem alterar o progresso já feito.'
                    : 'Reserva de até '.$plannedMinutes.' minutos para revisar pontos importantes sem alterar o progresso já feito.',
                'type' => $type,
                'estimated_minutes' => $plannedMinutes,
            ])->save();
        }
    }

    protected function convertRemovedModuleItemsToReserve(StudyPlan $studyPlan, Carbon $from, Carbon $until): void
    {
        $items = $studyPlan->items()
            ->whereDate('scheduled_date', '>=', $from->toDateString())
            ->whereDate('scheduled_date', '<', $until->toDateString())
            ->whereNull('completed_at')
            ->where(function ($query): void {
                $query
                    ->whereNotNull('course_module_id')
                    ->orWhereIn('type', ['basic', 'specific', 'complementary']);
            })
            ->orderBy('scheduled_date')
            ->orderBy('sort_order')
            ->get();
        $reserveIndex = 0;

        foreach ($items as $item) {
            $plannedMinutes = max(15, (int) $item->estimated_minutes);
            $blockNumber = $this->blockNumberFromItem($item);
            $type = $reserveIndex % 2 === 0 ? 'questions' : 'review';
            $reserveIndex++;

            $item->forceFill([
                'course_module_id' => null,
                'title' => $type === 'questions'
                    ? 'Bloco '.$blockNumber.' · Questões'
                    : 'Bloco '.$blockNumber.' · Revisão',
                'description' => $type === 'questions'
                    ? 'Reserva de até '.$plannedMinutes.' minutos para resolver questões e manter a prática sem alterar o progresso já feito.'
                    : 'Reserva de até '.$plannedMinutes.' minutos para revisar pontos importantes sem alterar o progresso já feito.',
                'type' => $type,
                'estimated_minutes' => $plannedMinutes,
            ])->save();
        }
    }

    protected function blockNumberFromItem(StudyPlanItem $item): int
    {
        if (preg_match('/Bloco\s+(\d+)/i', (string) $item->title, $matches)) {
            return max(1, (int) $matches[1]);
        }

        return max(1, (int) $item->sort_order);
    }

    public function smartRebalance(StudyPlan $studyPlan): StudyPlan
    {
        return DB::transaction(function () use ($studyPlan) {
            $studyPlan->loadMissing(['course', 'studyTrack', 'user', 'items.courseModule']);

            $today = now()->startOfDay();
            $availableDays = $studyPlan->available_days ?? [];
            $availableMinutesByDay = $studyPlan->available_minutes_by_day ?? [];
            $modules = $this->resolveModules($studyPlan->course, $studyPlan->studyTrack);
            $completedItems = $studyPlan->items->whereNotNull('completed_at')->values();
            $completedMinutesByModule = $completedItems
                ->filter(fn ($item) => filled($item->course_module_id))
                ->groupBy('course_module_id')
                ->map(fn (Collection $items) => (int) $items->sum('estimated_minutes'))
                ->all();

            $remainingByModule = $this->remainingMinutesByModule($modules, $completedMinutesByModule);

            $remainingRequiredMinutes = array_sum($remainingByModule);
            $examDate = $studyPlan->exam_date && ($studyPlan->exam_date->isFuture() || $studyPlan->exam_date->isToday())
                ? $studyPlan->exam_date->toDateString()
                : null;
            $exam = $examDate
                ? Carbon::parse($examDate)->startOfDay()
                : $this->estimatePlanEndDate($today, $remainingRequiredMinutes, $availableMinutesByDay);
            $totalAvailableMinutes = $this->calculateAvailableMinutes($today, $exam, $availableDays, $availableMinutesByDay);

            [$viabilityStatus, $viabilityMessage] = $this->resolveViability(
                $totalAvailableMinutes,
                $remainingRequiredMinutes,
                filled($examDate),
                $today,
                $exam,
                $availableDays,
                $availableMinutesByDay,
            );

            $studyPlan->items()->whereNull('completed_at')->delete();

            $studyPlan->forceFill([
                'name' => filled($examDate)
                    ? 'Plano '.Str::title($studyPlan->course->name).' até '.$exam->format('d/m/Y')
                    : 'Plano '.Str::title($studyPlan->course->name).' sem previsão de prova',
                'exam_date' => $exam,
                'exam_date_confirmed' => $studyPlan->exam_date_confirmed,
                'total_available_minutes' => $totalAvailableMinutes,
                'intensity' => $studyPlan->intensity,
                'status' => 'active',
                'viability_status' => $viabilityStatus,
                'viability_message' => $viabilityMessage,
                'generated_at' => now(),
            ])->save();

            $completedModules = $completedItems
                ->map(fn ($item) => $item->courseModule?->name)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($remainingRequiredMinutes > 0) {
                $this->generateItems(
                    $studyPlan,
                    $modules,
                    $today,
                    $exam,
                    $availableDays,
                    $availableMinutesByDay,
                    $studyPlan->intensity,
                    $studyPlan->start_date?->copy()->startOfDay() ?? $today,
                    $remainingByModule,
                    $completedModules,
                    ((int) $studyPlan->items()->max('sort_order')) + 1,
                );
                $this->syncPublishedLessonsForPlan($studyPlan);
            }

            $studyPlan->forceFill([
                'total_required_minutes' => $this->plannedMinutesForModules($modules),
            ])->save();

            return $studyPlan->fresh(['items.courseModule', 'course', 'studyTrack', 'user']);
        });
    }

    public function syncPublishedLessonsForPlan(StudyPlan $studyPlan): StudyPlan
    {
        $studyPlan->loadMissing(['course']);

        if (! $studyPlan->course) {
            return $studyPlan;
        }

        $this->publishReadyLessonsForCourse($studyPlan->course);

        return DB::transaction(function () use ($studyPlan): StudyPlan {
            $lessonIndexes = [];
            $usedLessonIdsByModule = [];
            $courseModules = $this->coursePlanningModules($studyPlan->course);
            $items = $studyPlan->items()
                ->with('courseModule')
                ->orderBy('scheduled_date')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $items->each(function (StudyPlanItem $item) use (&$lessonIndexes, &$usedLessonIdsByModule, $studyPlan, $courseModules): void {
                    $module = $item->courseModule ?: $this->resolveModuleForPlanItem($item, $courseModules);

                    if (! $module || ! in_array($item->type, ['basic', 'specific', 'complementary'], true)) {
                        if ($item->lessons()->exists()) {
                            $item->lessons()->detach();
                        }

                        return;
                    }

                    $this->loadModulePlanningRelations(collect([$module]), $studyPlan->course);
                    $moduleId = (int) $module->id;
                    $usedLessonIdsByModule[$moduleId] ??= [];

                    $lessonNames = $this->lessonNamesFromPlanItemDescription((string) $item->description)
                        ?: $this->lessonNamesForPlanItem($module, $item, $lessonIndexes);

                    if ($lessonNames === []) {
                        return;
                    }

                    $matchedLessons = $this->attachOnlineLessonsToItem(
                        $item,
                        $module,
                        $lessonNames,
                        $this->trackNamesForPlanItem($module, $item),
                        [],
                        $usedLessonIdsByModule[$moduleId],
                    );

                    $usedLessonIdsByModule[$moduleId] = array_values(array_unique([
                        ...$usedLessonIdsByModule[$moduleId],
                        ...$matchedLessons->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                    ]));
                });

            return $studyPlan->withoutRelations()->fresh(['course', 'studyTrack', 'user']);
        });
    }

    public function resolveOnlineLessonsForItem(StudyPlanItem $item, Course $course): Collection
    {
        $item->loadMissing('courseModule.onlineLessons');
        $module = $item->courseModule ?: $this->resolveModuleForPlanItem($item, $this->coursePlanningModules($course));

        if (! $module || ! in_array($item->type, ['basic', 'specific', 'complementary'], true)) {
            return collect();
        }

        $this->loadModulePlanningRelations(collect([$module]), $course);

        $lessonIndexes = [];
        $lessonNames = $this->lessonNamesFromPlanItemDescription((string) $item->description)
            ?: $this->lessonNamesForPlanItem($module, $item, $lessonIndexes);

        if ($lessonNames === []) {
            return collect();
        }

        return $this->matchedOnlineLessonsForItem(
            $module,
            $lessonNames,
            $this->trackNamesForPlanItem($module, $item),
        );
    }

    protected function buildPlanPayload(
        Course $course,
        ?StudyTrack $studyTrack,
        ?string $examDate,
        string $startDate,
        array $availableDays,
        array $availableMinutesByDay,
        string $intensity,
    ): array {
        $start = Carbon::parse($startDate)->startOfDay();
        $modules = $this->resolveModules($course, $studyTrack);
        $totalRequiredMinutes = $this->plannedMinutesForModules($modules);
        $exam = $examDate
            ? Carbon::parse($examDate)->startOfDay()
            : $this->estimatePlanEndDate($start, $totalRequiredMinutes, $availableMinutesByDay);
        $totalAvailableMinutes = $this->calculateAvailableMinutes($start, $exam, $availableDays, $availableMinutesByDay);

        [$viabilityStatus, $viabilityMessage] = $this->resolveViability(
            $totalAvailableMinutes,
            $totalRequiredMinutes,
            filled($examDate),
            $start,
            $exam,
            $availableDays,
            $availableMinutesByDay,
        );

        return [
            'modules' => $modules,
            'start' => $start,
            'exam' => $exam,
            'attributes' => [
                'course_id' => $course->id,
                'study_track_id' => $studyTrack?->id,
                'name' => filled($examDate)
                    ? 'Plano '.Str::title($course->name).' até '.$exam->format('d/m/Y')
                    : 'Plano '.Str::title($course->name).' sem previsão de prova',
                'exam_date' => $exam,
                'exam_date_confirmed' => filled($examDate),
                'start_date' => $start,
                'available_days' => array_values($availableDays),
                'available_minutes_by_day' => $availableMinutesByDay,
                'total_available_minutes' => $totalAvailableMinutes,
                'total_required_minutes' => $totalRequiredMinutes,
                'intensity' => $intensity,
                'status' => 'active',
                'viability_status' => $viabilityStatus,
                'viability_message' => $viabilityMessage,
                'generated_at' => now(),
            ],
        ];
    }

    protected function resolveModules(Course $course, ?StudyTrack $studyTrack): Collection
    {
        if ($studyTrack) {
            $modules = $studyTrack->modules()
                ->where('course_modules.is_active', true)
                ->get()
                ->reject(fn (CourseModule $module) => $this->shouldSkipModule($module))
                ->sortBy(fn (CourseModule $module) => $this->modulePlanningOrder($module))
                ->values();

            return $this->loadModulePlanningRelations($modules, $course);
        }

        $pivotModules = $course->modules()
            ->where('course_modules.is_active', true)
            ->get();

        $legacyModules = CourseModule::query()
            ->where('course_id', $course->id)
            ->where('is_active', true)
            ->get();

        $modules = $pivotModules
            ->concat($legacyModules)
            ->unique('id')
            ->reject(fn (CourseModule $module) => $this->shouldSkipModule($module))
            ->sortBy(fn (CourseModule $module) => $this->modulePlanningOrder($module))
            ->values();

        return $this->loadModulePlanningRelations($modules, $course);
    }

    protected function loadModulePlanningRelations(Collection $modules, Course $course): Collection
    {
        $modules->each(function (CourseModule $module) use ($course): void {
            $courseScopedOnlineLessons = $module->onlineLessonsForCourseQuery($course)
                ->select([
                    'lessons.id',
                    'lessons.course_id',
                    'lessons.course_module_id',
                    'lessons.course_module_track_id',
                    'lessons.title',
                    'lessons.duration_seconds',
                    'lessons.status',
                    'lessons.sort_order',
                    'course_lesson_scope.sort_order as course_scope_sort_order',
                ])
                ->get();

            $module->setRelation('onlineLessons', $courseScopedOnlineLessons->isNotEmpty()
                ? $courseScopedOnlineLessons
                : $module->onlineLessons()
                    ->select([
                        'lessons.id',
                        'lessons.course_id',
                        'lessons.course_module_id',
                        'lessons.course_module_track_id',
                        'lessons.title',
                        'lessons.duration_seconds',
                        'lessons.status',
                        'lessons.sort_order',
                    ])
                    ->get());

            $tracks = $module->tracks()
                ->where('status', 'published')
                ->where(function ($query) use ($course): void {
                    $query
                        ->whereDoesntHave('courses')
                        ->orWhereHas('courses', fn ($query) => $query->whereKey($course->id));
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            $tracks->each(function ($track) use ($course): void {
                $scopedLessons = $track->lessons()
                    ->select([
                        'lessons.id',
                        'lessons.course_id',
                        'lessons.course_module_id',
                        'lessons.course_module_track_id',
                        'lessons.title',
                        'lessons.duration_seconds',
                        'lessons.status',
                        'lessons.sort_order',
                    ])
                    ->join('course_module_track_lesson_course as course_lesson_scope', function ($join) use ($course): void {
                        $join->on('course_lesson_scope.lesson_id', '=', 'lessons.id')
                            ->where('course_lesson_scope.course_id', '=', $course->id);
                    })
                    ->whereColumn('course_lesson_scope.course_module_track_id', 'course_module_track_lessons.course_module_track_id')
                    ->where('course_lesson_scope.status', 'published')
                    ->where('lessons.status', '!=', 'archived')
                    ->orderBy('course_lesson_scope.sort_order')
                    ->orderBy('lessons.sort_order')
                    ->orderBy('lessons.title')
                    ->get();

                $track->setRelation('lessons', $scopedLessons->isNotEmpty()
                    ? $scopedLessons
                    : $track->lessons()
                        ->select([
                            'lessons.id',
                            'lessons.course_id',
                            'lessons.course_module_id',
                            'lessons.course_module_track_id',
                            'lessons.title',
                            'lessons.duration_seconds',
                            'lessons.status',
                            'lessons.sort_order',
                        ])
                        ->where('lessons.status', '!=', 'archived')
                        ->get());
            });

            $module->setRelation('tracks', $tracks);
        });

        return $modules;
    }

    protected function sortModulesForPlanning(Collection $modules): Collection
    {
        return $modules
            ->sortBy(fn (CourseModule $module) => $this->modulePlanningOrder($module))
            ->values();
    }

    protected function modulePlanningOrder(CourseModule $module): int
    {
        return (int) ($module->pivot?->sort_order ?? $module->sort_order);
    }

    protected function shouldSkipModule(CourseModule $module): bool
    {
        return $module->shouldBeExcludedFromStudyPlan();
    }

    protected function calculateAvailableMinutes(Carbon $start, Carbon $exam, array $availableDays, array $availableMinutesByDay): int
    {
        $total = 0;

        for ($date = $start->copy(); $date->lte($exam); $date->addDay()) {
            $dayKey = strtolower($date->englishDayOfWeek);

            if (in_array($dayKey, $availableDays, true)) {
                $total += (int) ($availableMinutesByDay[$dayKey] ?? 0);
            }
        }

        return $total;
    }

    protected function availableMinutesAfter(Carbon $date, Carbon $exam, array $availableDays, array $availableMinutesByDay): int
    {
        $total = 0;

        for ($cursor = $date->copy()->addDay(); $cursor->lte($exam); $cursor->addDay()) {
            $dayKey = strtolower($cursor->englishDayOfWeek);

            if (in_array($dayKey, $availableDays, true)) {
                $total += (int) ($availableMinutesByDay[$dayKey] ?? 0);
            }
        }

        return $total;
    }

    protected function remainingTheoryMinutes(Collection $theoryModules, array $remainingByModule): int
    {
        return (int) $theoryModules
            ->sum(fn (CourseModule $module): int => max(0, (int) ($remainingByModule[$module->id] ?? 0)));
    }

    protected function remainingMinutesByModule(Collection $modules, array $scheduledMinutesByModule = []): array
    {
        return $modules
            ->mapWithKeys(fn (CourseModule $module): array => [
                $module->id => max(0, $this->plannedMinutesForModule($module) - (int) ($scheduledMinutesByModule[$module->id] ?? 0)),
            ])
            ->all();
    }

    protected function plannedMinutesForModules(Collection $modules): int
    {
        return (int) $modules->sum(fn (CourseModule $module): int => $this->plannedMinutesForModule($module));
    }

    protected function plannedMinutesForModule(CourseModule $module): int
    {
        $lessonMinutes = collect($this->planningLessonsForModule($module))
            ->sum(fn (array $lesson): int => max(0, (int) ($lesson['minutes'] ?? 0)));

        return $lessonMinutes > 0 ? (int) $lessonMinutes : max(0, (int) $module->workload_minutes);
    }

    protected function resolveViability(
        int $available,
        int $required,
        bool $hasExamDate,
        ?Carbon $start = null,
        ?Carbon $exam = null,
        array $availableDays = [],
        array $availableMinutesByDay = [],
    ): array {
        if (! $hasExamDate) {
            return ['good', 'Plano criado sem data de prova definida. Distribuímos o ciclo com foco em constância, revisão e questões até você informar a prova.'];
        }

        $effectiveAvailable = $hasExamDate
            ? $this->calculateEffectiveTheoryMinutes($start, $exam, $availableDays, $availableMinutesByDay)
            : $available;
        $minimumDailyGuidance = $this->buildMinimumDailyGuidance($required, $start, $exam, $availableDays);
        $postTheoryGuidance = $this->buildPostTheoryGuidance($available, $required, $availableMinutesByDay);
        $isCloseExam = $start && $exam ? $start->diffInDays($exam) <= 21 : false;

        if ($required === 0 || $effectiveAvailable >= $required) {
            $message = 'Plano viável. Seu tempo disponível cobre a carga necessária até a prova.';

            if ($isCloseExam && $minimumDailyGuidance) {
                $message .= ' '.$minimumDailyGuidance;
            }

            if ($postTheoryGuidance) {
                $message .= ' '.$postTheoryGuidance;
            }

            return ['good', $message];
        }

        if ($effectiveAvailable >= (int) round($required * 0.75)) {
            $message = 'Plano apertado. Há espaço para avançar, mas será importante manter constância e priorizar o essencial.';

            if ($minimumDailyGuidance) {
                $message .= ' '.$minimumDailyGuidance;
            }

            return ['warning', $message];
        }

        $message = 'Plano crítico. O tempo disponível não cobre a carga prevista considerando as reservas obrigatórias de revisão e questões.';

        if ($minimumDailyGuidance) {
            $message .= ' '.$minimumDailyGuidance;
        }

        return ['critical', $message];
    }

    protected function buildPostTheoryGuidance(int $availableMinutes, int $requiredMinutes, array $availableMinutesByDay): ?string
    {
        $weeklyMinutes = array_sum($availableMinutesByDay);

        if ($weeklyMinutes <= 0) {
            return null;
        }

        if ($availableMinutes <= ($requiredMinutes + ($weeklyMinutes * self::POST_THEORY_RESERVE_WEEKS))) {
            return null;
        }

        return 'Depois do conteúdo, o plano limita revisão e questões a duas semanas; até a prova, priorize simulados, correção dos erros e aulas ao vivo.';
    }

    protected function buildMinimumDailyGuidance(int $requiredMinutes, ?Carbon $start, ?Carbon $exam, array $availableDays): ?string
    {
        if (! $start || ! $exam || $requiredMinutes <= 0 || $availableDays === []) {
            return null;
        }

        $studyDaysUntilExam = $this->countStudyDaysUntilExam($start, $exam, $availableDays);

        if ($studyDaysUntilExam === 0) {
            return null;
        }

        $minimumDailyMinutes = $this->minimumDailyMinutesIncludingReserve($requiredMinutes, $studyDaysUntilExam);
        $daysPerWeek = count(array_unique($availableDays));

        if ($minimumDailyMinutes === null || $minimumDailyMinutes > 480) {
            return 'Mesmo estudando 8h por dia nos dias marcados, a carga completa não cabe até a prova. Se possível, aumente os dias disponíveis ou reduza o escopo de prioridade.';
        }

        return 'Para cumprir 100% da carga até a prova, mantenha pelo menos '
            .StudyTime::formatMinutes($minimumDailyMinutes)
            .' por dia, já considerando as reservas de revisão e questões, nos '
            .$daysPerWeek
            .' dia(s) de estudo que você marcou por semana.';
    }

    protected function minimumDailyMinutesIncludingReserve(int $requiredMinutes, int $studyDays): ?int
    {
        for ($minutes = 30; $minutes <= 480; $minutes += 15) {
            $effectiveTheoryMinutes = max(0, $minutes - $this->resolveReserveMinutes('', $minutes, 0));

            if (($effectiveTheoryMinutes * $studyDays) >= $requiredMinutes) {
                return $minutes;
            }
        }

        return null;
    }

    protected function calculateEffectiveTheoryMinutes(Carbon $start, Carbon $exam, array $availableDays, array $availableMinutesByDay): int
    {
        $total = 0;

        for ($date = $start->copy(); $date->lte($exam); $date->addDay()) {
            $dayKey = strtolower($date->englishDayOfWeek);

            if (! in_array($dayKey, $availableDays, true)) {
                continue;
            }

            $minutes = (int) ($availableMinutesByDay[$dayKey] ?? 0);
            $total += max(0, $minutes - $this->resolveReserveMinutes($dayKey, $minutes, 0));
        }

        return $total;
    }

    protected function countStudyDaysUntilExam(Carbon $start, Carbon $exam, array $availableDays): int
    {
        $total = 0;

        for ($date = $start->copy(); $date->lte($exam); $date->addDay()) {
            if (in_array(strtolower($date->englishDayOfWeek), $availableDays, true)) {
                $total++;
            }
        }

        return $total;
    }

    protected function estimatePlanEndDate(Carbon $start, int $totalRequiredMinutes, array $availableMinutesByDay): Carbon
    {
        $weeklyMinutes = max(60, collect($availableMinutesByDay)->sum(
            fn (int $minutes, string $dayKey): int => max(0, $minutes - $this->resolveReserveMinutes($dayKey, $minutes, 0))
        ));
        $weeksNeeded = (int) ceil(max(1, $totalRequiredMinutes) / $weeklyMinutes);

        return $start
            ->copy()
            ->startOfWeek(CarbonInterface::MONDAY)
            ->addWeeks(max(4, min($weeksNeeded + 8, 104)) - 1)
            ->endOfWeek(CarbonInterface::SUNDAY)
            ->startOfDay();
    }

    protected function generateItems(
        StudyPlan $plan,
        Collection $modules,
        Carbon $start,
        Carbon $exam,
        array $availableDays,
        array $availableMinutesByDay,
        string $intensity,
        ?Carbon $weekReferenceStart = null,
        ?array $remainingByModule = null,
        array $completedModules = [],
        int $initialSortOrder = 1,
        array $consumedLessonIdsByModule = [],
    ): void {
        $orderedModules = $this->sortModulesForPlanning($modules);
        $theoryModules = $orderedModules
            ->filter(fn (CourseModule $module) => in_array($this->normalizeModuleType($module->type), ['basic', 'specific', 'complementary'], true))
            ->values();
        $remainingByModule = $remainingByModule ?? $this->remainingMinutesByModule($modules);
        $lessonStates = $this->buildLessonStates($theoryModules, $remainingByModule, $consumedLessonIdsByModule);
        $typeQueues = $this->buildTheoryQueues($theoryModules);
        $typePointers = collect($typeQueues)->mapWithKeys(fn (Collection $queue, string $type) => [$type => 0])->all();
        $lastSubjectsByType = [];
        $typeRotationIndex = 0;
        $sortOrder = $initialSortOrder;
        $weeklyTheoryScheduled = [];
        $weeklyTheoryMinutes = [];
        $postTheoryReserveWeeks = [];
        $weekReferenceStart = $weekReferenceStart?->copy()->startOfWeek(CarbonInterface::MONDAY) ?? $start->copy()->startOfWeek(CarbonInterface::MONDAY);
        $this->seedReserveRotation($orderedModules, $completedModules);

        for ($date = $start->copy(); $date->lte($exam); $date->addDay()) {
            $dayKey = strtolower($date->englishDayOfWeek);

            if (! in_array($dayKey, $availableDays, true)) {
                continue;
            }

            $this->reserveDayModules = [];
            $this->reserveDayTopics = [];

            $remainingToday = (int) ($availableMinutesByDay[$dayKey] ?? 0);
            if ($remainingToday < 15) {
                continue;
            }

            $dailyAvailableMinutes = $remainingToday;
            $weekNumber = $weekReferenceStart
                ->diffInWeeks($date->copy()->startOfWeek(CarbonInterface::MONDAY)) + 1;
            $blockNumber = 1;
            $hasTheoryAtStartOfDay = $this->hasRemainingTheoryModules($typeQueues, $typePointers, $lessonStates);

            if (! $hasTheoryAtStartOfDay && ! in_array($weekNumber, $postTheoryReserveWeeks, true)) {
                if (count($postTheoryReserveWeeks) >= self::POST_THEORY_RESERVE_WEEKS) {
                    break;
                }

                $postTheoryReserveWeeks[] = $weekNumber;
            }

            $defaultReserveMinutes = $this->resolveReserveMinutes(
                $dayKey,
                $dailyAvailableMinutes,
                (int) ($weeklyTheoryMinutes[$weekNumber] ?? 0),
            );
            $reserveMinutes = $defaultReserveMinutes;

            if ($dayKey === 'saturday') {
                $theoryBudget = $this->hasRemainingTheoryModules($typeQueues, $typePointers, $lessonStates)
                    ? max(0, $remainingToday - $reserveMinutes)
                    : 0;

                if ($theoryBudget <= 0) {
                    $this->createReserveItems(
                        $plan,
                        $date,
                        $weekNumber,
                        $dayKey,
                        min($reserveMinutes, $remainingToday),
                        $blockNumber,
                        $sortOrder,
                        $completedModules,
                        $orderedModules,
                        $remainingByModule,
                        false,
                    );

                    continue;
                }
            }

            $theoryBudget = max(0, $remainingToday - $reserveMinutes);

            $minimumPairTheoryMinutes = $this->minimumDailyPairTheoryMinutes($typeQueues, $typePointers, $lessonStates, $remainingByModule);
            if ($minimumPairTheoryMinutes > $theoryBudget && ($minimumPairTheoryMinutes + $reserveMinutes) <= $remainingToday) {
                $theoryBudget = $minimumPairTheoryMinutes;
            }

            $balancedTheoryBlocks = 0;
            $balancedAllocated = $this->createBalancedDailyTheoryItems(
                $plan,
                $date,
                $weekNumber,
                $dayKey,
                $theoryBudget,
                $blockNumber,
                $sortOrder,
                $typeQueues,
                $typePointers,
                $typeRotationIndex,
                $lastSubjectsByType,
                $lessonStates,
                $remainingByModule,
                $completedModules,
                $balancedTheoryBlocks,
            );

            if ($balancedAllocated > 0) {
                $theoryBudget -= $balancedAllocated;
                $remainingToday -= $balancedAllocated;
                $weeklyTheoryScheduled[$weekNumber] = true;
                $weeklyTheoryMinutes[$weekNumber] = ($weeklyTheoryMinutes[$weekNumber] ?? 0) + $balancedAllocated;
            }

            while ($theoryBudget >= 15 && $this->hasRemainingTheoryModules($typeQueues, $typePointers, $lessonStates)) {
                $allocated = $this->createInterleavedStudyItem(
                    $plan,
                    $date,
                    $weekNumber,
                    $dayKey,
                    $theoryBudget,
                    $blockNumber,
                    $sortOrder,
                    $typeQueues,
                    $typePointers,
                    $typeRotationIndex,
                    $lastSubjectsByType,
                    $lessonStates,
                    $remainingByModule,
                    $completedModules,
                );

                if ($allocated === 0) {
                    break;
                }

                $theoryBudget -= $allocated;
                $remainingToday -= $allocated;
                $weeklyTheoryScheduled[$weekNumber] = true;
                $weeklyTheoryMinutes[$weekNumber] = ($weeklyTheoryMinutes[$weekNumber] ?? 0) + $allocated;
                $blockNumber++;
            }

            if ($dayKey !== 'saturday') {
                $this->createReserveItems(
                    $plan,
                    $date,
                    $weekNumber,
                    $dayKey,
                    min($reserveMinutes, $remainingToday),
                    $blockNumber,
                    $sortOrder,
                    $completedModules,
                    $orderedModules,
                    $remainingByModule,
                    false,
                );
            } else {
                $this->createReserveItems(
                    $plan,
                    $date,
                    $weekNumber,
                    $dayKey,
                    min($reserveMinutes, $remainingToday),
                    $blockNumber,
                    $sortOrder,
                    $completedModules,
                    $orderedModules,
                    $remainingByModule,
                    false,
                );
            }
        }
    }

    protected function createBalancedDailyTheoryItems(
        StudyPlan $plan,
        Carbon $date,
        int $weekNumber,
        string $dayKey,
        int $theoryBudget,
        int &$blockNumber,
        int &$sortOrder,
        array $typeQueues,
        array &$typePointers,
        int &$typeRotationIndex,
        array &$lastSubjectsByType,
        array &$lessonStates,
        array &$remainingByModule,
        array &$completedModules,
        int &$createdBlocks,
    ): int {
        if (
            $theoryBudget < 15
            || ! $this->hasRemainingTheoryModules($typeQueues, $typePointers, $lessonStates)
        ) {
            return 0;
        }

        $allocated = 0;
        $dailyGroups = [
            ['basic'],
            ['specific', 'complementary'],
        ];

        $singleGroupPair = $this->singleRemainingGroupModulePair($dailyGroups, $typeQueues, $typePointers, $lessonStates);

        if ($singleGroupPair) {
            return $this->createSingleGroupPairTheoryItems(
                $plan,
                $date,
                $weekNumber,
                $dayKey,
                $theoryBudget,
                $blockNumber,
                $sortOrder,
                $typeQueues,
                $typePointers,
                $typeRotationIndex,
                $lastSubjectsByType,
                $lessonStates,
                $remainingByModule,
                $completedModules,
                $createdBlocks,
                $singleGroupPair,
            );
        }

        foreach ($dailyGroups as $index => $preferredTypes) {
            $preferredTypes = $this->orderedRemainingTheoryTypes($preferredTypes, $typeQueues, $typePointers, $lessonStates);
            $remainingBudget = $theoryBudget - $allocated;

            if ($remainingBudget <= 0 || ! $this->hasRemainingTheoryTypes($preferredTypes, $typeQueues, $typePointers, $lessonStates)) {
                continue;
            }

            $nextGroupMinimum = isset($dailyGroups[$index + 1])
                ? $this->minimumTheoryBlockMinutesForTypes($dailyGroups[$index + 1], $typeQueues, $typePointers, $lessonStates, $remainingByModule)
                : 0;
            $currentGroupMinimum = $this->minimumTheoryBlockMinutesForTypes($preferredTypes, $typeQueues, $typePointers, $lessonStates, $remainingByModule);
            $availableForBlock = ($index === 0 && $nextGroupMinimum > 0)
                ? max($currentGroupMinimum, min((int) floor($theoryBudget / 2), $theoryBudget - $nextGroupMinimum), 15)
                : $remainingBudget;
            $availableForBlock = min($remainingBudget, $availableForBlock);

            $blockAllocated = $this->createInterleavedStudyItem(
                $plan,
                $date,
                $weekNumber,
                $dayKey,
                $availableForBlock,
                $blockNumber,
                $sortOrder,
                $typeQueues,
                $typePointers,
                $typeRotationIndex,
                $lastSubjectsByType,
                $lessonStates,
                $remainingByModule,
                $completedModules,
                $preferredTypes,
            );

            if ($blockAllocated <= 0 && $index === 0 && $availableForBlock < $remainingBudget) {
                $blockAllocated = $this->createInterleavedStudyItem(
                    $plan,
                    $date,
                    $weekNumber,
                    $dayKey,
                    $remainingBudget,
                    $blockNumber,
                    $sortOrder,
                    $typeQueues,
                    $typePointers,
                    $typeRotationIndex,
                    $lastSubjectsByType,
                    $lessonStates,
                    $remainingByModule,
                    $completedModules,
                    $preferredTypes,
                );
            }

            if ($blockAllocated <= 0) {
                continue;
            }

            $allocated += $blockAllocated;
            $createdBlocks++;
            $blockNumber++;
        }

        return $allocated;
    }

    /**
     * Quando só um grupo diário (básicas ou específicas/complementares) ainda tem teoria,
     * o dia é dividido entre duas matérias diferentes desse grupo, em vez de um bloco único
     * da mesma matéria. Ex.: cursos com todas as matérias cadastradas como básicas.
     *
     * @return array{0: CourseModule, 1: CourseModule}|null
     */
    protected function singleRemainingGroupModulePair(array $dailyGroups, array $typeQueues, array $typePointers, array $lessonStates): ?array
    {
        $remainingGroups = collect($dailyGroups)
            ->filter(fn (array $types) => $this->hasRemainingTheoryTypes($types, $typeQueues, $typePointers, $lessonStates))
            ->values();

        if ($remainingGroups->count() !== 1) {
            return null;
        }

        $types = $this->orderedRemainingTheoryTypes($remainingGroups->first(), $typeQueues, $typePointers, $lessonStates);
        $modulesByType = collect($types)
            ->mapWithKeys(fn (string $type) => [
                $type => $this->remainingTheoryModules($typeQueues[$type] ?? collect(), $typePointers[$type] ?? 0, $lessonStates),
            ]);

        $primary = $modulesByType->first()?->first();

        if (! $primary) {
            return null;
        }

        $primarySubject = $this->moduleSubject($primary);
        $isOtherSubject = fn (CourseModule $module): bool => $module->id !== $primary->id
            && $this->moduleSubject($module) !== $primarySubject;

        // Prefere outro tipo do grupo (específica + complementar); senão, a próxima matéria do mesmo tipo.
        $secondary = $modulesByType->skip(1)->flatten(1)->first($isOtherSubject)
            ?? $modulesByType->flatten(1)->first($isOtherSubject);

        return $secondary ? [$primary, $secondary] : null;
    }

    protected function createSingleGroupPairTheoryItems(
        StudyPlan $plan,
        Carbon $date,
        int $weekNumber,
        string $dayKey,
        int $theoryBudget,
        int &$blockNumber,
        int &$sortOrder,
        array $typeQueues,
        array &$typePointers,
        int &$typeRotationIndex,
        array &$lastSubjectsByType,
        array &$lessonStates,
        array &$remainingByModule,
        array &$completedModules,
        int &$createdBlocks,
        array $modulePair,
    ): int {
        [$primary, $secondary] = $modulePair;

        $primaryMinimum = $this->minimumTheoryBlockMinutesForModule($primary, $lessonStates, $remainingByModule);
        $secondaryMinimum = $this->minimumTheoryBlockMinutesForModule($secondary, $lessonStates, $remainingByModule);
        $primaryBudget = min(
            $theoryBudget,
            max($primaryMinimum, min((int) floor($theoryBudget / 2), $theoryBudget - $secondaryMinimum), 15),
        );

        $allocated = $this->createInterleavedStudyItem(
            $plan, $date, $weekNumber, $dayKey, $primaryBudget, $blockNumber, $sortOrder,
            $typeQueues, $typePointers, $typeRotationIndex, $lastSubjectsByType, $lessonStates,
            $remainingByModule, $completedModules, null, $primary,
        );

        if ($allocated <= 0 && $primaryBudget < $theoryBudget) {
            $allocated = $this->createInterleavedStudyItem(
                $plan, $date, $weekNumber, $dayKey, $theoryBudget, $blockNumber, $sortOrder,
                $typeQueues, $typePointers, $typeRotationIndex, $lastSubjectsByType, $lessonStates,
                $remainingByModule, $completedModules, null, $primary,
            );
        }

        if ($allocated <= 0) {
            return 0;
        }

        $createdBlocks++;
        $blockNumber++;

        $secondaryAllocated = $theoryBudget - $allocated > 0
            ? $this->createInterleavedStudyItem(
                $plan, $date, $weekNumber, $dayKey, $theoryBudget - $allocated, $blockNumber, $sortOrder,
                $typeQueues, $typePointers, $typeRotationIndex, $lastSubjectsByType, $lessonStates,
                $remainingByModule, $completedModules, null, $secondary, false,
            )
            : 0;

        if ($secondaryAllocated > 0) {
            $allocated += $secondaryAllocated;
            $createdBlocks++;
            $blockNumber++;
        }

        return $allocated;
    }

    protected function minimumTheoryBlockMinutesForModule(CourseModule $module, array $lessonStates, array $remainingByModule): int
    {
        $state = $lessonStates[$module->id] ?? null;
        $index = (int) ($state['index'] ?? 0);
        $lessonMinutes = (int) (($state['lessons'] ?? [])[$index]['minutes'] ?? 0);

        if ($lessonMinutes > 0) {
            return $lessonMinutes;
        }

        return min(60, max(15, (int) ($remainingByModule[$module->id] ?? $module->workload_minutes)));
    }

    protected function orderedRemainingTheoryTypes(array $types, array $typeQueues, array $typePointers, array $lessonStates): array
    {
        return collect($types)
            ->map(function (string $type) use ($typeQueues, $typePointers, $lessonStates): ?array {
                $module = $this->remainingTheoryModules($typeQueues[$type] ?? collect(), $typePointers[$type] ?? 0, $lessonStates)->first();

                return $module ? [
                    'type' => $type,
                    'order' => $this->modulePlanningOrder($module),
                ] : null;
            })
            ->filter()
            ->sortBy('order')
            ->pluck('type')
            ->values()
            ->all();
    }

    protected function minimumDailyPairTheoryMinutes(array $typeQueues, array $typePointers, array $lessonStates, array $remainingByModule): int
    {
        $singleGroupPair = $this->singleRemainingGroupModulePair(
            [['basic'], ['specific', 'complementary']],
            $typeQueues,
            $typePointers,
            $lessonStates,
        );

        if ($singleGroupPair) {
            return $this->minimumTheoryBlockMinutesForModule($singleGroupPair[0], $lessonStates, $remainingByModule)
                + $this->minimumTheoryBlockMinutesForModule($singleGroupPair[1], $lessonStates, $remainingByModule);
        }

        if (
            ! $this->hasRemainingTheoryTypes(['basic'], $typeQueues, $typePointers, $lessonStates)
            || ! $this->hasRemainingTheoryTypes(['specific', 'complementary'], $typeQueues, $typePointers, $lessonStates)
        ) {
            return 0;
        }

        return $this->minimumTheoryBlockMinutesForTypes(['basic'], $typeQueues, $typePointers, $lessonStates, $remainingByModule)
            + $this->minimumTheoryBlockMinutesForTypes(['specific', 'complementary'], $typeQueues, $typePointers, $lessonStates, $remainingByModule);
    }

    protected function minimumTheoryBlockMinutesForTypes(array $types, array $typeQueues, array $typePointers, array $lessonStates, array $remainingByModule): int
    {
        foreach ($types as $type) {
            $module = $this->remainingTheoryModules($typeQueues[$type] ?? collect(), $typePointers[$type] ?? 0, $lessonStates)->first();

            if (! $module) {
                continue;
            }

            return $this->minimumTheoryBlockMinutesForModule($module, $lessonStates, $remainingByModule);
        }

        return 0;
    }

    protected function resolveReserveMinutes(string $dayKey, int $remainingToday, int $weeklyTheoryMinutes): int
    {
        if ($remainingToday < 60) {
            return 0;
        }

        if ($remainingToday < 120) {
            return 20;
        }

        return intdiv($remainingToday, 120) * 30;
    }

    protected function buildReserveBlueprint(string $dayKey, int $remainingToday, bool $fillAvailable = false): array
    {
        if ($remainingToday <= 0) {
            return [];
        }

        if ($remainingToday < 20) {
            return [];
        }

        $questionsMinutes = (int) ceil($remainingToday / 2);
        $reviewMinutes = max(1, $remainingToday - $questionsMinutes);

        return array_values(array_filter([
            [
                'type' => 'questions',
                'minutes' => $questionsMinutes,
            ],
            $reviewMinutes > 0 ? [
                'type' => 'review',
                'minutes' => $reviewMinutes,
            ] : null,
        ]));
    }

    protected function createReserveItems(
        StudyPlan $plan,
        Carbon $date,
        int $weekNumber,
        string $dayKey,
        int $availableMinutes,
        int &$blockNumber,
        int &$sortOrder,
        array $completedModules,
        Collection $orderedModules,
        array $remainingByModule,
        bool $fillAvailable = false,
    ): int {
        $allocated = 0;
        $blueprint = $this->buildReserveBlueprint($dayKey, $availableMinutes, $fillAvailable);

        if ($blueprint === []) {
            return 0;
        }

        $referenceModules = $this->resolveReserveReferenceModules();

        foreach ($blueprint as $reserveBlock) {
            $this->createReserveItem(
                $plan,
                $date,
                $weekNumber,
                $dayKey,
                $reserveBlock['type'],
                $reserveBlock['minutes'],
                $blockNumber,
                $sortOrder,
                $completedModules,
                $orderedModules,
                $remainingByModule,
                $referenceModules,
            );

            $allocated += $reserveBlock['minutes'];
            $blockNumber++;
        }

        return $allocated;
    }

    protected function createInterleavedStudyItem(
        StudyPlan $plan,
        Carbon $date,
        int $weekNumber,
        string $dayKey,
        int $availableMinutes,
        int $blockNumber,
        int &$sortOrder,
        array $typeQueues,
        array &$typePointers,
        int &$typeRotationIndex,
        array &$lastSubjectsByType,
        array &$lessonStates,
        array &$remainingByModule,
        array &$completedModules,
        ?array $preferredTypes = null,
        ?CourseModule $forcedModule = null,
        bool $advancePointer = true,
    ): int {
        [$type, $module] = match (true) {
            $forcedModule !== null => [$this->normalizeModuleType($forcedModule->type), $forcedModule],
            $preferredTypes !== null => $this->resolveCurrentTheoryModuleFromTypes($preferredTypes, $typeQueues, $typePointers, $typeRotationIndex, $lastSubjectsByType, $lessonStates),
            default => $this->resolveCurrentTheoryModule($typeQueues, $typePointers, $typeRotationIndex, $lastSubjectsByType, $lessonStates),
        };

        if (! $module || ! $type) {
            return 0;
        }

        $lessonBlock = $this->buildLessonBlock($module, $availableMinutes, $lessonStates[$module->id] ?? null);
        $estimatedMinutes = (int) ($lessonBlock['minutes'] ?? 0);

        if ($estimatedMinutes <= 0) {
            return 0;
        }

        $type = $this->normalizeModuleType($module->type);
        $lessonNames = $lessonBlock['lesson_names'] ?? [];
        $subjectName = $this->planItemSubjectName($type, $module, $lessonBlock);
        $lastSubjectsByType[$type] = $this->moduleSubject($module);

        $item = $plan->items()->create([
            'course_module_id' => $module->id,
            'scheduled_date' => $date->toDateString(),
            'week_number' => $weekNumber,
            'day_of_week' => $dayKey,
            'title' => $this->makeItemTitle($type, $subjectName, $blockNumber),
            'description' => $this->makeItemDescription($type, $subjectName, $dayKey, $estimatedMinutes, $lessonNames),
            'type' => $type,
            'estimated_minutes' => $estimatedMinutes,
            'sort_order' => $sortOrder++,
        ]);

        $this->attachOnlineLessonsToItem($item, $module, $lessonNames, $lessonBlock['track_names'] ?? [], $lessonBlock['lesson_ids'] ?? []);
        $this->rememberStudiedModule($module, $lessonBlock['track_names'] ?? []);

        $remainingByModule[$module->id] -= $estimatedMinutes;
        $lessonStates[$module->id] = $lessonBlock['state'];

        if (($lessonBlock['completed_module'] ?? false) || ($remainingByModule[$module->id] ?? 0) <= 0) {
            $completedModules[] = $module->name;
        }

        if ($advancePointer) {
            $typePointers[$type] = $this->nextTheoryPointer(
                $typeQueues[$type] ?? collect(),
                $module,
                (bool) ($lessonBlock['completed_module'] ?? false),
            );
        }

        return $estimatedMinutes;
    }

    protected function createReserveItem(
        StudyPlan $plan,
        Carbon $date,
        int $weekNumber,
        string $dayKey,
        string $type,
        int $plannedMinutes,
        int $blockNumber,
        int &$sortOrder,
        array $completedModules,
        Collection $orderedModules,
        array $remainingByModule,
        array $referenceModules = [],
    ): void {
        [$module, $title, $description] = $this->pickReserveContext(
            $type,
            $orderedModules,
            $remainingByModule,
            $completedModules,
            $blockNumber,
            $dayKey,
            $plannedMinutes,
            $referenceModules,
        );

        $plan->items()->create([
            'course_module_id' => $module?->id,
            'scheduled_date' => $date->toDateString(),
            'week_number' => $weekNumber,
            'day_of_week' => $dayKey,
            'title' => $title,
            'description' => $description,
            'type' => $type,
            'estimated_minutes' => $plannedMinutes,
            'sort_order' => $sortOrder++,
        ]);
    }

    protected function attachOnlineLessonsToItem(StudyPlanItem $item, CourseModule $module, array $lessonNames, array $trackNames = [], array $lessonIds = [], array $exceptLessonIds = []): Collection
    {
        $matchedLessons = $this->lessonsThatFitInMinutes(
            $this->matchedOnlineLessonsForItem($module, $lessonNames, $trackNames, $lessonIds, $exceptLessonIds),
            (int) $item->estimated_minutes,
        );

        if ($matchedLessons->isEmpty()) {
            $item->lessons()->detach();

            return $matchedLessons;
        }

        $syncPayload = $matchedLessons
            ->values()
            ->mapWithKeys(fn (Lesson $lesson, int $index) => [$lesson->id => ['sort_order' => $index + 1]])
            ->all();

        $item->lessons()->sync($syncPayload);

        return $matchedLessons;
    }

    protected function lessonsThatFitInMinutes(Collection $lessons, int $availableMinutes): Collection
    {
        $usedMinutes = 0;
        $availableMinutes = max(0, $availableMinutes);

        return $lessons
            ->filter(function (Lesson $lesson) use (&$usedMinutes, $availableMinutes): bool {
                $lessonMinutes = max(1, (int) $lesson->duration_minutes);

                if ($usedMinutes + $lessonMinutes > $availableMinutes) {
                    return false;
                }

                $usedMinutes += $lessonMinutes;

                return true;
            })
            ->values();
    }

    protected function matchedOnlineLessonsForItem(CourseModule $module, array $lessonNames, array $trackNames = [], array $lessonIds = [], array $exceptLessonIds = []): Collection
    {
        $lessonNameEntries = collect($lessonNames)
            ->map(fn (string $lessonName): array => [
                'name' => $lessonName,
                'normalized' => $this->normalizeLessonName($lessonName),
                'leading_number' => LessonTitleNormalizer::leadingNumber($lessonName),
                'is_contextual_generic' => $this->isContextualGenericLessonName($lessonName),
            ])
            ->filter(fn (array $entry): bool => filled($entry['normalized']))
            ->values();
        $lessonIds = collect($lessonIds)
            ->map(fn ($lessonId): int => (int) $lessonId)
            ->filter()
            ->values();
        $exceptLessonIds = collect($exceptLessonIds)
            ->map(fn ($lessonId): int => (int) $lessonId)
            ->filter()
            ->flip();

        if ($lessonNameEntries->isEmpty() && $lessonIds->isEmpty()) {
            return collect();
        }

        $normalizedTrackNames = collect($trackNames)
            ->map(fn ($trackName): string => $this->normalizeLessonName((string) $trackName))
            ->filter()
            ->values();
        $inferredTrackNames = collect();

        if ($normalizedTrackNames->isEmpty() && $module->relationLoaded('tracks')) {
            $inferredTrackNames = $module->tracks
                ->map(fn ($track): string => $this->normalizeLessonName((string) $track->name))
                ->filter(fn (string $trackName): bool => $trackName !== '' && $lessonNameEntries->contains(
                    fn (array $entry): bool => str_contains((string) $entry['normalized'], $trackName)
                        || str_contains($trackName, (string) $entry['normalized'])
                ))
                ->values();
            $normalizedTrackNames = $inferredTrackNames;
        }
        $hasSpecificTrackContext = $normalizedTrackNames->isNotEmpty();

        $allTrackLessons = $module->relationLoaded('tracks')
            ? $module->tracks
                ->flatMap(fn ($track) => $track->relationLoaded('lessons') ? $track->lessons : $track->lessons()->get())
            : collect();
        $trackLessons = $module->relationLoaded('tracks')
            ? $module->tracks
                ->when($normalizedTrackNames->isNotEmpty(), fn (Collection $tracks) => $tracks->filter(
                    fn ($track): bool => $normalizedTrackNames->contains($this->normalizeLessonName((string) $track->name))
                ))
                ->flatMap(fn ($track) => $track->relationLoaded('lessons') ? $track->lessons : $track->lessons()->get())
            : collect();
        $specificTrackLessonIds = $trackLessons->pluck('id')->map(fn ($id): int => (int) $id)->flip();
        $trackLessons = $trackLessons->isNotEmpty() ? $trackLessons : $allTrackLessons;

        $moduleLessons = $module->relationLoaded('onlineLessons')
            ? $module->onlineLessons
            : $module->onlineLessons()->get();
        $onlineLessons = ($normalizedTrackNames->isNotEmpty() ? $trackLessons->merge($moduleLessons) : $moduleLessons->merge($trackLessons))
            ->unique('id')
            ->filter(fn (Lesson $lesson): bool => $lesson->status === 'published')
            ->reject(fn (Lesson $lesson): bool => $exceptLessonIds->has((int) $lesson->id))
            ->values();

        if ($onlineLessons->isEmpty()) {
            return collect();
        }

        $matchedLessons = collect();

        foreach ($lessonIds as $lessonId) {
            $matchedLesson = $onlineLessons->first(function (Lesson $lesson) use ($lessonId, $matchedLessons) {
                if ($matchedLessons->contains(fn (Lesson $matched) => $matched->is($lesson))) {
                    return false;
                }

                return (int) $lesson->id === $lessonId;
            });

            if ($matchedLesson) {
                $matchedLessons->push($matchedLesson);
            }
        }

        foreach ($lessonNameEntries as $lessonNameEntry) {
            $matchingLessons = $onlineLessons->filter(function (Lesson $lesson) use ($lessonNameEntry, $matchedLessons, $normalizedTrackNames, $specificTrackLessonIds, $hasSpecificTrackContext) {
                if ($matchedLessons->contains(fn (Lesson $matched) => $matched->is($lesson))) {
                    return false;
                }

                $normalizedTitle = $this->normalizeLessonName($lesson->title);
                $lessonNumber = LessonTitleNormalizer::leadingNumber($lesson->title);

                if (
                    $lessonNumber !== null
                    && $lessonNameEntry['leading_number'] !== null
                    && $lessonNumber !== $lessonNameEntry['leading_number']
                ) {
                    return false;
                }

                if ($this->lessonNamesMatchExactly($normalizedTitle, $lessonNameEntry['normalized'])) {
                    return true;
                }

                return $normalizedTrackNames->isNotEmpty()
                    && $hasSpecificTrackContext
                    && $specificTrackLessonIds->has((int) $lesson->id)
                    && $lessonNameEntry['is_contextual_generic']
                    && $lessonNameEntry['leading_number'] !== null
                    && $lessonNumber !== null
                    && $lessonNumber === $lessonNameEntry['leading_number'];
            });

            if ($lessonNameEntry['is_contextual_generic'] && $matchingLessons->isNotEmpty()) {
                $matchingLessons->each(fn (Lesson $lesson) => $matchedLessons->push($lesson));

                continue;
            }

            $matchedLesson = $matchingLessons->first();

            if ($matchedLesson instanceof Lesson) {
                $matchedLessons->push($matchedLesson);
            }
        }

        if ($matchedLessons->isEmpty() && $lessonNameEntries->count() === 1) {
            $lessonNameEntry = $lessonNameEntries->first();
            $descriptionLessonName = (string) ($lessonNameEntry['normalized'] ?? '');

            $matchedLessons = $onlineLessons
                ->filter(function (Lesson $lesson) use ($descriptionLessonName, $lessonNameEntry): bool {
                    $normalizedTitle = $this->normalizeLessonName($lesson->title);
                    $lessonNumber = LessonTitleNormalizer::leadingNumber($lesson->title);

                    if (
                        $lessonNumber !== null
                        && $lessonNameEntry['leading_number'] !== null
                        && $lessonNumber !== $lessonNameEntry['leading_number']
                    ) {
                        return false;
                    }

                    return $normalizedTitle !== '' && str_contains($descriptionLessonName, $normalizedTitle);
                })
                ->values();
        }

        return $matchedLessons->values();
    }

    protected function lessonNamesForPlanItem(CourseModule $module, StudyPlanItem $item, array &$lessonIndexes): array
    {
        $moduleId = $module->id;
        $lessons = $this->planningLessonsForModule($module);
        $index = $lessonIndexes[$moduleId] ?? 0;
        $minutes = 0;
        $lessonNames = [];
        $currentTrackName = null;

        while ($index < count($lessons)) {
            $lessonMinutes = (int) ($lessons[$index]['minutes'] ?? 0);
            $lessonTrackName = trim((string) ($lessons[$index]['track_name'] ?? ''));

            if ($lessonMinutes <= 0) {
                $index++;

                continue;
            }

            if ($minutes > 0 && $currentTrackName !== null && $lessonTrackName !== '' && $lessonTrackName !== $currentTrackName) {
                break;
            }

            if ($currentTrackName === null && $lessonTrackName !== '') {
                $currentTrackName = $lessonTrackName;
            }

            if (($minutes + $lessonMinutes) > (int) $item->estimated_minutes) {
                break;
            }

            $lessonNames[] = (string) ($lessons[$index]['name'] ?? '');
            $minutes += $lessonMinutes;
            $index++;
        }

        $lessonIndexes[$moduleId] = $index;

        return array_values(array_filter($lessonNames));
    }

    protected function lessonNamesFromPlanItemDescription(string $description): array
    {
        if (! preg_match('/Aulas do bloco:\s*(.+)$/u', $description, $matches)) {
            return [];
        }

        $lessonList = rtrim(trim((string) $matches[1]), '.');
        $separator = str_contains($lessonList, ';') ? '/\s*;\s*/u' : '/\s+e\s+(?=\d{1,3}\s+-)/u';

        return collect(preg_split($separator, $lessonList) ?: [])
            ->map(fn (string $name): string => trim($name))
            ->filter()
            ->values()
            ->all();
    }

    protected function coursePlanningModules(Course $course): Collection
    {
        return CourseModule::query()
            ->where(function ($query) use ($course): void {
                $query
                    ->where('course_id', $course->id)
                    ->orWhereHas('courses', fn ($query) => $query->whereKey($course->id));
            })
            ->whereIn('type', ['basic', 'specific', 'complementary'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    protected function resolveModuleForPlanItem(StudyPlanItem $item, Collection $modules): ?CourseModule
    {
        $type = $this->normalizeModuleType((string) $item->type);

        if (! in_array($type, ['basic', 'specific', 'complementary'], true)) {
            return null;
        }

        $candidates = $modules
            ->filter(fn (CourseModule $module): bool => $this->normalizeModuleType((string) $module->type) === $type)
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        $titleKey = $this->normalizeLessonName((string) $item->title);
        $subjectKey = $this->normalizeLessonName(trim((string) Str::of((string) $item->title)->afterLast(':')));

        $matched = $candidates->first(function (CourseModule $module) use ($titleKey, $subjectKey): bool {
            $moduleKey = $this->normalizeLessonName((string) $module->name);

            return $moduleKey !== ''
                && ($titleKey === $moduleKey
                    || $subjectKey === $moduleKey
                    || str_contains($titleKey, $moduleKey)
                    || str_contains($moduleKey, $subjectKey));
        });

        if ($matched) {
            return $matched;
        }

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    protected function trackNamesForPlanItem(CourseModule $module, StudyPlanItem $item): array
    {
        if (! $module->relationLoaded('tracks') || $module->tracks->isEmpty()) {
            return [];
        }

        $titleSubject = trim((string) Str::of((string) $item->title)->afterLast(':'));

        if ($titleSubject === '' || $titleSubject === $item->title) {
            return [];
        }

        $normalizedSubject = $this->normalizeLessonName($titleSubject);
        $trackName = $module->tracks
            ->first(fn ($track): bool => $this->normalizeLessonName((string) $track->name) === $normalizedSubject)
            ?->name;

        return $trackName ? [(string) $trackName] : [];
    }

    protected function publishReadyLessonsForCourse(Course $course): void
    {
        if (isset($this->publishedReadyCourseIds[$course->id])) {
            return;
        }

        $trackLessonIds = DB::table('course_module_track_course')
            ->join('course_module_track_lessons', 'course_module_track_lessons.course_module_track_id', '=', 'course_module_track_course.course_module_track_id')
            ->join('lessons', 'lessons.id', '=', 'course_module_track_lessons.lesson_id')
            ->where('course_module_track_course.course_id', $course->id)
            ->where($this->readyLessonFilter())
            ->distinct()
            ->pluck('lessons.id');

        $moduleLessonIds = DB::table('course_module_course')
            ->join('course_module_lessons', 'course_module_lessons.course_module_id', '=', 'course_module_course.course_module_id')
            ->join('lessons', 'lessons.id', '=', 'course_module_lessons.lesson_id')
            ->where('course_module_course.course_id', $course->id)
            ->where($this->readyLessonFilter())
            ->distinct()
            ->pluck('lessons.id');

        $legacyModuleLessonIds = DB::table('course_modules')
            ->join('course_module_lessons', 'course_module_lessons.course_module_id', '=', 'course_modules.id')
            ->join('lessons', 'lessons.id', '=', 'course_module_lessons.lesson_id')
            ->where('course_modules.course_id', $course->id)
            ->where($this->readyLessonFilter())
            ->distinct()
            ->pluck('lessons.id');

        $lessonIds = $trackLessonIds
            ->merge($moduleLessonIds)
            ->merge($legacyModuleLessonIds)
            ->unique()
            ->values();

        if ($lessonIds->isEmpty()) {
            $this->publishedReadyCourseIds[$course->id] = true;

            return;
        }

        $lessonIds
            ->chunk(25)
            ->each(function (Collection $chunk): void {
                $this->retryOnLockTimeout(function () use ($chunk): void {
                    Lesson::query()
                        ->whereIn('id', $chunk->all())
                        ->where('status', '!=', 'published')
                        ->update([
                            'status' => 'published',
                            'updated_at' => now(),
                        ]);
                });
            });

        $this->publishedReadyCourseIds[$course->id] = true;
    }

    protected function retryOnLockTimeout(callable $operation): void
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $operation();

                return;
            } catch (QueryException $exception) {
                if ($attempt >= 3 || ! str_contains($exception->getMessage(), 'Lock wait timeout')) {
                    throw $exception;
                }

                usleep(250000 * $attempt);
            }
        }
    }

    protected function readyLessonFilter(): callable
    {
        return function ($query): void {
            $query->where(function ($query): void {
                $query->whereNotNull('lessons.panda_video_id')
                    ->orWhereNotNull('lessons.panda_embed_url')
                    ->orWhereNotNull('lessons.panda_player_url')
                    ->orWhere('lessons.source_status', 'media_ready');
            });
        };
    }

    protected function normalizeLessonName(string $value): string
    {
        return LessonTitleNormalizer::matchKey(
            preg_replace('/^continua(?:c|ç)(?:a|ã)o:\s*/iu', '', $value) ?: $value
        );
    }

    protected function isContextualGenericLessonName(string $value): bool
    {
        return preg_match('/\b(?:L\.?\s*I\.?\s*A|L\.?\s*A\.?\s*I|L\.?\s*G\.?\s*P\.?\s*D|E\.?\s*C\.?\s*A)\b/iu', $value) === 1;
    }

    protected function withoutLeadingLessonNumber(string $value): string
    {
        return Str::of($value)
            ->replaceMatches('/^(?:aula\s*)?\d{1,4}\s+/', '')
            ->squish()
            ->value();
    }

    protected function hasLeadingLessonNumber(string $value): bool
    {
        return (bool) preg_match('/^(?:aula\s*)?\d{1,4}\s+/', $value);
    }

    protected function lessonNamesMatchExactly(string $normalizedTitle, string $normalizedLessonName): bool
    {
        if ($normalizedTitle === $normalizedLessonName) {
            return true;
        }

        if ($this->hasLeadingLessonNumber($normalizedTitle) && $this->hasLeadingLessonNumber($normalizedLessonName)) {
            return false;
        }

        return $this->withoutLeadingLessonNumber($normalizedTitle) === $this->withoutLeadingLessonNumber($normalizedLessonName);
    }

    protected function buildTheoryQueues(Collection $modules): array
    {
        return collect(['basic', 'specific', 'complementary'])
            ->mapWithKeys(fn (string $type) => [
                $type => $modules
                    ->filter(fn (CourseModule $module) => $this->normalizeModuleType($module->type) === $type)
                    ->sortBy('sort_order')
                    ->values(),
            ])
            ->all();
    }

    protected function hasRemainingTheoryModules(array $typeQueues, array $typePointers, array $lessonStates): bool
    {
        foreach (['basic', 'specific', 'complementary'] as $type) {
            $queue = $typeQueues[$type] ?? collect();
            $pointer = $typePointers[$type] ?? 0;

            if ($this->remainingTheoryModules($queue, $pointer, $lessonStates)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    protected function hasRemainingTheoryTypes(array $types, array $typeQueues, array $typePointers, array $lessonStates): bool
    {
        foreach ($types as $type) {
            $queue = $typeQueues[$type] ?? collect();
            $pointer = $typePointers[$type] ?? 0;

            if ($this->remainingTheoryModules($queue, $pointer, $lessonStates)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    protected function hasRemainingModules(Collection $orderedModules, array $remainingByModule): bool
    {
        return $orderedModules
            ->contains(fn (CourseModule $module) => ($remainingByModule[$module->id] ?? 0) > 0);
    }

    protected function resolveCurrentTheoryModule(array $typeQueues, array &$typePointers, int &$typeRotationIndex, array $lastSubjectsByType, array $lessonStates): array
    {
        $types = ['basic', 'specific', 'complementary'];
        $count = count($types);

        for ($offset = 0; $offset < $count; $offset++) {
            $typeIndex = ($typeRotationIndex + $offset) % $count;
            $type = $types[$typeIndex];
            $queue = $typeQueues[$type] ?? collect();
            $pointer = $typePointers[$type] ?? 0;
            $module = $this->resolveNextModuleForType($queue, $pointer, $lastSubjectsByType[$type] ?? null, $lessonStates);

            if ($module) {
                $typeRotationIndex = ($typeIndex + 1) % $count;

                return [$type, $module];
            }
        }

        return [null, null];
    }

    protected function resolveCurrentTheoryModuleFromTypes(array $types, array $typeQueues, array &$typePointers, int &$typeRotationIndex, array $lastSubjectsByType, array $lessonStates): array
    {
        foreach ($types as $type) {
            $queue = $typeQueues[$type] ?? collect();
            $pointer = $typePointers[$type] ?? 0;
            $module = $this->resolveNextModuleForType($queue, $pointer, $lastSubjectsByType[$type] ?? null, $lessonStates);

            if ($module) {
                $allTypes = ['basic', 'specific', 'complementary'];
                $typeIndex = array_search($type, $allTypes, true);

                if ($typeIndex !== false) {
                    $typeRotationIndex = (((int) $typeIndex) + 1) % count($allTypes);
                }

                return [$type, $module];
            }
        }

        return [null, null];
    }

    protected function resolveNextModuleForType(Collection $queue, int $pointer, ?string $lastSubject, array $lessonStates): ?CourseModule
    {
        $availableModules = $this->remainingTheoryModules($queue, $pointer, $lessonStates);

        if ($availableModules->isEmpty()) {
            return null;
        }

        return $availableModules->first();
    }

    protected function remainingTheoryModules(Collection $queue, int $pointer, array $lessonStates): Collection
    {
        $count = $queue->count();

        if ($count === 0) {
            return collect();
        }

        return collect(range(0, $count - 1))
            ->map(fn (int $offset) => $queue[($pointer + $offset) % $count])
            ->filter(function (CourseModule $module) use ($lessonStates) {
                $state = $lessonStates[$module->id] ?? null;

                return $state && ($state['index'] ?? 0) < count($state['lessons'] ?? []);
            })
            ->values();
    }

    protected function nextTheoryPointer(Collection $queue, CourseModule $currentModule, bool $completedModule): int
    {
        $index = $queue->search(fn (CourseModule $module) => $module->id === $currentModule->id);

        if ($index === false || $queue->isEmpty()) {
            return 0;
        }

        if (! $completedModule) {
            return (int) $index;
        }

        return (((int) $index) + 1) % $queue->count();
    }

    protected function buildLessonStates(Collection $modules, array $remainingByModule, array $consumedLessonIdsByModule = []): array
    {
        return $modules->mapWithKeys(function (CourseModule $module) use ($remainingByModule, $consumedLessonIdsByModule) {
            $lessons = collect($this->planningLessonsForModule($module))->values()->all();
            $index = $this->lessonStateIndexFromConsumedLessonIds(
                $lessons,
                $consumedLessonIdsByModule[$module->id] ?? [],
            );

            if ($index === 0) {
                $completedMinutes = max(0, $this->plannedMinutesForModule($module) - (int) ($remainingByModule[$module->id] ?? 0));

                while ($index < count($lessons) && $completedMinutes >= (int) $lessons[$index]['minutes']) {
                    $completedMinutes -= (int) $lessons[$index]['minutes'];
                    $index++;
                }
            }

            return [$module->id => [
                'lessons' => $lessons,
                'index' => $index,
            ]];
        })->all();
    }

    protected function consumedLessonIdsByModule(Collection $items, array $moduleIds): array
    {
        $allowedModuleIds = collect($moduleIds)
            ->map(fn ($moduleId): int => (int) $moduleId)
            ->flip();

        return $items
            ->filter(fn (StudyPlanItem $item): bool => filled($item->course_module_id) && $allowedModuleIds->has((int) $item->course_module_id))
            ->groupBy('course_module_id')
            ->map(function (Collection $moduleItems): array {
                return $moduleItems
                    ->sortBy([
                        ['scheduled_date', 'asc'],
                        ['sort_order', 'asc'],
                        ['id', 'asc'],
                    ])
                    ->flatMap(fn (StudyPlanItem $item): Collection => $item->relationLoaded('lessons') ? $item->lessons : $item->lessons()->get())
                    ->pluck('id')
                    ->map(fn ($lessonId): int => (int) $lessonId)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            })
            ->all();
    }

    protected function lessonStateIndexFromConsumedLessonIds(array $lessons, array $consumedLessonIds): int
    {
        $consumed = collect($consumedLessonIds)
            ->map(fn ($lessonId): int => (int) $lessonId)
            ->filter()
            ->flip();

        if ($consumed->isEmpty()) {
            return 0;
        }

        $index = 0;

        while ($index < count($lessons)) {
            $lessonId = (int) ($lessons[$index]['lesson_id'] ?? 0);

            if ($lessonId <= 0 || ! $consumed->has($lessonId)) {
                break;
            }

            $index++;
        }

        return $index;
    }

    protected function buildLessonBlock(CourseModule $module, int $availableMinutes, ?array $state): array
    {
        $state ??= ['lessons' => $this->planningLessonsForModule($module), 'index' => 0];
        $lessons = $state['lessons'] ?? [];
        $index = (int) ($state['index'] ?? 0);
        $maxBlockMinutes = $availableMinutes;
        $lessonNames = [];
        $lessonIds = [];
        $trackNames = [];
        $currentTrackName = null;
        $totalMinutes = 0;
        $consumedLessons = 0;

        while (($index + $consumedLessons) < count($lessons)) {
            $lesson = $lessons[$index + $consumedLessons];
            $lessonMinutes = (int) ($lesson['minutes'] ?? 0);
            $lessonTrackName = trim((string) ($lesson['track_name'] ?? ''));

            if ($lessonMinutes <= 0) {
                $consumedLessons++;

                continue;
            }

            if ($totalMinutes > 0 && $currentTrackName !== null && $lessonTrackName !== '' && $lessonTrackName !== $currentTrackName) {
                break;
            }

            if ($currentTrackName === null && $lessonTrackName !== '') {
                $currentTrackName = $lessonTrackName;
            }

            if (($totalMinutes + $lessonMinutes) > $maxBlockMinutes) {
                break;
            }

            $lessonNames[] = (string) ($lesson['name'] ?? $module->name);
            $lessonIds[] = $lesson['lesson_id'] ?? null;
            $trackNames[] = $lessonTrackName;
            $totalMinutes += $lessonMinutes;
            $consumedLessons++;
        }

        if ($totalMinutes <= 0) {
            return [
                'minutes' => 0,
                'lesson_names' => [],
                'completed_module' => false,
                'state' => $state,
            ];
        }

        $state['index'] = $index + $consumedLessons;

        return [
            'minutes' => $totalMinutes,
            'lesson_names' => $lessonNames,
            'lesson_ids' => collect($lessonIds)->filter()->values()->all(),
            'track_names' => collect($trackNames)->filter()->unique()->values()->all(),
            'completed_module' => $state['index'] >= count($lessons),
            'state' => $state,
        ];
    }

    protected function planningLessonsForModule(CourseModule $module): array
    {
        $trackLessons = $this->planningLessonsFromTracks($module);

        return $trackLessons !== [] ? $trackLessons : $module->planning_lessons;
    }

    protected function planningLessonsFromTracks(CourseModule $module): array
    {
        $tracks = $module->relationLoaded('tracks')
            ? $module->tracks
            : $module->tracks()
                ->where('status', 'published')
                ->with(['lessons' => fn ($query) => $query->where('lessons.status', '!=', 'archived')])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

        return $tracks
            ->sortBy([
                ['sort_order', 'asc'],
                ['name', 'asc'],
            ])
            ->flatMap(function ($track): Collection {
                $lessons = $track->relationLoaded('lessons') ? $track->lessons : $track->lessons()->get();

                return $lessons
                    ->map(function (Lesson $lesson, int $index) use ($track): array {
                        return [
                            'lesson_id' => $lesson->id,
                            'name' => trim((string) $lesson->title) ?: ($track->name.' - Aula '.($index + 1)),
                            'minutes' => max(1, (int) $lesson->duration_minutes),
                            'track_name' => (string) $track->name,
                        ];
                    })
                    ->filter(fn (array $lesson): bool => $lesson['minutes'] > 0)
                    ->values();
            })
            ->unique(fn (array $lesson): string => filled($lesson['lesson_id'] ?? null)
                ? 'id:'.$lesson['lesson_id']
                : 'name:'.$this->normalizeLessonName((string) ($lesson['name'] ?? '')))
            ->values()
            ->all();
    }

    protected function planItemSubjectName(string $type, CourseModule $module, array $lessonBlock): string
    {
        $moduleName = trim((string) $module->name);
        $typeLabel = $this->makeTypeLabel($type);

        if ($moduleName !== '' && $this->normalizeLessonName($moduleName) !== $this->normalizeLessonName($typeLabel)) {
            return $moduleName;
        }

        $trackName = collect($lessonBlock['track_names'] ?? [])
            ->map(fn ($name): string => trim((string) $name))
            ->filter()
            ->first();

        return $trackName ?: $moduleName ?: $typeLabel;
    }

    protected function makeTypeLabel(string $type): string
    {
        return match ($type) {
            'basic' => 'Matéria Básica',
            'specific' => 'Conhecimentos Específicos',
            'complementary' => 'Conhecimentos Complementares',
            'review' => 'Revisão',
            'questions' => 'Resolução de Questões',
            default => $type,
        };
    }

    protected function pickReserveContext(
        string $type,
        Collection $orderedModules,
        array $remainingByModule,
        array $completedModules,
        int $blockNumber,
        string $dayKey,
        int $plannedMinutes,
        array $referenceModules = [],
    ): array {
        $referenceModules = array_values($referenceModules);
        $fallbackModule = $orderedModules->first(fn (CourseModule $module) => ($remainingByModule[$module->id] ?? 0) > 0);
        $module = $referenceModules[0] ?? $fallbackModule;
        $topic = collect($referenceModules)
            ->map(fn (CourseModule $referenceModule): string => trim($referenceModule->name))
            ->filter()
            ->unique()
            ->implode(' e ');

        if ($type === 'review') {
            return [
                $module,
                'Bloco '.$blockNumber.' · Revisão',
                $topic !== ''
                    ? 'Reserva de até '.$plannedMinutes.' minutos. Dica: aproveite o resumo, os mapas mentais e o ebook de '.$topic.' para revisar.'
                    : 'Reserva de até '.$plannedMinutes.' minutos. Dica: aproveite o resumo, os mapas mentais e o ebook das aulas já estudadas para revisar.',
            ];
        }

        if ($type === 'questions') {
            return [
                $module,
                'Bloco '.$blockNumber.' · Questões',
                $this->questionsIndication($referenceModules),
            ];
        }

        return [
            null,
            'Bloco '.$blockNumber.' · Bloco complementar',
            'Reserva de até '.$plannedMinutes.' minutos para reforçar o conteúdo mais relevante da sua trilha.',
        ];
    }

    /**
     * Indicação do bloco de questões: só as matérias e os assuntos a resolver.
     * Ex.: "Resolva questões de Português (Classes de Palavras) e Matemática (Porcentagem)."
     *
     * @param  array<int, CourseModule>  $referenceModules
     */
    protected function questionsIndication(array $referenceModules): string
    {
        $subjects = collect($referenceModules)
            ->map(function (CourseModule $module): string {
                $topics = $this->reserveDayTopics[$module->id] ?? [];
                $name = trim($module->name);

                return $topics !== [] ? $name.' ('.implode(', ', $topics).')' : $name;
            })
            ->filter()
            ->unique()
            ->values();

        if ($subjects->isEmpty()) {
            return 'Resolva questões das matérias já estudadas.';
        }

        return 'Resolva questões de '.$subjects->join(', ', ' e ').'.';
    }

    protected function isTheoryItem(StudyPlanItem $item): bool
    {
        return in_array($item->type, ['basic', 'specific', 'complementary', 'other'], true);
    }

    protected function seedReserveRotation(Collection $orderedModules, array $studiedModuleNames): void
    {
        $this->reserveStudiedModules = [];
        $this->reserveDayModules = [];
        $this->reserveDayTopics = [];
        $this->reserveRotationCursor = 0;

        foreach ($studiedModuleNames as $moduleName) {
            $module = $orderedModules->first(fn (CourseModule $module): bool => $module->name === $moduleName
                && in_array($this->normalizeModuleType($module->type), ['basic', 'specific', 'complementary'], true));

            if ($module) {
                $this->reserveStudiedModules[$module->id] = $module;
            }
        }
    }

    protected function rememberStudiedModule(CourseModule $module, array $topics = []): void
    {
        $this->reserveDayModules[$module->id] = $module;
        $this->reserveDayTopics[$module->id] = collect($this->reserveDayTopics[$module->id] ?? [])
            ->merge($topics)
            ->map(fn ($topic): string => trim((string) $topic))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $this->reserveStudiedModules[$module->id] ??= $module;
    }

    /**
     * Revisão e questões usam as matérias estudadas no próprio dia. Em dias sem teoria
     * (fim do conteúdo ou sábado só de prática), fazem rodízio entre todas as matérias
     * já estudadas, para que os dias seguidos não repitam sempre a mesma revisão.
     */
    protected function resolveReserveReferenceModules(): array
    {
        if ($this->reserveDayModules !== []) {
            return array_values($this->reserveDayModules);
        }

        $studied = array_values($this->reserveStudiedModules);
        $count = count($studied);

        if ($count === 0) {
            return [];
        }

        $take = min(self::REVIEW_SUBJECTS_PER_DAY, $count);
        $selected = [];

        for ($offset = 0; $offset < $take; $offset++) {
            $selected[] = $studied[($this->reserveRotationCursor + $offset) % $count];
        }

        $this->reserveRotationCursor = ($this->reserveRotationCursor + $take) % $count;

        return $selected;
    }

    protected function makeItemTitle(string $type, string $moduleName, int $blockNumber): string
    {
        return match ($type) {
            'basic' => 'Bloco '.$blockNumber.' · Matéria Básica: '.$moduleName,
            'specific' => 'Bloco '.$blockNumber.' · Conhecimentos Específicos: '.$moduleName,
            'complementary' => 'Bloco '.$blockNumber.' · Conhecimentos Complementares: '.$moduleName,
            'review' => 'Bloco '.$blockNumber.' · Revisão: '.$moduleName,
            'questions' => 'Bloco '.$blockNumber.' · Resolução de Questões: '.$moduleName,
            default => 'Bloco '.$blockNumber.' · '.$moduleName,
        };
    }

    protected function makeItemDescription(string $type, string $moduleName, string $dayKey, int $estimatedMinutes, array $lessonNames = []): string
    {
        $durationLabel = $estimatedMinutes.' minutos';
        $lessonLabel = $this->summarizeLessonNames($lessonNames);
        $lessonSuffix = $lessonLabel ? ' Aulas do bloco: '.$lessonLabel.'.' : '';

        return match ($type) {
            'basic' => 'Bloco de até '.$durationLabel.' para estudar '.$moduleName.'.'.$lessonSuffix,
            'specific' => 'Bloco de até '.$durationLabel.' para avançar em conhecimentos específicos com foco em '.$moduleName.'.'.$lessonSuffix,
            'complementary' => 'Bloco de até '.$durationLabel.' para avançar em conhecimentos complementares com foco em '.$moduleName.'.'.$lessonSuffix,
            'review' => $dayKey === 'saturday'
                ? 'Sábado de revisão com reserva de até '.$durationLabel.' para retomar pontos-chave de '.$moduleName.' com foco em fixação.'
                : 'Bloco de revisão com reserva de até '.$durationLabel.' para reforçar a retenção em '.$moduleName.'.',
            'questions' => 'Bloco de resolução de questões com reserva de até '.$durationLabel.' para aplicar na prática o conteúdo de '.$moduleName.'.',
            default => 'Bloco de estudo planejado para manter consistência até a prova.',
        };
    }

    protected function summarizeLessonNames(array $lessonNames): string
    {
        $lessonNames = array_values(array_filter(array_map(fn ($name) => trim((string) $name), $lessonNames)));

        return match (count($lessonNames)) {
            0 => '',
            1 => $lessonNames[0],
            default => implode('; ', $lessonNames),
        };
    }

    protected function normalizeModuleType(?string $type): string
    {
        return match ($type) {
            'other' => 'complementary',
            default => $type ?: 'complementary',
        };
    }

    protected function moduleSubject(CourseModule $module): string
    {
        $name = trim($module->name);
        $subject = Str::before($name, ' - ');

        return Str::of($subject !== '' ? $subject : $name)
            ->lower()
            ->ascii()
            ->squish()
            ->value();
    }
}
