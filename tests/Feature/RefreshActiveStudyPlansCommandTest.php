<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseModuleTrack;
use App\Models\Lesson;
use App\Models\StudyPlan;
use App\Models\StudyPlanItem;
use App\Models\StudyTrack;
use App\Models\User;
use App\Services\StudyPlanGenerator;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefreshActiveStudyPlansCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_active_lessons_command_updates_lesson_links_without_regenerating_the_plan(): void
    {
        $course = Course::factory()->create();
        $module = CourseModule::factory()->for($course)->create([
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 45,
            'sort_order' => 1,
        ]);
        $track = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Classes de Palavras',
            'slug' => 'classes-de-palavras',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $track->courses()->syncWithoutDetaching([$course->id => ['sort_order' => 1]]);
        $lessons = collect([
            ['Classes de Palavras - Substantivo e Adjetivo', 10],
            ['Classes de Palavras - Advérbio', 11],
            ['Classes de palavras - Conjunção subordinativa adverbial', 16],
            ['Classes de palavras - Conjunção integrante', 8],
        ])->map(fn (array $payload, int $index): Lesson => Lesson::factory()->create([
            'course_id' => null,
            'course_module_id' => null,
            'course_module_track_id' => null,
            'title' => $payload[0],
            'duration_seconds' => $payload[1] * 60,
            'sort_order' => $index + 1,
            'status' => 'published',
        ]));

        foreach ($lessons as $index => $lesson) {
            $track->lessons()->attach($lesson->id, ['sort_order' => $index + 1]);
        }

        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $plan = StudyPlan::factory()->for($student, 'user')->for($course)->create([
            'status' => 'active',
        ]);
        $item = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => '2026-09-10',
            'week_number' => 1,
            'day_of_week' => 'thursday',
            'title' => 'Bloco 1 · Matéria Básica: Português',
            'description' => 'Bloco de até 45 minutos para estudar Português. Aulas do bloco: '.$lessons->pluck('title')->join(', ').'.',
            'type' => 'basic',
            'estimated_minutes' => 45,
            'sort_order' => 1,
        ]);

        $this->artisan('study-plans:sync-active-lessons', [
            '--dry-run' => true,
        ])->assertExitCode(0);

        $this->assertSame([], $item->fresh()->lessons()->pluck('lessons.id')->all());

        $this->artisan('study-plans:sync-active-lessons')
            ->expectsOutput('Planos ativos sincronizados: 1 de 1.')
            ->assertExitCode(0);

        $this->assertSame(
            $lessons->pluck('id')->all(),
            $item->fresh()->lessons()->pluck('lessons.id')->all(),
        );
        $this->assertTrue($item->fresh()->scheduled_date->isSameDay('2026-09-10'));
    }

    public function test_command_refreshes_active_plans_with_current_official_track(): void
    {
        $course = Course::factory()->create([
            'name' => 'Secretário de Unidade Escolar',
        ]);
        $module = CourseModule::factory()->for($course)->create([
            'name' => 'Conhecimentos Básicos - Legislação',
            'type' => 'basic',
            'workload_minutes' => 70,
            'sort_order' => 1,
        ]);
        $track = StudyTrack::factory()->for($course)->create([
            'name' => 'Trilha Oficial - Secretário de Unidade Escolar',
        ]);
        $track->modules()->sync([
            $module->id => ['weight' => 1, 'sort_order' => 1],
        ]);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $plan = StudyPlan::factory()->for($student, 'user')->for($course)->create([
            'study_track_id' => null,
            'total_required_minutes' => 35,
            'available_days' => ['monday', 'tuesday', 'wednesday'],
            'available_minutes_by_day' => [
                'monday' => 120,
                'tuesday' => 120,
                'wednesday' => 120,
            ],
            'status' => 'active',
        ]);

        $this->artisan('study-plans:refresh-active', [
            '--dry-run' => true,
            '--course-id' => [$course->id],
        ])->assertExitCode(0);

        $this->assertSame(35, $plan->fresh()->total_required_minutes);

        $this->artisan('study-plans:refresh-active', [
            '--course-id' => [$course->id],
        ])->assertExitCode(0);

        $plan->refresh();

        $this->assertSame($track->id, $plan->study_track_id);
        $this->assertSame(70, $plan->total_required_minutes);
        $this->assertSame(70, $plan->items()->where('type', 'basic')->sum('estimated_minutes'));
    }

    public function test_command_preserves_the_next_two_weeks_when_refreshing_active_plans(): void
    {
        $course = Course::factory()->create();
        $module = CourseModule::factory()->for($course)->create([
            'type' => 'basic',
            'workload_minutes' => 180,
            'sort_order' => 1,
        ]);
        $track = StudyTrack::factory()->for($course)->create([
            'name' => 'Trilha Oficial - Curso',
        ]);
        $track->modules()->sync([
            $module->id => ['weight' => 1, 'sort_order' => 1],
        ]);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $plan = StudyPlan::factory()->for($student, 'user')->for($course)->create([
            'study_track_id' => $track->id,
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 60],
            'status' => 'active',
        ]);
        $protectedDate = now()->addWeek()->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $secondProtectedDate = now()->addWeeks(2)->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $futureDate = now()->addWeeks(3)->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $protectedItem = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => $protectedDate,
            'week_number' => 2,
            'day_of_week' => 'monday',
            'estimated_minutes' => 60,
            'sort_order' => 1,
        ]);
        $secondProtectedItem = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => $secondProtectedDate,
            'week_number' => 3,
            'day_of_week' => 'monday',
            'estimated_minutes' => 60,
            'sort_order' => 2,
        ]);
        $futureItem = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => $futureDate,
            'week_number' => 4,
            'day_of_week' => 'monday',
            'estimated_minutes' => 60,
            'sort_order' => 3,
        ]);

        CourseModule::factory()->for($course)->create([
            'type' => 'specific',
            'workload_minutes' => 60,
            'sort_order' => 2,
        ]);

        $this->artisan('study-plans:refresh-active', [
            '--course-id' => [$course->id],
        ])->assertExitCode(0);

        $this->assertTrue(StudyPlanItem::query()
            ->whereKey($protectedItem->id)
            ->whereDate('scheduled_date', $protectedDate)
            ->exists());
        $this->assertTrue(StudyPlanItem::query()
            ->whereKey($secondProtectedItem->id)
            ->whereDate('scheduled_date', $secondProtectedDate)
            ->exists());
        $this->assertDatabaseMissing('study_plan_items', [
            'id' => $futureItem->id,
        ]);
        $this->assertTrue($plan->fresh()->items()->whereDate('scheduled_date', '>=', $futureDate)->exists());
    }

    public function test_command_fills_future_with_questions_and_review_when_removed_module_has_no_replacement(): void
    {
        $course = Course::factory()->create();
        $module = CourseModule::factory()->for($course)->create([
            'type' => 'basic',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);
        $track = StudyTrack::factory()->for($course)->create([
            'name' => 'Trilha Oficial - Curso',
        ]);
        $track->modules()->sync([
            $module->id => ['weight' => 1, 'sort_order' => 1],
        ]);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $plan = StudyPlan::factory()->for($student, 'user')->for($course)->create([
            'study_track_id' => $track->id,
            'exam_date' => now()->addWeeks(6),
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 60],
            'status' => 'active',
        ]);
        $futureDate = now()->addWeek()->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $oldFutureItem = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => null,
            'scheduled_date' => $futureDate,
            'week_number' => 2,
            'day_of_week' => 'monday',
            'type' => 'basic',
            'estimated_minutes' => 60,
            'sort_order' => 1,
        ]);

        $module->forceFill(['is_active' => false])->save();
        $track->modules()->detach($module->id);

        $this->artisan('study-plans:refresh-active', [
            '--course-id' => [$course->id],
        ])->assertExitCode(0);

        $this->assertTrue(StudyPlanItem::query()
            ->whereKey($oldFutureItem->id)
            ->whereNull('course_module_id')
            ->whereDate('scheduled_date', $futureDate)
            ->where('type', 'questions')
            ->where('estimated_minutes', 60)
            ->exists());
    }

    public function test_command_replaces_removed_module_slots_from_next_week_when_new_module_exists(): void
    {
        $course = Course::factory()->create();
        $oldModule = CourseModule::factory()->for($course)->create([
            'name' => 'Módulo Removido',
            'type' => 'basic',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);
        $newModule = CourseModule::factory()->for($course)->create([
            'name' => 'Módulo Novo',
            'type' => 'specific',
            'workload_minutes' => 120,
            'sort_order' => 2,
        ]);
        $track = StudyTrack::factory()->for($course)->create([
            'name' => 'Trilha Oficial - Curso',
        ]);
        $track->modules()->sync([
            $newModule->id => ['weight' => 1, 'sort_order' => 1],
        ]);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $plan = StudyPlan::factory()->for($student, 'user')->for($course)->create([
            'study_track_id' => $track->id,
            'exam_date' => now()->addWeeks(6),
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 60],
            'status' => 'active',
        ]);
        $replaceDate = now()->addWeek()->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $completedAt = now()->subDay();
        $removedItem = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => null,
            'scheduled_date' => $replaceDate,
            'week_number' => 2,
            'day_of_week' => 'monday',
            'title' => 'Bloco 1 · Matéria Básica: Módulo Removido',
            'type' => 'basic',
            'estimated_minutes' => 60,
            'completed_at' => null,
            'sort_order' => 1,
        ]);
        $completedRemovedItem = StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $oldModule->id,
            'scheduled_date' => $replaceDate,
            'week_number' => 2,
            'day_of_week' => 'monday',
            'title' => 'Bloco 2 · Matéria Básica: Módulo Removido',
            'type' => 'basic',
            'estimated_minutes' => 60,
            'completed_at' => $completedAt,
            'sort_order' => 2,
        ]);

        $oldModule->forceFill(['is_active' => false])->save();

        $this->artisan('study-plans:refresh-active', [
            '--course-id' => [$course->id],
        ])->assertExitCode(0);

        $this->assertTrue(StudyPlanItem::query()
            ->whereKey($removedItem->id)
            ->where('course_module_id', $newModule->id)
            ->whereDate('scheduled_date', $replaceDate)
            ->where('type', 'specific')
            ->where('estimated_minutes', 60)
            ->whereNull('completed_at')
            ->exists());
        $this->assertTrue(StudyPlanItem::query()
            ->whereKey($completedRemovedItem->id)
            ->where('course_module_id', $oldModule->id)
            ->whereNotNull('completed_at')
            ->exists());
    }

    public function test_refresh_active_command_can_target_a_single_student(): void
    {
        Carbon::setTestNow('2026-08-17 09:00:00');

        try {
            $course = Course::factory()->create(['is_active' => true]);
            CourseModule::factory()->for($course)->create([
                'name' => 'Português - Crase',
                'type' => 'basic',
                'lessons' => [['name' => 'Crase', 'minutes' => 40]],
                'workload_minutes' => 40,
                'sort_order' => 1,
            ]);

            $plans = collect(range(1, 2))->map(function () use ($course): StudyPlan {
                $student = User::factory()->create();
                $student->courses()->attach($course, ['source' => 'manual']);

                return app(StudyPlanGenerator::class)->generate(
                    $student,
                    $course,
                    null,
                    '2026-09-30',
                    '2026-08-17',
                    ['monday'],
                    ['monday' => 60],
                    'balanced',
                );
            });

            $targetItemIds = $plans[0]->items()->pluck('id')->all();
            $otherItemIds = $plans[1]->items()->pluck('id')->all();

            $this->artisan('study-plans:refresh-active', [
                '--user-id' => [$plans[0]->user_id],
                '--from-date' => '2026-08-17',
            ])
                ->expectsOutput('Planos ativos atualizados: 1.')
                ->assertExitCode(0);

            $this->assertNotSame($targetItemIds, $plans[0]->items()->pluck('id')->all());
            $this->assertTrue($plans[0]->items()->exists());
            $this->assertSame($otherItemIds, $plans[1]->items()->pluck('id')->all());
        } finally {
            Carbon::setTestNow();
        }
    }
}
