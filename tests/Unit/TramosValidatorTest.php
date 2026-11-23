<?php

namespace Tests\Unit;

use App\Support\Tarifas\TramosValidator;
use PHPUnit\Framework\TestCase;

class TramosValidatorTest extends TestCase
{
    public function test_tramos_contiguos_con_frontera_compartida_son_validos(): void
    {
        $filas = [['desde' => 1, 'hasta' => ''], ['desde' => 0, 'hasta' => 1]];

        $this->assertSame([], TramosValidator::errores($filas, 'kg'));
        $this->assertSame([], TramosValidator::huecos($filas, 'kg'));
    }

    public function test_detecta_superposicion_hasta_menor_que_desde_y_sin_tope_en_el_medio(): void
    {
        $this->assertSame(
            ['el tramo 0–5 kg se superpone con el tramo 3–10 kg.'],
            TramosValidator::errores([['desde' => 0, 'hasta' => 5], ['desde' => 3, 'hasta' => 10]], 'kg'),
        );
        $this->assertSame(
            ['En el tramo 5–2 kg, el "hasta" tiene que ser mayor que el "desde".'],
            TramosValidator::errores([['desde' => 5, 'hasta' => 2]], 'kg'),
        );
        $this->assertSame(
            ['Solo el último tramo puede quedar sin tope ("hasta" vacío).'],
            TramosValidator::errores([['desde' => 0, 'hasta' => ''], ['desde' => 10, 'hasta' => 20]], 'km'),
        );
    }

    public function test_avisa_huecos_sin_precio(): void
    {
        $this->assertSame([
            'De 0 a 1 kg no hay precio.',
            'Entre 5 y 8 kg no hay precio.',
            'Más de 20 kg no tiene precio.',
        ], TramosValidator::huecos([['desde' => 1, 'hasta' => 5], ['desde' => 8, 'hasta' => 20]], 'kg'));
    }
}
