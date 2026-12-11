<?php

namespace Tests\Feature\OpenApi;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** `php artisan postman:exportar {api}`: colecciones Postman de StageADMIN y StageCLI generadas desde sus contratos OpenAPI. */
class ExportarPostmanTest extends TestCase
{
    public function test_genera_coleccion_por_modulo_con_login_que_guarda_el_token(): void
    {
        $salida = 'storage/framework/testing/postman';
        File::deleteDirectory(base_path($salida));

        $this->artisan('postman:exportar', ['api' => 'stageadmin', '--salida' => $salida])->assertSuccessful();

        $coleccion = json_decode(File::get(base_path("{$salida}/StageADMIN.postman_collection.json")), true);
        $entorno = json_decode(File::get(base_path("{$salida}/StageADMIN-local.postman_environment.json")), true);
        $contrato = json_decode(File::get(base_path('storage/openapi/stageadmin-api.json')), true);

        // Una carpeta por módulo y un request por operación del contrato.
        $carpetas = collect($coleccion['item'])->pluck('name');
        $this->assertSame('Autenticación', $carpetas->first());
        $this->assertContains('ADM-20/21 Mostrador', $carpetas);
        $operaciones = collect($contrato['paths'])->flatMap(fn ($m) => array_keys($m))->count();
        $this->assertSame($operaciones, collect($coleccion['item'])->sum(fn ($c) => count($c['item'])));

        // Bearer en la colección; el login sin auth y guardando el token.
        $this->assertSame('bearer', $coleccion['auth']['type']);
        $requests = collect($coleccion['item'])->flatMap(fn ($c) => $c['item']);
        $login = $requests->first(fn ($i) => $i['request']['url']['raw'] === '{{baseUrl}}/login');
        $this->assertSame('noauth', $login['request']['auth']['type']);
        $this->assertStringContainsString('pm.environment.set("token"', implode("\n", $login['event'][0]['script']['exec']));
        $this->assertSame(['baseUrl', 'email', 'password', 'token'], array_column($entorno['values'], 'key'));

        // Los de escritura llevan body, salvo los que no reciben nada.
        $sinBody = $requests->filter(fn ($i) => in_array($i['request']['method'], ['POST', 'PUT', 'PATCH'], true) && ! isset($i['request']['body']))
            ->map(fn ($i) => $i['request']['url']['raw'])->values()->all();
        foreach ($sinBody as $url) {
            $this->assertMatchesRegularExpression('#/(logout|bloquear|desbloquear|restablecer-acceso|reintentar|aprobar|enviar|evaluar|predeterminadas|probar|suspender|revisar|publicar|verificar|recibir|devolver|revertir-anulacion)$#', $url);
        }

        File::deleteDirectory(base_path($salida));
    }

    public function test_coleccion_de_stagecli_con_ingreso_en_dos_pasos(): void
    {
        $salida = 'storage/framework/testing/postman-cli';
        File::deleteDirectory(base_path($salida));

        $this->artisan('postman:exportar', ['api' => 'stagecli', '--salida' => $salida])->assertSuccessful();
        $this->artisan('postman:exportar', ['api' => 'otra', '--salida' => $salida])->assertFailed();

        $coleccion = json_decode(File::get(base_path("{$salida}/StageCLI.postman_collection.json")), true);
        $entorno = json_decode(File::get(base_path("{$salida}/StageCLI-local.postman_environment.json")), true);
        $this->assertSame('StageCLI API', $coleccion['info']['name']);
        $this->assertSame(['baseUrl', 'carnet', 'celular', 'solicitud', 'codigo', 'token'], array_column($entorno['values'], 'key'));

        // Pedir el código guarda la solicitud; ingresar guarda el token. Ninguno de los dos lleva auth.
        $requests = collect($coleccion['item'])->flatMap(fn ($c) => $c['item'])->keyBy(fn ($i) => $i['request']['method'].' '.$i['request']['url']['raw']);
        foreach (['POST {{baseUrl}}/cli/acceso/codigo' => 'solicitud', 'POST {{baseUrl}}/cli/acceso' => 'token'] as $clave => $variable) {
            $this->assertSame('noauth', $requests[$clave]['request']['auth']['type']);
            $this->assertStringContainsString("pm.environment.set(\"{$variable}\"", implode(' ', $requests[$clave]['event'][0]['script']['exec']));
        }
        $this->assertStringContainsString('{{solicitud}}', $requests['POST {{baseUrl}}/cli/acceso']['request']['body']['raw']);

        File::deleteDirectory(base_path($salida));
    }
}
