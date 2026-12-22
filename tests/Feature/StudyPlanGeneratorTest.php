<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseModuleTrack;
use App\Models\Lesson;
use App\Models\StudyTrack;
use App\Models\User;
use App\Services\ActiveStudyPlanRefresher;
use App\Services\StudyPlanGenerator;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudyPlanGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_generator_creates_items_in_weekly_cycles(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $track = StudyTrack::factory()->create(['course_id' => $course->id]);

        $modules = collect([
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'basic', 'workload_minutes' => 180, 'sort_order' => 1]),
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'specific', 'workload_minutes' => 240, 'sort_order' => 2]),
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'questions', 'workload_minutes' => 120, 'sort_order' => 3]),
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'review', 'workload_minutes' => 120, 'sort_order' => 4]),
        ]);

        $track->modules()->sync($modules->mapWithKeys(fn ($module, $index) => [
            $module->id => ['weight' => 1, 'sort_order' => $index + 1],
        ])->all());

        $generator = app(StudyPlanGenerator::class);

        $plan = $generator->generate(
            $student,
            $course,
            $track,
            now()->addWeeks(4)->toDateString(),
            now()->toDateString(),
            ['monday', 'tuesday', 'thursday', 'saturday'],
            ['monday' => 120, 'tuesday' => 90, 'thursday' => 120, 'saturday' => 120],
            'balanced',
        );

        $this->assertGreaterThan(0, $plan->items()->count());
        $this->assertTrue($plan->items()->where('type', 'basic')->exists());
        $this->assertTrue($plan->items()->where('type', 'specific')->exists());
        $this->assertTrue($plan->items()->where('type', 'questions')->exists());
        $this->assertTrue($plan->items()->where('type', 'review')->exists());
        $this->assertGreaterThanOrEqual(1, $plan->items()->distinct('week_number')->count('week_number'));
        $this->assertTrue($plan->items()->get()->every(fn ($item) => $item->estimated_minutes <= 90));
        $this->assertTrue($plan->items()->where('day_of_week', 'saturday')->exists());
        $saturdayItems = $plan->items()->where('day_of_week', 'saturday')->orderBy('sort_order')->get()->values();
        $this->assertTrue(in_array($saturdayItems->last()->type, ['questions', 'review'], true));
    }

    public function test_generator_creates_two_daily_theory_blocks_and_finishes_tracks_in_order(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $basicModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 45,
            'sort_order' => 1,
        ]);
        $specificModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Conhecimentos Específicos',
            'type' => 'specific',
            'workload_minutes' => 15,
            'sort_order' => 2,
        ]);

        $firstBasicTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $basicModule->id,
            'name' => 'Classe de palavras',
            'slug' => 'classe-de-palavras',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $secondBasicTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $basicModule->id,
            'name' => 'Interpretação',
            'slug' => 'interpretacao',
            'sort_order' => 2,
            'status' => 'published',
        ]);
        $specificTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $specificModule->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento',
            'sort_order' => 1,
            'status' => 'published',
        ]);

        $basicLessons = collect([
            ['Classe de palavras - Aula 1', 15, $firstBasicTrack],
            ['Classe de palavras - Aula 2', 15, $firstBasicTrack],
            ['Interpretação - Aula 1', 15, $secondBasicTrack],
        ])->map(function (array $payload, int $index): Lesson {
            $lesson = Lesson::factory()->create([
                'title' => $payload[0],
                'duration_seconds' => $payload[1] * 60,
                'sort_order' => $index + 1,
                'status' => 'published',
            ]);
            $payload[2]->lessons()->attach($lesson->id, ['sort_order' => $index + 1]);

            return $lesson;
        });
        $specificLesson = Lesson::factory()->create([
            'title' => 'Atendimento - Aula 1',
            'duration_seconds' => 15 * 60,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $specificTrack->lessons()->attach($specificLesson->id, ['sort_order' => 1]);

        $startDate = now()->next('monday');
        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->copy()->addDay()->toDateString(),
            $startDate->toDateString(),
            ['monday', 'tuesday'],
            ['monday' => 90, 'tuesday' => 90],
            'balanced',
        );

        $mondayTheory = $plan->items()
            ->where('day_of_week', 'monday')
            ->whereIn('type', ['basic', 'specific', 'complementary'])
            ->orderBy('sort_order')
            ->get()
            ->values();
        $this->assertGreaterThanOrEqual(2, $mondayTheory->count());
        $this->assertSame(['basic', 'specific'], $mondayTheory->take(2)->pluck('type')->all());
        $this->assertStringContainsString('Classe de palavras - Aula 1', $mondayTheory[0]->description);
        $this->assertStringContainsString('Classe de palavras - Aula 2', $mondayTheory[0]->description);
        $this->assertStringNotContainsString('Interpretação - Aula 1', $mondayTheory[0]->description);
        $this->assertStringContainsString('Atendimento - Aula 1', $mondayTheory[1]->description);

        $this->assertStringContainsString('Interpretação - Aula 1', $plan->items()
            ->whereIn('type', ['basic', 'specific', 'complementary'])
            ->orderBy('scheduled_date')
            ->orderBy('sort_order')
            ->get()
            ->pluck('description')
            ->implode(' '));
        $this->assertSame($basicLessons->pluck('id')->push($specificLesson->id)->sort()->values()->all(), $plan->items()
            ->with('lessons')
            ->get()
            ->flatMap(fn ($item) => $item->lessons->pluck('id'))
            ->unique()
            ->sort()
            ->values()
            ->all());
    }

    public function test_start_here_module_is_not_added_to_study_plan(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $startHereModule = CourseModule::query()
            ->where('name', 'Comece por aqui')
            ->firstOrFail();
        $startHereModule->forceFill([
            'workload_minutes' => 120,
            'lessons' => [
                ['name' => 'Como usar a plataforma', 'minutes' => 60],
                ['name' => 'Links importantes', 'minutes' => 60],
            ],
        ])->save();

        $regularModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->next('monday')->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday'],
            ['monday' => 180],
            'balanced',
        );

        $this->assertSame(60, $plan->total_required_minutes);
        $this->assertFalse($plan->items()->where('course_module_id', $startHereModule->id)->exists());
        $this->assertTrue($plan->items()->where('course_module_id', $regularModule->id)->exists());
    }

    public function test_generator_publishes_ready_lessons_and_attaches_them_to_plan_items(): void
    {
        $course = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Informática',
            'type' => 'basic',
            'workload_minutes' => 15,
            'sort_order' => 1,
            'lessons' => [
                ['name' => 'Windows 10 - Recursos e configurações', 'minutes' => 15],
            ],
        ]);
        $lesson = Lesson::query()->create([
            'course_id' => null,
            'course_module_id' => null,
            'course_module_track_id' => null,
            'title' => '01 - Windows 10 - Recursos e configurações',
            'slug' => 'windows-10-recursos-configuracoes',
            'description' => 'Aula com mídia pronta.',
            'type' => 'video',
            'duration_seconds' => 900,
            'sort_order' => 1,
            'status' => 'draft',
            'source_status' => 'media_ready',
            'panda_video_id' => 'panda-windows-ready',
        ]);
        $module->onlineLessons()->attach($lesson->id, ['sort_order' => 1]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->next('monday')->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday'],
            ['monday' => 60],
            'balanced',
        );

        $item = $plan->items()->where('course_module_id', $module->id)->firstOrFail();

        $this->assertSame('published', $lesson->fresh()->status);
        $this->assertTrue($item->lessons()->whereKey($lesson->id)->exists());
    }

    public function test_sync_replaces_stale_plan_lesson_links_with_the_planned_ready_lesson(): void
    {
        $course = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 30,
            'sort_order' => 1,
            'lessons' => [
                ['name' => 'Classes de palavras', 'minutes' => 30],
                ['name' => 'Pontuação - Parte 01', 'minutes' => 30],
            ],
        ]);

        $classesLesson = Lesson::factory()->create([
            'title' => '01 - Classes de palavras',
            'duration_seconds' => 1800,
            'sort_order' => 1,
            'status' => 'draft',
            'source_status' => 'media_ready',
            'panda_video_id' => 'classes-ready',
        ]);
        $punctuationLesson = Lesson::factory()->create([
            'title' => '02 - Pontuação - Parte 01',
            'duration_seconds' => 1800,
            'sort_order' => 2,
            'status' => 'published',
            'source_status' => 'media_ready',
            'panda_video_id' => 'pontuacao-ready',
        ]);

        $module->onlineLessons()->sync([
            $classesLesson->id => ['sort_order' => 1],
            $punctuationLesson->id => ['sort_order' => 2],
        ]);

        $plan = $student->studyPlans()->create([
            'course_id' => $course->id,
            'name' => 'Plano Português',
            'exam_date' => now()->addWeek(),
            'exam_date_confirmed' => true,
            'start_date' => now(),
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 30],
            'total_available_minutes' => 30,
            'total_required_minutes' => 30,
            'intensity' => 'balanced',
            'status' => 'active',
            'viability_status' => 'good',
            'viability_message' => 'ok',
            'generated_at' => now(),
        ]);
        $item = $plan->items()->create([
            'course_module_id' => $module->id,
            'scheduled_date' => now()->toDateString(),
            'week_number' => 1,
            'day_of_week' => 'monday',
            'title' => 'Bloco 1 · Matéria Básica: Português',
            'description' => 'Bloco de até 30 minutos.',
            'type' => 'basic',
            'estimated_minutes' => 30,
            'sort_order' => 1,
        ]);
        $item->lessons()->sync([$punctuationLesson->id => ['sort_order' => 1]]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame('published', $classesLesson->fresh()->status);
        $this->assertSame([$classesLesson->id], $item->fresh()->lessons()->pluck('lessons.id')->all());
    }

    public function test_sync_published_lessons_restores_links_for_legacy_items_without_module_id(): void
    {
        $course = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => null,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);
        $course->modules()->syncWithoutDetaching([$module->id => ['sort_order' => 1]]);

        $lessons = collect([
            ['Classes de Palavras - Substantivo e Adjetivo', 10],
            ['Classes de Palavras - Advérbio', 11],
            ['Classe de palavras - Conjunção coordenativa', 16],
        ])->map(function (array $payload, int $index): Lesson {
            return Lesson::factory()->create([
                'title' => $payload[0],
                'duration_seconds' => $payload[1] * 60,
                'sort_order' => $index + 1,
                'status' => 'published',
            ]);
        });

        $module->onlineLessons()->sync($lessons->mapWithKeys(fn (Lesson $lesson, int $index): array => [
            $lesson->id => ['sort_order' => $index + 1],
        ])->all());

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $item = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => null,
            'title' => 'Bloco 1 · Matéria Básica: Português',
            'description' => 'Bloco de até 21 minutos. Aulas do bloco: Classes de Palavras - Substantivo e Adjetivo; Classes de Palavras - Advérbio.',
            'type' => 'basic',
            'estimated_minutes' => 21,
            'sort_order' => 1,
        ]);
        $nextItem = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => null,
            'title' => 'Bloco 2 · Matéria Básica: Português',
            'description' => 'Bloco de até 27 minutos. Aulas do bloco: Classes de Palavras - Advérbio; Classe de palavras - Conjunção coordenativa.',
            'type' => 'basic',
            'estimated_minutes' => 27,
            'sort_order' => 2,
        ]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame($lessons->take(2)->pluck('id')->all(), $item->fresh()->lessons()->pluck('lessons.id')->all());
        $this->assertSame([$lessons[2]->id], $nextItem->fresh()->lessons()->pluck('lessons.id')->all());
    }

    public function test_sync_published_lessons_matches_generic_eca_plan_items_by_track_context_and_number(): void
    {
        $course = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Legislação',
            'type' => 'specific',
            'workload_minutes' => 120,
            'sort_order' => 1,
        ]);
        $track = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Estatuto da Criança e do Adolescente',
            'slug' => 'estatuto-da-crianca-e-do-adolescente',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $track->courses()->syncWithoutDetaching([$course->id => ['sort_order' => 1]]);

        $lessons = collect([
            ['01 - Disposições Preliminares', 1],
            ['05 - Eca Parte 1', 5],
            ['05 - Eca Parte 2', 5],
            ['05 - Eca Parte 3', 5],
        ])->map(function (array $payload): Lesson {
            return Lesson::factory()->create([
                'title' => $payload[0],
                'duration_seconds' => 900,
                'sort_order' => $payload[1],
                'status' => 'published',
                'panda_video_id' => 'panda-'.Str::slug($payload[0]),
                'source_status' => 'media_ready',
            ]);
        });

        $track->lessons()->sync($lessons->mapWithKeys(fn (Lesson $lesson): array => [
            $lesson->id => ['sort_order' => $lesson->sort_order],
        ])->all());

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $item = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'title' => 'Bloco 1 · Conhecimentos Específicos: Legislação',
            'description' => 'Bloco de até 90 minutos para avançar em Legislação. Aulas do bloco: 01 - ECA.; 5 - ECA..',
            'type' => 'specific',
            'estimated_minutes' => 90,
            'sort_order' => 1,
        ]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame(
            $lessons->pluck('id')->all(),
            $item->fresh()->lessons()->pluck('lessons.id')->all(),
        );
    }

    public function test_sync_published_lessons_does_not_match_generic_legal_acronym_without_specific_track_context(): void
    {
        $course = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Legislação',
            'type' => 'specific',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);
        $ecaTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Estatuto da Criança e do Adolescente',
            'slug' => 'estatuto-da-crianca-e-do-adolescente',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Lei de Improbidade Administrativa',
            'slug' => 'lei-de-improbidade-administrativa',
            'sort_order' => 2,
            'status' => 'published',
        ]);
        $ecaLesson = Lesson::factory()->create([
            'title' => '01 - Disposições Preliminares',
            'duration_seconds' => 900,
            'sort_order' => 1,
            'status' => 'published',
            'panda_video_id' => 'panda-eca-01',
            'source_status' => 'media_ready',
        ]);
        $ecaTrack->lessons()->attach($ecaLesson->id, ['sort_order' => 1]);

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $item = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'title' => 'Bloco 1 · Conhecimentos Específicos: Legislação',
            'description' => 'Bloco de até 60 minutos para avançar em Legislação. Aulas do bloco: 01 - LIA.',
            'type' => 'specific',
            'estimated_minutes' => 60,
            'sort_order' => 1,
        ]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame([], $item->fresh()->lessons()->pluck('lessons.id')->all());
    }

    public function test_sync_matches_lesson_names_exactly_without_treating_part_one_as_other_parts(): void
    {
        $course = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);
        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Conhecimentos Específicos',
            'type' => 'specific',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);
        $partOne = Lesson::factory()->create([
            'title' => 'Redação Oficial - Parte I',
            'duration_seconds' => 1800,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $partTwo = Lesson::factory()->create([
            'title' => 'Redação Oficial - Parte II',
            'duration_seconds' => 1800,
            'sort_order' => 2,
            'status' => 'published',
        ]);
        $module->onlineLessons()->sync([
            $partOne->id => ['sort_order' => 1],
            $partTwo->id => ['sort_order' => 2],
        ]);
        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $item = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'title' => 'Bloco 1 · Conhecimentos Específicos: Redação Oficial',
            'description' => 'Bloco de até 30 minutos. Aulas do bloco: Redação Oficial - Parte II.',
            'type' => 'specific',
            'estimated_minutes' => 30,
        ]);
        $item->lessons()->sync([$partOne->id => ['sort_order' => 1]]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame([$partTwo->id], $item->fresh()->lessons()->pluck('lessons.id')->all());
    }

    public function test_generator_uses_calendar_weeks_from_monday_to_sunday(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        collect([
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'basic', 'workload_minutes' => 420, 'sort_order' => 1]),
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'specific', 'workload_minutes' => 420, 'sort_order' => 2]),
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'review', 'workload_minutes' => 240, 'sort_order' => 3]),
            CourseModule::factory()->create(['course_id' => $course->id, 'type' => 'questions', 'workload_minutes' => 240, 'sort_order' => 4]),
        ]);

        $generator = app(StudyPlanGenerator::class);
        $startDate = now()->startOfWeek(CarbonInterface::MONDAY)->addDays(2);
        $examDate = $startDate->copy()->addWeek()->endOfWeek(CarbonInterface::SUNDAY);

        $plan = $generator->generate(
            $student,
            $course,
            null,
            $examDate->toDateString(),
            $startDate->toDateString(),
            ['wednesday', 'thursday', 'friday', 'saturday', 'monday'],
            ['wednesday' => 60, 'thursday' => 60, 'friday' => 60, 'saturday' => 60, 'monday' => 60],
            'balanced',
        );

        $wednesdayItem = $plan->items()->where('day_of_week', 'wednesday')->first();
        $mondayItem = $plan->items()->where('day_of_week', 'monday')->first();

        $this->assertNotNull($wednesdayItem);
        $this->assertNotNull($mondayItem);
        $this->assertSame(1, $wednesdayItem->week_number);
        $this->assertSame(2, $mondayItem->week_number);
    }

    public function test_generator_keeps_two_strong_theory_blocks_before_practice_when_day_has_more_time(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $firstModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Interpretação de Texto',
            'type' => 'basic',
            'workload_minutes' => 90,
            'sort_order' => 1,
        ]);

        $secondModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Direito Administrativo - Atos',
            'type' => 'specific',
            'workload_minutes' => 120,
            'sort_order' => 2,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addWeek()->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday'],
            ['monday' => 180],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame([$firstModule->id, $secondModule->id], $items->take(2)->pluck('course_module_id')->all());
        $this->assertSame(['basic', 'specific'], $items->take(2)->pluck('type')->all());
        $this->assertTrue($items[0]->estimated_minutes > 0);
        $this->assertTrue($items[1]->estimated_minutes > 0);
    }

    public function test_generator_limits_practice_reserve_so_all_lessons_fit_before_exam(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 150,
            'sort_order' => 1,
            'lessons' => [
                ['name' => 'Aula 01', 'minutes' => 50],
                ['name' => 'Aula 02', 'minutes' => 50],
                ['name' => 'Aula 03', 'minutes' => 50],
            ],
        ]);

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->copy()->addDays(2)->toDateString(),
            $startDate->toDateString(),
            ['monday', 'tuesday', 'wednesday'],
            ['monday' => 100, 'tuesday' => 100, 'wednesday' => 100],
            'balanced',
        );

        $theoryItems = $plan->items()
            ->where('course_module_id', $module->id)
            ->where('type', 'basic')
            ->orderBy('sort_order')
            ->get();

        $this->assertSame(150, $theoryItems->sum('estimated_minutes'));
        $descriptions = $theoryItems->pluck('description')->implode(' ');

        $this->assertStringContainsString('Aula 01', $descriptions);
        $this->assertStringContainsString('Aula 02', $descriptions);
        $this->assertStringContainsString('Aula 03', $descriptions);
        $this->assertSame(60, $plan->items()->whereIn('type', ['questions', 'review'])->sum('estimated_minutes'));
    }

    public function test_generator_moves_whole_lesson_later_when_it_does_not_fit_in_remaining_time(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Classe de Palavras',
            'type' => 'basic',
            'lessons' => [
                ['name' => 'Classe de Palavras - Aula 1', 'minutes' => 50],
                ['name' => 'Classe de Palavras - Aula 2', 'minutes' => 15],
            ],
            'workload_minutes' => 65,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->startOfWeek(CarbonInterface::MONDAY)->addDay()->toDateString(),
            now()->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
            ['monday', 'tuesday'],
            ['monday' => 90, 'tuesday' => 60],
            'balanced',
        );

        $mondayItems = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame($module->id, $mondayItems[0]->course_module_id);
        $this->assertSame(65, $mondayItems[0]->estimated_minutes);
        $this->assertStringContainsString('Classe de Palavras - Aula 1', $mondayItems[0]->description);
        $this->assertStringContainsString('Classe de Palavras - Aula 2', $mondayItems[0]->description);
        $this->assertStringNotContainsString('Continuação:', $mondayItems[0]->description);
    }

    public function test_lesson_block_only_includes_lessons_that_fit_inside_available_minutes(): void
    {
        $module = CourseModule::factory()->create([
            'name' => 'Matemática',
            'type' => 'basic',
        ]);
        $generator = app(StudyPlanGenerator::class);
        $method = new \ReflectionMethod($generator, 'buildLessonBlock');
        $method->setAccessible(true);

        $block = $method->invoke($generator, $module, 20, [
            'index' => 0,
            'lessons' => [
                ['name' => 'Operações com Frações - Parte II', 'minutes' => 15],
                ['name' => 'Operações com Frações - Parte III', 'minutes' => 16],
            ],
        ]);

        $this->assertSame(15, $block['minutes']);
        $this->assertSame(['Operações com Frações - Parte II'], $block['lesson_names']);
        $this->assertSame(1, $block['state']['index']);
    }

    public function test_generator_keeps_daily_questions_and_review_at_ten_minutes_each_when_day_has_one_hour(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Classes de Palavras',
            'type' => 'basic',
            'lessons' => [
                ['name' => 'Substantivo', 'minutes' => 15],
                ['name' => 'Adjetivo', 'minutes' => 15],
                ['name' => 'Advérbio', 'minutes' => 10],
            ],
            'workload_minutes' => 40,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->next('monday')->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday'],
            ['monday' => 60],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['basic', 'questions', 'review'], $items->pluck('type')->all());
        $this->assertSame([40, 10, 10], $items->pluck('estimated_minutes')->all());
    }

    public function test_generator_prefers_basic_and_specific_or_complementary_theory_blocks_on_the_same_day_when_possible(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Classes de Palavras',
            'type' => 'basic',
            'lessons' => [
                ['name' => 'Substantivo', 'minutes' => 20],
                ['name' => 'Adjetivo', 'minutes' => 20],
            ],
            'workload_minutes' => 40,
            'sort_order' => 1,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Direito Administrativo - Atos',
            'type' => 'specific',
            'lessons' => [
                ['name' => 'Conceitos iniciais', 'minutes' => 20],
                ['name' => 'Requisitos', 'minutes' => 20],
            ],
            'workload_minutes' => 40,
            'sort_order' => 2,
        ]);

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->toDateString(),
            $startDate->toDateString(),
            ['monday'],
            ['monday' => 60],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['basic', 'specific', 'questions', 'review'], $items->pluck('type')->all());
        $this->assertSame([20, 20, 10, 10], $items->pluck('estimated_minutes')->all());
    }

    public function test_generator_uses_remaining_time_for_larger_questions_and_review_after_two_theory_blocks(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Classe de Palavras',
            'type' => 'basic',
            'lessons' => [
                ['name' => 'Substantivo e Adjetivo', 'minutes' => 10],
                ['name' => 'Advérbio', 'minutes' => 11],
                ['name' => 'Conjunção coordenativa', 'minutes' => 16],
            ],
            'workload_minutes' => 37,
            'sort_order' => 1,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Legislação - Lei Orgânica',
            'type' => 'specific',
            'lessons' => [
                ['name' => 'Lei Orgânica', 'minutes' => 35],
            ],
            'workload_minutes' => 35,
            'sort_order' => 2,
        ]);

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->toDateString(),
            $startDate->toDateString(),
            ['monday'],
            ['monday' => 120],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['basic', 'specific', 'questions', 'review'], $items->pluck('type')->all());
        $this->assertSame([37, 35, 15, 15], $items->pluck('estimated_minutes')->all());
    }

    public function test_generator_reduces_practice_reserve_to_keep_basic_and_specific_blocks_when_they_fit_the_day(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Interpretação',
            'type' => 'basic',
            'lessons' => [
                ['name' => 'Interpretação de textos', 'minutes' => 50],
            ],
            'workload_minutes' => 50,
            'sort_order' => 1,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Arquivologia',
            'type' => 'specific',
            'lessons' => [
                ['name' => '01 - Conceitos Iniciais de Arquivologia', 'minutes' => 45],
            ],
            'workload_minutes' => 45,
            'sort_order' => 2,
        ]);

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->toDateString(),
            $startDate->toDateString(),
            ['monday'],
            ['monday' => 120],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['basic', 'questions', 'review'], $items->pluck('type')->all());
        $this->assertSame([50, 15, 15], $items->pluck('estimated_minutes')->all());
    }

    public function test_generator_interleaves_theory_types_without_breaking_each_module_sequence(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $basicModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Interpretação',
            'type' => 'basic',
            'workload_minutes' => 120,
            'sort_order' => 1,
        ]);

        $specificModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Direito Administrativo - Atos',
            'type' => 'specific',
            'workload_minutes' => 120,
            'sort_order' => 2,
        ]);

        $complementaryModule = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Informática - Excel',
            'type' => 'complementary',
            'workload_minutes' => 120,
            'sort_order' => 3,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addWeek()->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday', 'tuesday'],
            ['monday' => 240, 'tuesday' => 240],
            'balanced',
        );

        $items = $plan->items()
            ->whereIn('type', ['basic', 'specific', 'complementary'])
            ->orderBy('sort_order')
            ->get()
            ->values();

        $this->assertSame([$basicModule->id, $specificModule->id], $items->take(2)->pluck('course_module_id')->all());
        $this->assertSame(['basic', 'specific'], $items->take(2)->pluck('type')->all());
        $this->assertTrue($items->contains('course_module_id', $complementaryModule->id));
        $this->assertTrue($items->every(fn ($item): bool => $item->estimated_minutes > 0));
    }

    public function test_generator_respects_track_order_and_finishes_current_track_before_next_track(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Conhecimentos Específicos',
            'type' => 'specific',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);

        $administrationTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Administração Pública',
            'slug' => 'administracao-publica',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $biddingTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Licitação',
            'slug' => 'licitacao',
            'sort_order' => 2,
            'status' => 'published',
        ]);

        foreach (['Administração Pública 01', 'Administração Pública 02', 'Administração Pública 03'] as $index => $title) {
            $lesson = Lesson::factory()->create([
                'title' => $title,
                'duration_seconds' => 900,
                'sort_order' => $index + 1,
                'status' => 'published',
            ]);
            $administrationTrack->lessons()->attach($lesson->id, ['sort_order' => $index + 1]);
        }

        $biddingLesson = Lesson::factory()->create([
            'title' => 'Licitação 01',
            'duration_seconds' => 900,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $biddingTrack->lessons()->attach($biddingLesson->id, ['sort_order' => 1]);

        $startDate = now()->startOfWeek(CarbonInterface::MONDAY);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->copy()->addDays(5)->toDateString(),
            $startDate->toDateString(),
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'],
            ['monday' => 40, 'tuesday' => 40, 'wednesday' => 40, 'thursday' => 40, 'friday' => 40, 'saturday' => 40],
            'balanced',
        );

        $theoryDescriptions = $plan->items()
            ->where('type', 'specific')
            ->orderBy('sort_order')
            ->pluck('description')
            ->values();
        $theoryTitles = $plan->items()
            ->where('type', 'specific')
            ->orderBy('sort_order')
            ->pluck('title')
            ->values();

        $this->assertSame('Bloco 1 · Conhecimentos Específicos: Administração Pública', $theoryTitles[0]);
        $this->assertStringNotContainsString('Conhecimentos Específicos: Conhecimentos Específicos', $theoryTitles->implode(' | '));
        $plannedLessons = $theoryDescriptions->implode(' | ');
        $this->assertStringContainsString('Administração Pública 01', $plannedLessons);
        $this->assertStringContainsString('Administração Pública 02', $plannedLessons);
        $this->assertStringContainsString('Administração Pública 03', $plannedLessons);
        $this->assertStringContainsString('Licitação 01', $plannedLessons);
        $this->assertLessThan(
            mb_strpos($plannedLessons, 'Licitação 01'),
            mb_strpos($plannedLessons, 'Administração Pública 03'),
        );
    }

    public function test_questions_block_indicates_the_subjects_and_topics_studied_that_day(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 30,
            'sort_order' => 1,
        ]);
        $track = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Classes de Palavras',
            'slug' => 'classes-de-palavras',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $lesson = Lesson::factory()->create([
            'title' => 'Substantivo',
            'duration_seconds' => 1200,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $track->lessons()->attach($lesson->id, ['sort_order' => 1]);

        $startDate = now()->startOfWeek(CarbonInterface::MONDAY);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->toDateString(),
            $startDate->toDateString(),
            ['monday'],
            ['monday' => 60],
            'balanced',
        );

        $questions = $plan->items()->where('type', 'questions')->orderBy('sort_order')->firstOrFail();

        $this->assertSame('Resolva questões de Português (Classes de Palavras).', $questions->description);
    }

    public function test_legacy_questions_block_description_is_shown_as_a_topic_indication(): void
    {
        $item = new \App\Models\StudyPlanItem([
            'type' => 'questions',
            'description' => 'Reserva de até 15 minutos. Dica: resolva as questões de fixação da IA nas aulas de Português e Matemática e complemente com o Banco de Questões.',
        ]);

        $this->assertSame('Resolva questões de Português e Matemática.', $item->display_description);

        $item->description = 'Reserva de até 15 minutos. Dica: resolva as questões de fixação da IA nas aulas já estudadas e complemente com o Banco de Questões.';

        $this->assertSame('Resolva questões das matérias já estudadas.', $item->display_description);
    }

    public function test_sync_published_lessons_attaches_every_track_lesson_that_fits_inside_one_plan_block(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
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

        $lessons = collect([
            ['Classes de Palavras - Substantivo e Adjetivo', 10],
            ['Classes de Palavras - Advérbio', 11],
            ['Classes de palavras - Conjunção subordinativa adverbial', 16],
            ['Classes de palavras - Conjunção integrante', 8],
        ])->map(function (array $payload, int $index): Lesson {
            return Lesson::factory()->create([
                'course_id' => null,
                'course_module_id' => null,
                'course_module_track_id' => null,
                'title' => $payload[0],
                'duration_seconds' => $payload[1] * 60,
                'sort_order' => $index + 1,
                'status' => 'published',
            ]);
        });

        foreach ($lessons as $index => $lesson) {
            $track->lessons()->attach($lesson->id, ['sort_order' => $index + 1]);
        }

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $item = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => now()->toDateString(),
            'week_number' => 1,
            'day_of_week' => strtolower(now()->englishDayOfWeek),
            'title' => 'Bloco 1 · Matéria Básica: Português',
            'description' => 'Bloco de até 45 minutos para estudar Português.',
            'type' => 'basic',
            'estimated_minutes' => 45,
            'sort_order' => 1,
        ]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);
        $item->load('lessons');

        $this->assertSame($lessons->pluck('id')->all(), $item->lessons->pluck('id')->all());
    }

    public function test_sync_published_lessons_uses_course_scope_without_repeating_stale_global_lessons(): void
    {
        $course = Course::factory()->create();
        $otherCourse = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 40,
            'sort_order' => 1,
        ]);
        $track = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Interpretação',
            'slug' => 'interpretacao',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $module->courses()->attach([
            $course->id => ['sort_order' => 1],
            $otherCourse->id => ['sort_order' => 1],
        ]);
        $track->courses()->attach([
            $course->id => ['sort_order' => 1],
            $otherCourse->id => ['sort_order' => 1],
        ]);

        $firstLesson = Lesson::factory()->create([
            'title' => 'Interpretação - Aula 01',
            'duration_seconds' => 20 * 60,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $secondLesson = Lesson::factory()->create([
            'title' => 'Interpretação - Aula 02',
            'duration_seconds' => 20 * 60,
            'sort_order' => 2,
            'status' => 'published',
        ]);
        $staleLesson = Lesson::factory()->create([
            'title' => 'Interpretação - Aula antiga',
            'duration_seconds' => 20 * 60,
            'sort_order' => 3,
            'status' => 'published',
        ]);

        $module->onlineLessons()->attach([
            $firstLesson->id => ['sort_order' => 1],
            $secondLesson->id => ['sort_order' => 2],
            $staleLesson->id => ['sort_order' => 3],
        ]);
        $track->lessons()->attach([
            $firstLesson->id => ['sort_order' => 1],
            $secondLesson->id => ['sort_order' => 2],
            $staleLesson->id => ['sort_order' => 3],
        ]);
        DB::table('course_module_track_lesson_course')->insert([
            [
                'course_id' => $course->id,
                'course_module_track_id' => $track->id,
                'lesson_id' => $firstLesson->id,
                'sort_order' => 1,
                'status' => 'published',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'course_id' => $course->id,
                'course_module_track_id' => $track->id,
                'lesson_id' => $secondLesson->id,
                'sort_order' => 2,
                'status' => 'published',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'course_id' => $otherCourse->id,
                'course_module_track_id' => $track->id,
                'lesson_id' => $staleLesson->id,
                'sort_order' => 3,
                'status' => 'published',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $firstItem = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => now()->toDateString(),
            'week_number' => 1,
            'day_of_week' => strtolower(now()->englishDayOfWeek),
            'title' => 'Bloco 1 · Matéria Básica: Português',
            'description' => 'Bloco de até 20 minutos para estudar Português.',
            'type' => 'basic',
            'estimated_minutes' => 20,
            'sort_order' => 1,
        ]);
        $secondItem = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => now()->addDay()->toDateString(),
            'week_number' => 1,
            'day_of_week' => strtolower(now()->addDay()->englishDayOfWeek),
            'title' => 'Bloco 2 · Matéria Básica: Português',
            'description' => 'Bloco de até 20 minutos para estudar Português.',
            'type' => 'basic',
            'estimated_minutes' => 20,
            'sort_order' => 2,
        ]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame([$firstLesson->id], $firstItem->fresh()->lessons()->pluck('lessons.id')->all());
        $this->assertSame([$secondLesson->id], $secondItem->fresh()->lessons()->pluck('lessons.id')->all());
        $syncedLessonIds = $plan->items()->with('lessons')->get()->flatMap->lessons->pluck('id')->sort()->values()->all();

        $this->assertSame([$firstLesson->id, $secondLesson->id], $syncedLessonIds);
    }

    public function test_sync_published_lessons_detaches_lessons_from_question_and_review_blocks(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $module = CourseModule::factory()->for($course)->create([
            'name' => 'Matemática',
            'type' => 'basic',
            'workload_minutes' => 20,
        ]);
        $lesson = Lesson::factory()->create([
            'title' => 'Operações com Frações - Parte I',
            'status' => 'published',
            'duration_seconds' => 16 * 60,
        ]);
        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $questionItem = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'type' => 'questions',
            'estimated_minutes' => 16,
        ]);
        $reviewItem = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'type' => 'review',
            'estimated_minutes' => 16,
        ]);
        $questionItem->lessons()->attach($lesson->id, ['sort_order' => 1]);
        $reviewItem->lessons()->attach($lesson->id, ['sort_order' => 1]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame([], $questionItem->fresh()->lessons()->pluck('lessons.id')->all());
        $this->assertSame([], $reviewItem->fresh()->lessons()->pluck('lessons.id')->all());
    }

    public function test_sync_published_lessons_matches_multiple_lessons_from_combined_description(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $module = CourseModule::factory()->for($course)->create([
            'name' => 'Matemática e Raciocínio Lógico',
            'type' => 'basic',
            'workload_minutes' => 31,
        ]);
        $track = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Operações com Frações',
            'slug' => 'operacoes-com-fracoes',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $lessons = collect([
            ['Operações com Frações - Parte II', 15],
            ['Operações com Frações - Parte III', 16],
        ])->map(fn (array $payload, int $index): Lesson => Lesson::factory()->create([
            'title' => $payload[0],
            'duration_seconds' => $payload[1] * 60,
            'sort_order' => $index + 1,
            'status' => 'published',
        ]));
        foreach ($lessons as $index => $lesson) {
            $module->onlineLessons()->attach($lesson->id, ['sort_order' => $index + 1]);
            $track->lessons()->attach($lesson->id, ['sort_order' => $index + 1]);
        }

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);
        $item = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'type' => 'basic',
            'description' => 'Bloco de até 20 minutos. Aulas do bloco: Continuação: Operações com Frações - Parte II e Operações com Frações - Parte III.',
            'estimated_minutes' => 20,
        ]);

        app(StudyPlanGenerator::class)->syncPublishedLessonsForPlan($plan);

        $this->assertSame([$lessons[0]->id], $item->fresh()->lessons()->pluck('lessons.id')->all());
    }

    public function test_generator_does_not_mix_lessons_from_different_tracks_in_the_same_block(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Conhecimentos Específicos',
            'type' => 'specific',
            'workload_minutes' => 51,
            'sort_order' => 1,
        ]);

        $biddingTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Licitação',
            'slug' => 'licitacao',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $archiveTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Arquivologia',
            'slug' => 'arquivologia',
            'sort_order' => 2,
            'status' => 'published',
        ]);

        $biddingLesson = Lesson::factory()->create([
            'title' => '01 - Licitação',
            'duration_seconds' => 2040,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $archiveLesson = Lesson::factory()->create([
            'title' => 'Aula 01 - Conceitos de Arquivologia',
            'duration_seconds' => 1020,
            'sort_order' => 1,
            'status' => 'published',
        ]);

        $biddingTrack->lessons()->attach($biddingLesson->id, ['sort_order' => 1]);
        $archiveTrack->lessons()->attach($archiveLesson->id, ['sort_order' => 1]);

        $startDate = now()->startOfWeek(CarbonInterface::MONDAY);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->copy()->addDay()->toDateString(),
            $startDate->toDateString(),
            ['monday', 'tuesday'],
            ['monday' => 90, 'tuesday' => 90],
            'balanced',
        );

        $theoryItems = $plan->items()
            ->where('type', 'specific')
            ->with('lessons')
            ->orderBy('sort_order')
            ->get()
            ->values();

        $this->assertStringContainsString('Conhecimentos Específicos: Licitação', $theoryItems[0]->title);
        $this->assertStringContainsString('01 - Licitação', $theoryItems[0]->description);
        $this->assertStringNotContainsString('Arquivologia', $theoryItems[0]->description);
        $this->assertSame([$biddingLesson->id], $theoryItems[0]->lessons->pluck('id')->all());
        $this->assertStringContainsString('Conhecimentos Específicos: Arquivologia', $theoryItems[1]->title);
        $this->assertSame([$archiveLesson->id], $theoryItems[1]->lessons->pluck('id')->all());
    }

    public function test_generator_uses_each_track_lesson_only_once_when_it_is_linked_more_than_once(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Conhecimentos Específicos',
            'type' => 'specific',
            'workload_minutes' => 30,
            'sort_order' => 1,
        ]);
        $firstTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Administração',
            'slug' => 'administracao',
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $secondTrack = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Gestão Pública',
            'slug' => 'gestao-publica',
            'sort_order' => 2,
            'status' => 'published',
        ]);

        $sharedLesson = Lesson::factory()->create([
            'title' => '01 - Organização Administrativa',
            'duration_seconds' => 600,
            'sort_order' => 1,
            'status' => 'published',
        ]);
        $firstOnlyLesson = Lesson::factory()->create([
            'title' => '02 - Atos Administrativos',
            'duration_seconds' => 600,
            'sort_order' => 2,
            'status' => 'published',
        ]);
        $secondOnlyLesson = Lesson::factory()->create([
            'title' => '03 - Agentes Públicos',
            'duration_seconds' => 600,
            'sort_order' => 3,
            'status' => 'published',
        ]);

        $firstTrack->lessons()->attach($sharedLesson->id, ['sort_order' => 1]);
        $firstTrack->lessons()->attach($firstOnlyLesson->id, ['sort_order' => 2]);
        $secondTrack->lessons()->attach($sharedLesson->id, ['sort_order' => 1]);
        $secondTrack->lessons()->attach($secondOnlyLesson->id, ['sort_order' => 2]);

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->toDateString(),
            $startDate->toDateString(),
            ['monday'],
            ['monday' => 90],
            'balanced',
        );

        $plannedLessonIds = $plan->items()
            ->where('type', 'specific')
            ->with('lessons')
            ->orderBy('sort_order')
            ->get()
            ->flatMap->lessons
            ->pluck('id')
            ->values()
            ->all();

        $this->assertSame(
            [$sharedLesson->id, $firstOnlyLesson->id, $secondOnlyLesson->id],
            $plannedLessonIds,
        );
        $this->assertSame($plannedLessonIds, array_values(array_unique($plannedLessonIds)));
    }

    public function test_regenerate_from_date_continues_after_preserved_lesson_ids_instead_of_skipping_by_estimated_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 10:00:00'));

        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        $module = CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português',
            'type' => 'basic',
            'workload_minutes' => 30,
            'sort_order' => 1,
        ]);
        $track = CourseModuleTrack::query()->create([
            'course_module_id' => $module->id,
            'name' => 'Classes de Palavras',
            'slug' => 'classes-de-palavras',
            'sort_order' => 1,
            'status' => 'published',
        ]);

        $lessons = collect(['Aula 01 - Substantivo', 'Aula 02 - Adjetivo', 'Aula 03 - Advérbio'])
            ->map(function (string $title, int $index): Lesson {
                return Lesson::factory()->create([
                    'title' => $title,
                    'duration_seconds' => 600,
                    'sort_order' => $index + 1,
                    'status' => 'published',
                    'source_status' => 'media_ready',
                ]);
            });

        foreach ($lessons as $index => $lesson) {
            $track->lessons()->attach($lesson->id, ['sort_order' => $index + 1]);
        }

        $plan = \App\Models\StudyPlan::factory()->create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
            'start_date' => '2026-09-22',
            'exam_date' => '2026-09-29',
            'available_days' => ['monday', 'tuesday'],
            'available_minutes_by_day' => ['monday' => 60, 'tuesday' => 60],
        ]);
        $currentWeekItem = \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => '2026-09-22',
            'week_number' => 1,
            'day_of_week' => 'tuesday',
            'title' => 'Bloco 1 · Matéria Básica: Português',
            'description' => 'Bloco de até 30 minutos para estudar Português. Aulas do bloco: Aula 01 - Substantivo.',
            'type' => 'basic',
            'estimated_minutes' => 30,
            'sort_order' => 1,
        ]);
        $currentWeekItem->lessons()->sync([$lessons[0]->id => ['sort_order' => 1]]);
        \App\Models\StudyPlanItem::factory()->create([
            'study_plan_id' => $plan->id,
            'course_module_id' => $module->id,
            'scheduled_date' => '2026-09-28',
            'week_number' => 2,
            'day_of_week' => 'monday',
            'title' => 'Bloco antigo',
            'description' => 'Item futuro que deve ser substituído.',
            'type' => 'basic',
            'estimated_minutes' => 30,
            'sort_order' => 2,
        ]);

        app(StudyPlanGenerator::class)->regenerateFromDate(
            $plan,
            $course,
            null,
            '2026-09-29',
            '2026-09-22',
            ['monday', 'tuesday'],
            ['monday' => 60, 'tuesday' => 60],
            'balanced',
            '2026-09-28',
        );

        $futureLessonIds = $plan->fresh()
            ->items()
            ->whereDate('scheduled_date', '>=', '2026-09-28')
            ->with('lessons')
            ->orderBy('sort_order')
            ->get()
            ->flatMap->lessons
            ->pluck('id')
            ->values()
            ->all();

        $this->assertSame([$lessons[1]->id, $lessons[2]->id], $futureLessonIds);
        $this->assertNotContains($lessons[0]->id, $futureLessonIds);

        Carbon::setTestNow();
    }

    public function test_generator_splits_the_day_between_two_subjects_when_course_only_has_basic_modules(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        foreach (['Português', 'Matemática', 'Informática', 'Conhecimentos Específicos'] as $index => $subject) {
            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => $subject,
                'type' => 'basic',
                'lessons' => collect(range(1, 12))
                    ->map(fn (int $number) => ['name' => $subject.' aula '.$number, 'minutes' => 15])
                    ->all(),
                'workload_minutes' => 180,
                'sort_order' => $index + 1,
            ]);
        }

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->copy()->addDays(4)->toDateString(),
            $startDate->toDateString(),
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            ['monday' => 150, 'tuesday' => 150, 'wednesday' => 150, 'thursday' => 150, 'friday' => 150],
            'balanced',
        );

        $subjectsByDay = $plan->items()
            ->with('courseModule')
            ->where('type', 'basic')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('day_of_week')
            ->map(fn ($items) => $items->map(fn ($item) => $item->courseModule->name)->unique()->values()->all());

        $this->assertSame(['Português', 'Matemática'], $subjectsByDay['monday']);
        $this->assertSame(['Português', 'Matemática'], $subjectsByDay['tuesday']);
        $this->assertCount(2, $subjectsByDay['friday']);
        $this->assertContains('Informática', $subjectsByDay->flatten()->all());
    }

    public function test_generator_alternates_subjects_inside_each_theory_type_between_days(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Interpretação',
            'type' => 'basic',
            'workload_minutes' => 180,
            'sort_order' => 1,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Matemática - Porcentagem',
            'type' => 'basic',
            'workload_minutes' => 180,
            'sort_order' => 2,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Direito Administrativo - Atos',
            'type' => 'specific',
            'workload_minutes' => 180,
            'sort_order' => 3,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Legislação - Lei Orgânica',
            'type' => 'specific',
            'workload_minutes' => 180,
            'sort_order' => 4,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Informática - Excel',
            'type' => 'complementary',
            'workload_minutes' => 180,
            'sort_order' => 5,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Inglês - Interpretação',
            'type' => 'complementary',
            'workload_minutes' => 180,
            'sort_order' => 6,
        ]);

        $startDate = now()->next('monday');

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            $startDate->copy()->addDays(4)->toDateString(),
            $startDate->toDateString(),
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            ['monday' => 360, 'tuesday' => 360, 'wednesday' => 360, 'thursday' => 360, 'friday' => 360],
            'balanced',
        );

        $theoryItemsByDay = $plan->items()
            ->with('courseModule')
            ->orderBy('sort_order')
            ->get()
            ->filter(fn ($item) => in_array($item->type, ['basic', 'specific', 'complementary'], true))
            ->groupBy('day_of_week');

        $mondaySubjects = $theoryItemsByDay['monday']
            ->map(fn ($item): string => str($item->courseModule->name)->before(' - ')->toString())
            ->values()
            ->all();

        $tuesdaySubjects = $theoryItemsByDay['tuesday']
            ->map(fn ($item): string => str($item->courseModule->name)->before(' - ')->toString())
            ->values()
            ->all();
        $allSubjects = $theoryItemsByDay
            ->flatten()
            ->map(fn ($item): string => str($item->courseModule->name)->before(' - ')->toString())
            ->values()
            ->all();

        $this->assertContains('Português', $mondaySubjects);
        $this->assertContains('Direito Administrativo', $mondaySubjects);
        $this->assertContains('Legislação', $allSubjects);
        $this->assertContains('Matemática', $allSubjects);
    }

    public function test_generator_uses_extra_time_for_questions_and_reviews_at_the_end_of_the_day(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Raciocínio Lógico - Proposições',
            'type' => 'basic',
            'workload_minutes' => 300,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addWeek()->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday'],
            ['monday' => 90],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'monday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['basic', 'questions', 'review'], $items->pluck('type')->all());
        $this->assertSame([60, 10, 10], $items->pluck('estimated_minutes')->all());
    }

    public function test_generator_distributes_remaining_day_time_between_questions_and_review(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Interpretação',
            'type' => 'basic',
            'workload_minutes' => 40,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->startOfWeek(CarbonInterface::MONDAY)->addDays(5)->toDateString(),
            now()->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
            ['monday', 'saturday'],
            ['monday' => 60, 'saturday' => 90],
            'balanced',
        );

        $saturdayItems = $plan->items()->where('day_of_week', 'saturday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['questions', 'review'], $saturdayItems->pluck('type')->all());
        $this->assertSame([10, 10], $saturdayItems->pluck('estimated_minutes')->all());
    }

    public function test_generator_prioritizes_questions_and_review_before_theory_on_saturday_when_week_time_is_not_enough(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Classe de Palavras',
            'type' => 'basic',
            'workload_minutes' => 180,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addWeek()->toDateString(),
            now()->next('saturday')->toDateString(),
            ['saturday'],
            ['saturday' => 90],
            'balanced',
        );

        $items = $plan->items()->where('day_of_week', 'saturday')->orderBy('sort_order')->get()->values();

        $this->assertSame(['basic', 'questions', 'review'], $items->pluck('type')->all());
        $this->assertSame([60, 10, 10], $items->pluck('estimated_minutes')->all());
    }

    public function test_generator_uses_saturday_only_for_review_and_questions_after_week_reaches_theory_target(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        foreach (range(1, 8) as $index) {
            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Português - Conteúdo '.$index,
                'type' => 'basic',
                'workload_minutes' => 60,
                'sort_order' => $index,
            ]);
        }

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->startOfWeek(CarbonInterface::MONDAY)->addDays(5)->toDateString(),
            now()->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'],
            ['monday' => 120, 'tuesday' => 120, 'wednesday' => 120, 'thursday' => 120, 'friday' => 120, 'saturday' => 60],
            'balanced',
        );

        $saturdayItems = $plan->items()->where('day_of_week', 'saturday')->orderBy('sort_order')->get()->values();

        $this->assertTrue($saturdayItems->every(fn ($item) => in_array($item->type, ['questions', 'review'], true)));
        $this->assertSame(['questions', 'review'], $saturdayItems->pluck('type')->all());
        $this->assertSame([10, 10], $saturdayItems->pluck('estimated_minutes')->all());
    }

    public function test_generator_limits_review_and_question_only_weeks_after_theory_is_finished(): void
    {
        Carbon::setTestNow('2026-08-17 09:00:00');

        try {
            $course = Course::factory()->create();
            $student = User::factory()->create();
            $student->courses()->attach($course, ['source' => 'manual']);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Português - Classes de Palavras',
                'type' => 'basic',
                'lessons' => [
                    ['name' => 'Substantivo e Adjetivo', 'minutes' => 40],
                ],
                'workload_minutes' => 40,
                'sort_order' => 1,
            ]);

            $plan = app(StudyPlanGenerator::class)->generate(
                $student,
                $course,
                null,
                '2026-10-19',
                '2026-08-17',
                ['monday'],
                ['monday' => 60],
                'balanced',
            );

            $items = $plan->items()->orderBy('scheduled_date')->orderBy('sort_order')->get();
            $reserveOnlyWeeks = $items
                ->groupBy('week_number')
                ->filter(fn ($weekItems): bool => $weekItems->every(fn ($item): bool => in_array($item->type, ['questions', 'review'], true)))
                ->keys()
                ->values()
                ->all();

            $this->assertSame(['basic', 'questions', 'review', 'questions', 'review', 'questions', 'review'], $items->pluck('type')->all());
            $this->assertSame([2, 3], $reserveOnlyWeeks);
            $this->assertSame('2026-08-31', $items->max('scheduled_date')->toDateString());
            $this->assertStringContainsString('limita revisão e questões a duas semanas', $plan->viability_message);
            $this->assertStringContainsString('simulados', $plan->viability_message);
            $this->assertStringContainsString('aulas ao vivo', $plan->viability_message);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_post_theory_review_days_rotate_subjects_instead_of_repeating_the_same_review(): void
    {
        Carbon::setTestNow('2026-08-17 09:00:00');

        try {
            $course = Course::factory()->create();
            $student = User::factory()->create();
            $student->courses()->attach($course, ['source' => 'manual']);

            foreach (['Português - Crase', 'Matemática - Frações', 'Direito Constitucional - Princípios', 'Informática - Windows'] as $index => $name) {
                CourseModule::factory()->create([
                    'course_id' => $course->id,
                    'name' => $name,
                    'type' => $index % 2 === 0 ? 'basic' : 'specific',
                    'lessons' => [['name' => 'Aula de '.$name, 'minutes' => 40]],
                    'workload_minutes' => 40,
                    'sort_order' => $index + 1,
                ]);
            }

            $plan = app(StudyPlanGenerator::class)->generate(
                $student,
                $course,
                null,
                '2026-10-30',
                '2026-08-17',
                ['monday', 'wednesday', 'friday'],
                ['monday' => 60, 'wednesday' => 60, 'friday' => 60],
                'balanced',
            );

            $postTheoryReviews = $plan->items()
                ->orderBy('scheduled_date')
                ->orderBy('sort_order')
                ->get()
                ->groupBy(fn ($item): string => $item->scheduled_date->toDateString())
                ->filter(fn ($dayItems): bool => $dayItems->every(fn ($item): bool => in_array($item->type, ['questions', 'review'], true)))
                ->map(fn ($dayItems): string => (string) $dayItems->firstWhere('type', 'review')?->description)
                ->values();

            $this->assertGreaterThanOrEqual(4, $postTheoryReviews->count());
            $this->assertGreaterThan(1, $postTheoryReviews->unique()->count());
            $this->assertNotSame($postTheoryReviews[0], $postTheoryReviews[1]);

            foreach (['Português - Crase', 'Matemática - Frações', 'Direito Constitucional - Princípios', 'Informática - Windows'] as $subject) {
                $this->assertSame(
                    1,
                    substr_count($postTheoryReviews[0], $subject) + substr_count($postTheoryReviews[1], $subject),
                    $subject.' deveria aparecer em exatamente um dos dois primeiros dias de revisão final.',
                );
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_questions_and_review_blocks_give_tips_about_the_subjects_studied_that_day(): void
    {
        Carbon::setTestNow('2026-08-17 09:00:00');

        try {
            $course = Course::factory()->create();
            $student = User::factory()->create();
            $student->courses()->attach($course, ['source' => 'manual']);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Português - Crase',
                'type' => 'basic',
                'lessons' => [['name' => 'Crase', 'minutes' => 40], ['name' => 'Crase II', 'minutes' => 40]],
                'workload_minutes' => 80,
                'sort_order' => 1,
            ]);
            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Direito Penal - Crimes',
                'type' => 'specific',
                'lessons' => [['name' => 'Crimes', 'minutes' => 40], ['name' => 'Crimes II', 'minutes' => 40]],
                'workload_minutes' => 80,
                'sort_order' => 2,
            ]);

            $plan = app(StudyPlanGenerator::class)->generate(
                $student,
                $course,
                null,
                '2026-09-30',
                '2026-08-17',
                ['monday'],
                ['monday' => 120],
                'balanced',
            );

            $firstDay = $plan->items()->whereDate('scheduled_date', '2026-08-17')->orderBy('sort_order')->get();
            $questions = $firstDay->firstWhere('type', 'questions');
            $review = $firstDay->firstWhere('type', 'review');

            $this->assertNotNull($questions);
            $this->assertNotNull($review);
            $this->assertStringStartsWith('Resolva questões de ', $questions->description);
            $this->assertStringNotContainsString('fixação da IA', $questions->description);
            $this->assertStringNotContainsString('Reserva de até', $questions->description);
            $this->assertStringContainsString('resumo, os mapas mentais e o ebook', $review->description);

            foreach ($firstDay->whereIn('type', ['basic', 'specific']) as $theoryItem) {
                $this->assertStringContainsString($theoryItem->courseModule->name, $questions->description);
                $this->assertStringContainsString($theoryItem->courseModule->name, $review->description);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_generator_keeps_questions_and_reviews_at_end_of_day_while_theory_remains(): void
    {
        Carbon::setTestNow('2026-07-20 09:00:00');

        try {
            $course = Course::factory()->create();
            $student = User::factory()->create();
            $student->courses()->attach($course, ['source' => 'manual']);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Português - Classes de Palavras',
                'type' => 'basic',
                'workload_minutes' => 240,
                'sort_order' => 1,
            ]);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Informática - Windows',
                'type' => 'complementary',
                'workload_minutes' => 240,
                'sort_order' => 2,
            ]);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Caderno de Questões',
                'type' => 'questions',
                'workload_minutes' => 600,
                'sort_order' => 3,
            ]);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Revisão Geral',
                'type' => 'review',
                'workload_minutes' => 600,
                'sort_order' => 4,
            ]);

            $plan = app(StudyPlanGenerator::class)->generate(
                $student,
                $course,
                null,
                '2026-08-02',
                '2026-07-20',
                ['monday', 'tuesday', 'wednesday'],
                ['monday' => 150, 'tuesday' => 150, 'wednesday' => 150],
                'balanced',
            );

            $theoryDays = $plan->items()
                ->orderBy('sort_order')
                ->get()
                ->groupBy('day_of_week')
                ->map(fn ($items) => $items->takeWhile(fn ($item) => ! in_array($item->type, ['questions', 'review'], true))->pluck('type')->all());

            $this->assertContains('basic', $theoryDays['monday']);
            $this->assertContains('complementary', $theoryDays['monday']);
            $this->assertContains('basic', $theoryDays['tuesday']);
            $this->assertContains('complementary', $theoryDays['tuesday']);
            $this->assertTrue($plan->items()->where('type', 'questions')->exists());
            $this->assertTrue($plan->items()->where('type', 'review')->exists());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_generator_skips_intro_module_and_uses_generic_review_when_needed(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Apresentação e Boas-Vindas',
            'type' => 'review',
            'workload_minutes' => 60,
            'sort_order' => 1,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Classes de Palavras',
            'type' => 'basic',
            'workload_minutes' => 120,
            'sort_order' => 2,
        ]);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Legislação - Lei Orgânica',
            'type' => 'specific',
            'workload_minutes' => 120,
            'sort_order' => 3,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addWeek()->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday'],
            ['monday' => 300],
            'balanced',
        );

        $titles = $plan->items()->orderBy('sort_order')->pluck('title')->implode(' | ');

        $this->assertStringNotContainsString('Apresentação e Boas-Vindas', $titles);
        $this->assertStringContainsString('Português - Classes de Palavras', $titles);
        $this->assertStringContainsString('Legislação - Lei Orgânica', $titles);
    }

    public function test_generator_informs_minimum_daily_study_time_when_schedule_is_tight(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Português - Interpretação',
            'type' => 'basic',
            'workload_minutes' => 600,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addDays(9)->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday', 'wednesday', 'friday'],
            ['monday' => 60, 'wednesday' => 60, 'friday' => 60],
            'balanced',
        );

        $this->assertContains($plan->viability_status, ['warning', 'critical']);
        $this->assertStringContainsString('Para cumprir 100% da carga até a prova', $plan->viability_message);
        $this->assertStringContainsString('por dia', $plan->viability_message);
    }

    public function test_generator_informs_minimum_daily_study_time_when_exam_is_close_even_if_viable(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $student->courses()->attach($course, ['source' => 'manual']);

        CourseModule::factory()->create([
            'course_id' => $course->id,
            'name' => 'Informática - Excel',
            'type' => 'complementary',
            'workload_minutes' => 180,
            'sort_order' => 1,
        ]);

        $plan = app(StudyPlanGenerator::class)->generate(
            $student,
            $course,
            null,
            now()->addDays(10)->toDateString(),
            now()->next('monday')->toDateString(),
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            ['monday' => 60, 'tuesday' => 60, 'wednesday' => 60, 'thursday' => 60, 'friday' => 60],
            'balanced',
        );

        $this->assertSame('good', $plan->viability_status);
        $this->assertStringContainsString('Para cumprir 100% da carga até a prova', $plan->viability_message);
    }

    public function test_plan_progress_percentage_does_not_exceed_one_hundred_percent(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $plan = $student->studyPlans()->create([
            'course_id' => $course->id,
            'name' => 'Plano teste',
            'exam_date' => now()->addWeek(),
            'exam_date_confirmed' => true,
            'start_date' => now(),
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 120],
            'total_available_minutes' => 120,
            'total_required_minutes' => 60,
            'intensity' => 'balanced',
            'status' => 'active',
            'viability_status' => 'good',
            'viability_message' => 'ok',
            'generated_at' => now(),
        ]);

        $plan->items()->createMany([
            [
                'scheduled_date' => now()->toDateString(),
                'week_number' => 1,
                'day_of_week' => 'monday',
                'title' => 'Teoria',
                'description' => 'Teoria',
                'type' => 'basic',
                'estimated_minutes' => 60,
                'completed_at' => now(),
                'sort_order' => 1,
            ],
            [
                'scheduled_date' => now()->toDateString(),
                'week_number' => 1,
                'day_of_week' => 'monday',
                'title' => 'Questões',
                'description' => 'Questões',
                'type' => 'questions',
                'estimated_minutes' => 30,
                'completed_at' => now(),
                'sort_order' => 2,
            ],
        ]);

        $this->assertSame(100, $plan->fresh()->progress_percentage);
    }

    public function test_plan_progress_percentage_uses_all_planned_items_not_only_course_workload(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $plan = $student->studyPlans()->create([
            'course_id' => $course->id,
            'name' => 'Plano teste',
            'exam_date' => now()->addWeek(),
            'exam_date_confirmed' => true,
            'start_date' => now(),
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 120],
            'total_available_minutes' => 120,
            'total_required_minutes' => 60,
            'intensity' => 'balanced',
            'status' => 'active',
            'viability_status' => 'good',
            'viability_message' => 'ok',
            'generated_at' => now(),
        ]);

        $plan->items()->createMany([
            [
                'scheduled_date' => now()->toDateString(),
                'week_number' => 1,
                'day_of_week' => 'monday',
                'title' => 'Teoria',
                'description' => 'Teoria',
                'type' => 'basic',
                'estimated_minutes' => 60,
                'completed_at' => now(),
                'sort_order' => 1,
            ],
            [
                'scheduled_date' => now()->toDateString(),
                'week_number' => 1,
                'day_of_week' => 'monday',
                'title' => 'Questões',
                'description' => 'Questões',
                'type' => 'questions',
                'estimated_minutes' => 30,
                'completed_at' => null,
                'sort_order' => 2,
            ],
        ]);

        $plan->refresh();

        $this->assertSame(67, $plan->progress_percentage);
        $this->assertSame(30, $plan->pending_minutes);
    }

    public function test_plan_progress_percentage_does_not_round_pending_plan_up_to_one_hundred_percent(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->create();
        $plan = $student->studyPlans()->create([
            'course_id' => $course->id,
            'name' => 'Plano teste',
            'exam_date' => now()->addWeek(),
            'exam_date_confirmed' => true,
            'start_date' => now(),
            'available_days' => ['monday'],
            'available_minutes_by_day' => ['monday' => 120],
            'total_available_minutes' => 120,
            'total_required_minutes' => 1000,
            'intensity' => 'balanced',
            'status' => 'active',
            'viability_status' => 'good',
            'viability_message' => 'ok',
            'generated_at' => now(),
        ]);

        $plan->items()->createMany([
            [
                'scheduled_date' => now()->toDateString(),
                'week_number' => 1,
                'day_of_week' => 'monday',
                'title' => 'Carga concluída',
                'description' => 'Carga concluída',
                'type' => 'basic',
                'estimated_minutes' => 996,
                'completed_at' => now(),
                'sort_order' => 1,
            ],
            [
                'scheduled_date' => now()->toDateString(),
                'week_number' => 1,
                'day_of_week' => 'monday',
                'title' => 'Pendência final',
                'description' => 'Pendência final',
                'type' => 'review',
                'estimated_minutes' => 4,
                'completed_at' => null,
                'sort_order' => 2,
            ],
        ]);

        $this->assertSame(99, $plan->fresh()->progress_percentage);
    }

    public function test_active_course_updates_refresh_student_plans_from_the_third_week(): void
    {
        Carbon::setTestNow('2026-07-21 09:00:00');

        try {
            $course = Course::factory()->create();
            $student = User::factory()->create();
            $student->courses()->attach($course, ['source' => 'manual']);

            CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Português',
                'type' => 'basic',
                'workload_minutes' => 600,
                'sort_order' => 1,
            ]);

            $plan = app(StudyPlanGenerator::class)->generate(
                $student,
                $course,
                null,
                '2026-08-31',
                '2026-07-21',
                ['monday', 'tuesday'],
                ['monday' => 120, 'tuesday' => 120],
                'balanced',
            );

            $cutoff = Carbon::parse('2026-08-10')->startOfDay();
            $currentWeekItemIds = $plan->items()
                ->whereDate('scheduled_date', '<', $cutoff->toDateString())
                ->pluck('id')
                ->all();
            $futureItemIds = $plan->items()
                ->whereDate('scheduled_date', '>=', $cutoff->toDateString())
                ->pluck('id')
                ->all();

            $newModule = CourseModule::factory()->create([
                'course_id' => $course->id,
                'name' => 'Direito Administrativo',
                'type' => 'specific',
                'workload_minutes' => 120,
                'sort_order' => 2,
            ]);

            $refreshed = app(ActiveStudyPlanRefresher::class)->refreshCourseFromNextWeek($course);

            $this->assertSame(1, $refreshed);
            $this->assertNotEmpty($currentWeekItemIds);
            $this->assertNotEmpty($futureItemIds);

            foreach ($currentWeekItemIds as $itemId) {
                $this->assertDatabaseHas('study_plan_items', ['id' => $itemId]);
            }

            foreach ($futureItemIds as $itemId) {
                $this->assertDatabaseMissing('study_plan_items', ['id' => $itemId]);
            }

            $this->assertTrue(
                $plan->items()
                    ->where('course_module_id', $newModule->id)
                    ->whereDate('scheduled_date', '>=', $cutoff->toDateString())
                    ->exists(),
            );
        } finally {
            Carbon::setTestNow();
        }
    }
}
