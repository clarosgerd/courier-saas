<?php

namespace App\Support\WhatsApp;

/** Resultado de un envío: `id` es el wamid que devuelve Meta (para seguir su estado por el webhook). */
final class EnvioWhatsApp
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $id = null,
        public readonly ?string $error = null,
    ) {}
}
