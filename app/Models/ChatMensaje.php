<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMensaje extends Model
{
    protected $table = 'chat_mensaje';

    public $timestamps = false;

    protected $attributes = ['tipo' => 'TEXTO'];

    protected $fillable = ['chat_id', 'autor_tipo', 'autor_id', 'tipo', 'texto', 'adjunto_url', 'enviado_en', 'leido_en'];

    protected function casts(): array
    {
        return ['enviado_en' => 'datetime', 'leido_en' => 'datetime'];
    }

    public function chat(): BelongsTo
    {
        return $this->belongsTo(Chat::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autor_id');
    }
}
