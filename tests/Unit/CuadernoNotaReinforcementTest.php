<?php

namespace Tests\Unit;

use App\Services\CuadernoNota;
use PHPUnit\Framework\TestCase;

/**
 * Reforzamiento: si la nota trimestral reprueba (50.44 o menos), la nota del reforzamiento (hasta 51)
 * pasa a ser la nota trimestral final, siempre que la mejore.
 */
class CuadernoNotaReinforcementTest extends TestCase
{
    /** SER y SABER con una nota cada uno; reforzamiento opcional. */
    private function summary(int $ser, int $saber, ?int $reinforcement = null): array
    {
        $grades = ['activity' => [1 => ['score' => $ser]], 'exam' => [1 => ['score' => $saber]]];
        if ($reinforcement !== null) {
            $grades[CuadernoNota::REINFORCEMENT_TYPE] = [1 => ['score' => $reinforcement]];
        }

        return CuadernoNota::summarize($grades);
    }

    public function test_a_failing_quarter_takes_the_reinforcement_as_its_final_grade(): void
    {
        // SER 50 → 5 + SABER 50 → 22.5 = 27.5 (reprueba).
        $nota = $this->summary(50, 50, 51);

        $this->assertTrue($nota['puede_reforzar']);
        $this->assertTrue($nota['reforzada']);
        $this->assertSame(27.5, $nota['nota_original']);
        $this->assertSame(51.0, $nota['nota']);
    }

    public function test_the_limit_is_50_44(): void
    {
        // SER 54 → 5.4 + SABER 100 → 45 = 50.4: reprueba, tiene reforzamiento.
        $this->assertTrue($this->summary(54, 100, 51)['reforzada']);
        // SER 55 → 5.5 + SABER 100 → 45 = 50.5: ya aprueba, el reforzamiento no cuenta.
        $passing = $this->summary(55, 100, 51);
        $this->assertFalse($passing['puede_reforzar']);
        $this->assertFalse($passing['reforzada']);
        $this->assertSame(50.5, $passing['nota']);
    }

    public function test_a_lower_reinforcement_never_lowers_the_grade(): void
    {
        $nota = $this->summary(50, 50, 20);

        $this->assertFalse($nota['reforzada']);
        $this->assertSame(27.5, $nota['nota']);
    }

    public function test_a_reinforcement_below_51_keeps_the_student_failing(): void
    {
        $this->assertSame(48.0, $this->summary(50, 50, 48)['nota']);
    }

    public function test_without_reinforcement_nothing_changes(): void
    {
        $nota = $this->summary(50, 50);

        $this->assertTrue($nota['puede_reforzar']);
        $this->assertFalse($nota['reforzada']);
        $this->assertSame(27.5, $nota['nota']);
        $this->assertNull(CuadernoNota::summarize(null)['nota']);
        $this->assertFalse(CuadernoNota::summarize(null)['puede_reforzar']);
    }
}
