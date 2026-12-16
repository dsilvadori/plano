<?php

namespace App\Models;

use App\Webhooks\Drivers\GenericDriver;
use App\Webhooks\Drivers\GreennDriver;
use App\Webhooks\Drivers\TutoryDriver;
use App\Webhooks\Drivers\WebhookDriver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * URL de webhook criada no admin para uma plataforma de vendas.
 * O token secreto na URL é o que autentica a chamada.
 */
class WebhookEndpoint extends Model
{
    /** Formatos de payload que a plataforma sabe ler. Novo formato = nova classe aqui. */
    public const DRIVERS = [
        'greenn' => ['label' => 'Greenn', 'class' => GreennDriver::class],
        'tutory' => ['label' => 'Tutory', 'class' => TutoryDriver::class],
        'generic' => ['label' => 'Genérico (JSON padrão)', 'class' => GenericDriver::class],
    ];

    protected $fillable = ['name', 'slug', 'driver', 'token', 'is_active', 'last_received_at'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_received_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (WebhookEndpoint $endpoint): void {
            $endpoint->token = $endpoint->token ?: self::newToken();
            $endpoint->slug = $endpoint->slug ?: self::uniqueSlug($endpoint->name);
            $endpoint->driver = $endpoint->driver ?: self::guessDriver($endpoint->name);
        });
    }

    public static function driverOptions(): array
    {
        return collect(self::DRIVERS)->map(fn (array $driver): string => $driver['label'])->all();
    }

    /** "Greenn" já cai no formato Greenn; plataforma desconhecida usa o genérico. */
    public static function guessDriver(?string $name): string
    {
        $slug = Str::slug((string) $name);

        foreach (array_keys(self::DRIVERS) as $driver) {
            if ($driver !== 'generic' && Str::contains($slug, $driver)) {
                return $driver;
            }
        }

        return 'generic';
    }

    public static function newToken(): string
    {
        return Str::random(40);
    }

    public static function uniqueSlug(?string $name): string
    {
        $base = Str::slug((string) $name) ?: 'plataforma';
        $slug = $base;
        $suffix = 2;

        while (self::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    public function driverInstance(): WebhookDriver
    {
        return app(self::DRIVERS[$this->driver]['class'] ?? GenericDriver::class);
    }

    public function driverLabel(): string
    {
        return self::DRIVERS[$this->driver]['label'] ?? $this->driver;
    }

    public function url(): string
    {
        return route('webhooks.endpoint', ['token' => $this->token]);
    }

    public function regenerateToken(): void
    {
        $this->forceFill(['token' => self::newToken()])->save();
    }

    public function events(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }
}
