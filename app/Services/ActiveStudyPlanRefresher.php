<?php

namespace App\Services;

use App\Http\Controllers\CourseCatalogController;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseModuleTrack;
use App\Models\Lesson;
use App\Models\StudyPlan;
use App\Models\StudyTrack;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ActiveStudyPlanRefresher
{
    public function __construct(
        protected StudyPlanGenerator $generator,
    ) {}

    public function refreshCourseFromNextWeek(Course $course, ?CarbonInterface $referenceDate = null): int
    {
        $replaceRemovedModulesFrom = $this->nextWeekStart($referenceDate);
        $cutoff = $this->thirdWeekStart($referenceDate);

        return $this->refreshCourseFromCutoff($course, $cutoff, $replaceRemovedModulesFrom);
    }

    public function refreshCourseFromDate(Course $course, string $fromDate): int
    {
        $cutoff = Carbon::parse($fromDate)->startOfDay();

        return $this->refreshCourseFromCutoff($course, $cutoff, $cutoff);
    }

    protected function refreshCourseFromCutoff(Course $course, CarbonInterface $cutoff, CarbonInterface $replaceRemovedModulesFrom): int
    {
        $refreshed = 0;

        $course->studyPlans()
            ->where('status', 'active')
            ->with(['course', 'studyTrack', 'user'])
            ->orderBy('id')
            ->chunkById(25, function (Collection $plans) use ($course, $cutoff, $replaceRemovedModulesFrom, &$refreshed): void {
                $officialStudyTrack = $this->officialStudyTrackFor($course);

                $plans->each(function (StudyPlan $plan) use ($course, $cutoff, $replaceRemovedModulesFrom, $officialStudyTrack, &$refreshed): void {
                    if (! $plan->user) {
                        return;
                    }

                    $this->regeneratePlan($plan, $plan->course ?: $course, $officialStudyTrack, $cutoff, $replaceRemovedModulesFrom);

                    $refreshed++;
                });
            });

        return $refreshed;
    }

    public function refreshPlanFromDate(StudyPlan $plan, string $fromDate): bool
    {
        $plan->loadMissing(['course', 'studyTrack', 'user']);

        if (! $plan->user || ! $plan->course) {
            return false;
        }

        $cutoff = Carbon::parse($fromDate)->startOfDay();
        CourseCatalogController::forgetCourseCatalogCache((int) $plan->course->id);

        $this->regeneratePlan($plan, $plan->course, $this->officialStudyTrackFor($plan->course), $cutoff, $cutoff);

        return true;
    }

    protected function regeneratePlan(
        StudyPlan $plan,
        Course $course,
        ?StudyTrack $officialStudyTrack,
        CarbonInterface $cutoff,
        CarbonInterface $replaceRemovedModulesFrom,
    ): void {
        $examDate = $plan->exam_date_confirmed && $plan->exam_date
            ? $plan->exam_date->toDateString()
            : null;

        $this->generator->regenerateFromDate(
            $plan,
            $course,
            $plan->studyTrack ?: $officialStudyTrack,
            $examDate,
            $plan->start_date?->toDateString() ?? now()->toDateString(),
            $plan->available_days ?? [],
            $plan->available_minutes_by_day ?? [],
            $plan->intensity,
            $cutoff->toDateString(),
            false,
            $replaceRemovedModulesFrom->toDateString(),
        );
    }

    public function refreshCoursesForModule(CourseModule $module): int
    {
        return $this->refreshCourses($this->coursesForModule($module));
    }

    public function courseIdsForModule(CourseModule $module): array
    {
        return $this->coursesForModule($module)
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    public function refreshCoursesForTrack(CourseModuleTrack $track): int
    {
        $track->loadMissing(['courses', 'module.courses']);

        $courses = $track->courses;

        if ($track->module) {
            $courses = $courses->merge($this->coursesForModule($track->module));
        }

        return $this->refreshCourses($courses);
    }

    public function courseIdsForTrack(CourseModuleTrack $track): array
    {
        $track->loadMissing(['courses', 'module.courses']);

        $courses = $track->courses;

        if ($track->module) {
            $courses = $courses->merge($this->coursesForModule($track->module));
        }

        return $courses
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    public function refreshCoursesForLesson(Lesson $lesson): int
    {
        $lesson->loadMissing(['course', 'modules.courses', 'tracks.courses']);

        $courses = collect();

        if ($lesson->course) {
            $courses->push($lesson->course);
        }

        foreach ($lesson->modules as $module) {
            $courses = $courses->merge($this->coursesForModule($module));
        }

        foreach ($lesson->tracks as $track) {
            $courses = $courses->merge($track->courses);
        }

        return $this->refreshCourses($courses);
    }

    public function courseIdsForLesson(Lesson $lesson): array
    {
        $lesson->loadMissing(['course', 'modules.courses', 'tracks.courses']);

        $courses = collect();

        if ($lesson->course) {
            $courses->push($lesson->course);
        }

        foreach ($lesson->modules as $module) {
            $courses = $courses->merge($this->coursesForModule($module));
        }

        foreach ($lesson->tracks as $track) {
            $courses = $courses->merge($track->courses);
        }

        return $courses
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    public function refreshCoursesByIds(array $courseIds): int
    {
        return $this->refreshCourses(Course::query()->whereKey(array_unique(array_filter($courseIds)))->get());
    }

    protected function coursesForModule(CourseModule $module): Collection
    {
        $module->loadMissing(['course', 'courses', 'studyTracks.course', 'tracks.courses']);

        $courses = $module->courses;

        if ($module->course) {
            $courses->push($module->course);
        }

        foreach ($module->studyTracks as $studyTrack) {
            if ($studyTrack->course) {
                $courses->push($studyTrack->course);
            }
        }

        foreach ($module->tracks as $track) {
            $courses = $courses->merge($track->courses);
        }

        return $courses
            ->filter()
            ->unique('id')
            ->values();
    }

    protected function refreshCourses(Collection $courses): int
    {
        return $courses
            ->filter()
            ->unique('id')
            ->sum(function (Course $course): int {
                CourseCatalogController::forgetCourseCatalogCache((int) $course->id);

                return $this->refreshCourseFromNextWeek($course);
            });
    }

    protected function officialStudyTrackFor(Course $course): ?StudyTrack
    {
        return $course->studyTracks()
            ->where('is_active', true)
            ->where('name', 'like', 'Trilha Oficial -%')
            ->orderBy('id')
            ->first();
    }

    protected function nextWeekStart(?CarbonInterface $referenceDate = null): Carbon
    {
        return ($referenceDate ? Carbon::parse($referenceDate->toDateString()) : now())
            ->startOfDay()
            ->startOfWeek(CarbonInterface::MONDAY)
            ->addWeek();
    }

    protected function thirdWeekStart(?CarbonInterface $referenceDate = null): Carbon
    {
        return ($referenceDate ? Carbon::parse($referenceDate->toDateString()) : now())
            ->startOfDay()
            ->startOfWeek(CarbonInterface::MONDAY)
            ->addWeeks(3);
    }
}
