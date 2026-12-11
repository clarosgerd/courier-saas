<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// T68 del plan: "tarea programada (Scheduler) archiva logs mayores a 12 meses"
// (charter, 2.4). Dos entradas porque son 2 conexiones distintas -- la central
// y, una por una, cada tenant (tenants:run ya se encarga de inicializar
// tenancy por cada uno antes de correr logs:archive).
Schedule::command('logs:archive')->daily();
Schedule::command('tenants:run logs:archive')->daily();
// StageADMIN · ADM-17: reportes programados por correo (período cerrado: ayer / semana / mes anterior).
Schedule::command('tenants:run reportes:enviar-programados')->dailyAt('06:00');
// ADM-15: aviso "Día de entrega con ventana" a los destinatarios de las guías de hoy.
Schedule::command('tenants:run notificaciones:dia-entrega')->dailyAt('07:00');
// StageLOG: el historial de GPS de los mensajeros se guarda 30 días.
Schedule::command('tenants:run posiciones:depurar')->dailyAt('03:30');
// StageLOG · LOG-03: los recojos fijos de los clientes del día (ventanas FIJO).
Schedule::command('tenants:run recojos:generar-programados')->dailyAt('05:00');
// StageLOG · LOG-14: custodias vencidas (las de acción DEVOLVER inician la devolución).
Schedule::command('tenants:run custodia:vencer')->dailyAt('06:30');
// ADM-16: motor de reglas de excepción (sin lectura, riesgo de SLA, faltantes...).
Schedule::command('tenants:run excepciones:evaluar')->everyFifteenMinutes()->withoutOverlapping();
// ADM-06 F2: resumen diario de alertas de la flota a quienes la gestionan.
Schedule::command('tenants:run flota:avisar-alertas')->dailyAt('07:30');
Schedule::command('tenants:run facturas:barrer')->everyFiveMinutes()->withoutOverlapping();
