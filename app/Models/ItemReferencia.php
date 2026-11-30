<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemReferencia extends Model
{
    protected $table = 'item_referencias_proveedor';

    /**
     * Esta tabla vive en la BD principal de la app. Si no se fija la conexión,
     * al usarla desde Item::referenciasProveedor() Laravel hereda la conexión
     * remota (mysql_remote) del modelo padre y no encuentra la tabla.
     */
    public function getConnectionName(): ?string
    {
        return config('database.default');
    }

    protected $fillable = [
        'item_id',
        'proveedor_id',
        'referencia',
        'unidad_proveedor',
        'factor_conversion',
        'precio_unitario',
    ];

    protected function casts(): array
    {
        return [
            'factor_conversion' => 'decimal:4',
            'precio_unitario'   => 'decimal:2',
        ];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /**
     * Item (BD remota) al que equivale esta referencia.
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id', 'ID');
    }

    /**
     * Busca el item equivalente a la referencia de un proveedor.
     */
    public static function equivalente(int $proveedorId, string $referencia): ?self
    {
        return static::where('proveedor_id', $proveedorId)
            ->where('referencia', trim($referencia))
            ->first();
    }
}
