<?php

namespace App\Models;

use App\Support\CrmStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pessoa que passou por alguma plataforma de venda (comprou, abandonou carrinho, pediu reembolso...).
 */
class CrmContact extends Model
{
    protected $fillable = [
        'email', 'name', 'phone', 'user_id', 'last_status', 'last_event_type', 'last_provider',
        'last_product_name', 'last_event_at', 'follow_up_status', 'contacted_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'last_event_at' => 'datetime',
            'contacted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    public function statusLabel(): string
    {
        return CrmStatus::label($this->last_status);
    }

    /** Link do WhatsApp; número sem DDI ganha o 55 do Brasil. */
    public function whatsappUrl(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $this->phone);

        if ($digits === '' || strlen($digits) < 10) {
            return null;
        }

        if (strlen($digits) <= 11) {
            $digits = '55'.$digits;
        }

        $firstName = trim(strtok((string) $this->name, ' ') ?: '');
        $message = trim("Olá {$firstName}, tudo bem? Aqui é da Vencendo Concursos.");

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($message);
    }
}
