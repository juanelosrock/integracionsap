<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoItem extends Model
{
    protected $table = 'documento_items';

    protected $fillable = [
        'documento_id',
        'item_origen_id',
        'item_id',
        'codarticulo',
        'descripcion',
        'unidadmedida',
        'cantidad',
        'recibido',
        'diferencia',
    ];

    protected function casts(): array
    {
        return [
            'cantidad'   => 'decimal:2',
            'recibido'   => 'decimal:2',
            'diferencia' => 'decimal:2',
        ];
    }

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    /** En un documento de diferencia: la línea del documento original de la que sale. */
    public function itemOrigen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'item_origen_id');
    }
}
