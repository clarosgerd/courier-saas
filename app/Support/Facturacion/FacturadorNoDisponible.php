<?php

namespace App\Support\Facturacion;

/** ERPbo no respondió (caída, timeout): la factura queda en cola y se reintenta sola. */
class FacturadorNoDisponible extends \RuntimeException {}
