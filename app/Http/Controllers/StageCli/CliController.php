<?php

namespace App\Http\Controllers\StageCli;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use Illuminate\Http\Request;

/** Base de los controladores de StageCLI: el cliente sale del usuario autenticado (EnsureClienteCli). */
abstract class CliController extends Controller
{
    protected function clienteUsuario(Request $request): ClienteUsuario
    {
        return $request->attributes->get('cliente_usuario');
    }

    protected function cliente(Request $request): Cliente
    {
        return $this->clienteUsuario($request)->cliente;
    }
}
