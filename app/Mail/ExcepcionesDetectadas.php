<?php

namespace App\Mail;

use App\Models\Excepcion;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** ADM-16 -- aviso al rol de la regla: excepciones nuevas (o que subieron de severidad) en una corrida del motor. */
class ExcepcionesDetectadas extends Mailable
{
    /** @param  list<Excepcion>  $excepciones */
    public function __construct(
        public string $empresa,
        public array $excepciones,
    ) {}

    public function envelope(): Envelope
    {
        $n = count($this->excepciones);
        $altas = collect($this->excepciones)->where('severidad', 'ALTA')->count();

        return new Envelope(subject: "{$this->empresa}: {$n} excepción(es) nueva(s)".($altas ? " · {$altas} de severidad alta" : ''));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.excepciones-detectadas');
    }
}
