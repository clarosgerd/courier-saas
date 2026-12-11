<?php

namespace Tests\Unit;

use App\Support\Plataforma\VersionApp;
use PHPUnit\Framework\TestCase;

class VersionAppTest extends TestCase
{
    public function test_cambio_de_parche_es_opcional_y_de_menor_o_mayor_es_obligatorio(): void
    {
        $this->assertSame(VersionApp::OPCIONAL, VersionApp::evaluar('1.1.1', '1.1.2'));
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar('1.1.1', '1.2.1'));
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar('1.1.9', '1.2.0'));
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar('1.9.0', '2.0.0'));
        // Numérico, no alfabético: 1.10 es más nueva que 1.9.
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar('1.9.5', '1.10.0'));
    }

    public function test_igual_o_mas_nueva_esta_al_dia(): void
    {
        $this->assertSame(VersionApp::AL_DIA, VersionApp::evaluar('1.1.2', '1.1.2'));
        $this->assertSame(VersionApp::AL_DIA, VersionApp::evaluar('1.1.3', '1.1.2'));
        $this->assertSame(VersionApp::AL_DIA, VersionApp::evaluar('1.3.0', '1.2.9'));
        $this->assertSame(VersionApp::AL_DIA, VersionApp::evaluar('1.1.2-debug', '1.1.2'));
    }

    public function test_version_ilegible_cuenta_como_obligatoria(): void
    {
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar(null, '1.0.0'));
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar('', '1.0.0'));
        $this->assertSame(VersionApp::OBLIGATORIA, VersionApp::evaluar('uno', '1.0.0'));
        $this->assertFalse(VersionApp::valida('1.2'));
        $this->assertTrue(VersionApp::valida('10.20.300'));
    }
}
