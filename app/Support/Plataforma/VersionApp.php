<?php

namespace App\Support\Plataforma;

/**
 * Control de versión de las apps móviles de NexsolCargo (config `services.apps_moviles`).
 *
 * Regla (versión `MAYOR.MENOR.PARCHE`), comparando la instalada contra la vigente:
 * - le falta un cambio de MAYOR o MENOR (1.1.1 → 1.2.1, 1.9.0 → 2.0.0) → OBLIGATORIA: no puede
 *   ingresar ni trabajar hasta instalar el APK nuevo;
 * - solo le falta un PARCHE (1.1.1 → 1.1.2) → OPCIONAL: sigue trabajando y la app muestra un aviso;
 * - igual o más nueva (una versión de prueba) → AL_DIA.
 */
class VersionApp
{
    public const AL_DIA = 'AL_DIA';

    public const OPCIONAL = 'OPCIONAL';

    public const OBLIGATORIA = 'OBLIGATORIA';

    /** `1.2.3` (acepta sufijos de compilación como `1.2.3-debug`, que se ignoran). */
    public const FORMATO = '/^\d{1,4}\.\d{1,4}\.\d{1,6}(?:[-+][0-9A-Za-z.-]+)?$/';

    /** Configuración de la app (`nc-messenger`, ...), o null si no es una app conocida. */
    public static function app(?string $app): ?array
    {
        $config = $app ? config("services.apps_moviles.{$app}") : null;

        return is_array($config) ? ['app' => $app, ...$config] : null;
    }

    /** Formato válido y entra en las columnas `version_app` (20). */
    public static function valida(?string $version): bool
    {
        return $version !== null && strlen($version) <= 20 && preg_match(self::FORMATO, $version) === 1;
    }

    /** AL_DIA, OPCIONAL u OBLIGATORIA. Una versión instalada que no se entiende cuenta como OBLIGATORIA. */
    public static function evaluar(?string $instalada, string $vigente): string
    {
        if (! self::valida($instalada)) {
            return self::OBLIGATORIA;
        }

        [$iMayor, $iMenor, $iParche] = self::partes($instalada);
        [$vMayor, $vMenor, $vParche] = self::partes($vigente);

        if ([$iMayor, $iMenor] < [$vMayor, $vMenor]) {
            return self::OBLIGATORIA;
        }

        return [$iMayor, $iMenor] === [$vMayor, $vMenor] && $iParche < $vParche ? self::OPCIONAL : self::AL_DIA;
    }

    /**
     * Lo que la app necesita para decidir: versión vigente, de dónde bajar el APK y en qué estado
     * queda la instalada (si la mandó).
     */
    public static function estado(array $app, ?string $instalada): array
    {
        return [
            'app' => $app['app'],
            'nombre' => $app['nombre'],
            'version_vigente' => $app['version'],
            'version_instalada' => $instalada,
            'actualizacion' => $instalada !== null ? self::evaluar($instalada, $app['version']) : null,
            'apk_url' => $app['apk_url'] ?: url("/apps/{$app['app']}-{$app['version']}.apk"),
            'notas' => $app['notas'],
        ];
    }

    /** @return array{int, int, int} */
    private static function partes(string $version): array
    {
        $numeros = explode('.', preg_split('/[-+]/', $version)[0]);

        return [(int) $numeros[0], (int) ($numeros[1] ?? 0), (int) ($numeros[2] ?? 0)];
    }
}
