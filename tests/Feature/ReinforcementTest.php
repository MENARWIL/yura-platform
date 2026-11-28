<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Grade;
use App\Models\Parallel;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\CoursePromotion;
use App\Services\CuadernoNota;
use App\Services\TrimesterReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reforzamiento en el Cuaderno Pedagógico: quien reprueba el trimestre (50.44 o menos) tiene una casilla
 * REFORZAMIENTO (hasta 51); esa nota pasa a ser su nota trimestral en el cuaderno, las notas trimestrales,
 * el boletín y el promedio anual. La promoción y el promedio de la app no la mezclan.
 */
class ReinforcementTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Subject $subject;

    private Parallel $parallel;

    private Student $failing;

    private Student $passing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create(['role' => 'profesor', 'status' => 'active']);
        $this->subject = Subject::firstOrCreate(['code' => 'QUE'], ['name' => 'Quechua']);
        $course = Course::firstOrCreate(['name' => 'Sexto de Primaria']);
        $this->parallel = Parallel::firstOrCreate(['name' => 'A', 'course_id' => $course->id], ['max_students' => 30]);
        TeachingAssignment::create([
            'teacher_user_id' => $this->teacher->id, 'subject_id' => $this->subject->id,
            'parallel_id' => $this->parallel->id, 'active' => true,
        ]);
        $make = fn (string $name) => Student::create([
            'name' => $name, 'course' => $course->name, 'course_id' => $course->id, 'parallel_id' => $this->parallel->id,
        ]);
        // Reprueba: SER 50 → 5 + SABER 50 → 22.5 = 27.5. Aprueba justo: SER 55 → 5.5 + SABER 100 → 45 = 50.5.
        $this->failing = $make('Raul Mamani');
        $this->grade($this->failing, 'activity', 50);
        $this->grade($this->failing, 'exam', 50);
        $this->passing = $make('Ana Quispe');
        $this->grade($this->passing, 'activity', 55);
        $this->grade($this->passing, 'exam', 100);
    }

    private function grade(Student $student, string $type, int $score, int $quarter = 1): void
    {
        Grade::create([
            'student_id' => $student->id, 'subject_id' => $this->subject->id, 'type' => $type,
            'activity_number' => 1, 'quarter' => $quarter, 'score' => $score, 'status' => 'completed',
        ]);
    }

    private function saveReinforcement(Student $student, int $score)
    {
        return $this->actingAs($this->teacher)->postJson(route('grades.save'), [
            'student_id' => $student->id, 'subject_id' => $this->subject->id, 'type' => CuadernoNota::REINFORCEMENT_TYPE,
            'activity_number' => 1, 'quarter' => 1, 'score' => $score,
        ]);
    }

    public function test_the_teacher_saves_the_reinforcement_and_it_becomes_the_quarter_grade_everywhere(): void
    {
        $this->saveReinforcement($this->failing, 51)->assertOk()->assertJsonPath('success', true);

        $row = TrimesterReport::forParallel($this->subject->id, $this->parallel->id)
            ->first(fn ($row) => $row['student']->is($this->failing));
        $this->assertSame(51.0, $row['quarters'][1]);
        $this->assertTrue($row['reinforced'][1]);
        $this->assertSame(17.0, $row['annual'], 'el promedio anual usa la nota con reforzamiento (51 / 3)');

        $boletin = TrimesterReport::forStudent($this->failing)->first(fn ($row) => $row['subject']->is($this->subject));
        $this->assertSame(51.0, $boletin['quarters'][1]);
    }

    public function test_only_a_failing_quarter_accepts_a_reinforcement_of_at_most_51(): void
    {
        $this->saveReinforcement($this->passing, 51)
            ->assertStatus(422)
            ->assertJsonPath('message', 'El reforzamiento solo se registra cuando la nota trimestral es 50.44 o menos.');
        $this->saveReinforcement($this->failing, 52)
            ->assertStatus(422)
            ->assertJsonPath('message', 'La nota del reforzamiento es como máximo 51, la mínima para aprobar.');

        $this->assertSame(0, Grade::where('type', CuadernoNota::REINFORCEMENT_TYPE)->count());
    }

    public function test_the_notebook_shows_the_column_and_only_enables_it_for_who_fails(): void
    {
        $this->saveReinforcement($this->failing, 51)->assertOk();

        $html = $this->actingAs($this->teacher)
            ->get("/grades?subject_id={$this->subject->id}&parallel_id={$this->parallel->id}&quarter=1")
            ->assertOk()
            ->assertSee('REFORZAMIENTO<br>(HASTA 51)', false)
            ->assertSee('antes 27.50')
            ->getContent();

        $input = fn (Student $student) => preg_match(
            '/<input[^>]*data-student="' . $student->id . '"[^>]*data-type="reforzamiento"[^>]*>/s', $html, $m
        ) ? $m[0] : '';
        $this->assertStringNotContainsString('disabled', $input($this->failing));
        $this->assertStringContainsString('value="51', $input($this->failing));
        $this->assertStringContainsString('disabled', $input($this->passing));

        // El PDF del cuaderno lleva la columna y marca la nota con «R».
        $gradesByStudent = Grade::where('subject_id', $this->subject->id)->where('quarter', 1)->get()->groupBy('student_id')
            ->map(fn ($grades) => $grades->groupBy('type')->map(fn ($typeGrades) => $typeGrades->keyBy('activity_number')));
        $pdf = view('reports.grades_pdf', [
            'columns' => ['ser' => 2, 'saber' => 2, 'hacer' => 2], 'students' => collect([$this->failing, $this->passing]),
            'gradesByStudent' => $gradesByStudent, 'subject' => $this->subject, 'parallel' => $this->parallel, 'selectedQuarter' => 1,
        ])->render();
        $this->assertStringContainsString('REFORZ.<br>(hasta 51)', $pdf);
        $this->assertMatchesRegularExpression('/<td class="col-nota">51(\.0+)? R<\/td>/', $pdf);
    }

    public function test_the_trimester_page_and_pdfs_mark_the_reinforced_grade(): void
    {
        $this->saveReinforcement($this->failing, 51)->assertOk();
        $director = User::factory()->create(['role' => 'director', 'status' => 'active']);

        $this->actingAs($director)
            ->get(route('grades.trimesters', ['subject_id' => $this->subject->id, 'parallel_id' => $this->parallel->id]))
            ->assertOk()
            ->assertSee('<sup class="reforzada" title="Nota con reforzamiento">R</sup>', false)
            ->assertSee('«R»: nota con reforzamiento');
    }

    public function test_promotion_does_not_mix_the_reinforcement_into_its_simple_average(): void
    {
        $this->saveReinforcement($this->failing, 51)->assertOk();

        $averages = app(CoursePromotion::class)->finalAverages(AcademicYear::current(), [$this->failing->id]);
        $this->assertSame(50.0, $averages[$this->failing->id]);
    }
}
