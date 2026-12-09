<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Documento extends Model
{
    protected $table = 'documentos';

    protected $fillable = [
        'numero',
        'fecha',
        'proveedor_id',
        'codigo_tienda',
        'nombre_tienda',
        'estado',
        'observaciones',
        'created_by',
        'documento_origen_id',
        'sap_http_code',
        'sap_payload',
        'sap_respuesta',
        'sap_enviado_at',
        'mm_documento',
        'mm_anio',
        'mm_http_code',
        'mm_payload',
        'mm_respuesta',
        'mm_enviado_at',
    ];

    protected function casts(): array
    {
        return [
            'fecha'          => 'date',
            'sap_payload'    => 'array',
            'sap_respuesta'  => 'array',
            'sap_enviado_at' => 'datetime',
            'mm_payload'     => 'array',
            'mm_respuesta'   => 'array',
            'mm_enviado_at'  => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Documento $doc) {
            $doc->numero = static::generarNumero();
        });
    }

    public static function generarNumero(): string
    {
        $anio   = now()->year;
        $ultimo = static::whereYear('created_at', $anio)->max('id') ?? 0;
        return 'DOC-' . $anio . '-' . str_pad($ultimo + 1, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Nº de pedido de compra que SAP devolvió al integrar el documento (paso 1).
     */
    public function getPedidoSapAttribute(): ?string
    {
        $pedido = $this->sap_respuesta['PurchaseOrder'] ?? null;

        return $pedido !== null && $pedido !== '' ? (string) $pedido : null;
    }

    /**
     * El ingreso de mercancía (paso 2) cuenta como registrado solo si SAP respondió
     * con éxito y sin un cuerpo de error.
     */
    public function ingresoRegistrado(): bool
    {
        $codigo = $this->mm_http_code;

        return $codigo !== null
            && $codigo >= 200 && $codigo < 300
            && ! isset($this->mm_respuesta['error']);
    }

    /**
     * Un documento de diferencia nace de otro (el original) cuando su cantidad y lo recibido
     * no coinciden. Los documentos de diferencia no generan diferencias a su vez.
     */
    public function esDiferencia(): bool
    {
        return $this->documento_origen_id !== null;
    }

    /** Documento original del que sale esta diferencia. */
    public function origen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'documento_origen_id');
    }

    /** Documento de diferencia generado a partir de este (si ya se creó). */
    public function documentoDiferencia(): HasOne
    {
        return $this->hasOne(self::class, 'documento_origen_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DocumentoItem::class);
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getEstadoBadgeClass(): string
    {
        return match($this->estado) {
            'confirmado' => 'bg-blue-100 text-blue-800',
            'enviado'    => 'bg-green-100 text-green-800',
            default      => 'bg-yellow-100 text-yellow-800',
        };
    }
}
