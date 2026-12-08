<?php

namespace App\Tests\Enum;

use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;

/** Las palabras de cada frecuencia que componen los textos de presupuestos. */
class FrequencyTest extends TestCase
{
    public function testImportePorPeriodo(): void
    {
        $this->assertSame('a la semana', Frequency::Weekly->perUnit(), '«80 € a la semana»');
        $this->assertSame('al mes', Frequency::Monthly->perUnit(), '«550 € al mes»');
        $this->assertSame('al trimestre', Frequency::Quarterly->perUnit());
        $this->assertSame('al semestre', Frequency::Semiannual->perUnit());
        $this->assertSame('al año', Frequency::Yearly->perUnit());
    }
}
