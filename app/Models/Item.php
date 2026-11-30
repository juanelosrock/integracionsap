<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $connection = 'mysql_remote';
    protected $table = 'items';
    protected $primaryKey = 'ID';

    public $timestamps = false;

    protected $fillable = [
        'codarticulo',
        'descripcion',
        'unidadmedida',
        'refproveedor',
        'sector_sap',
        'ref_sap',
        'ultimocoste',
    ];

    /**
     * Referencias con que cada proveedor identifica este item (BD local).
     */
    public function referenciasProveedor(): HasMany
    {
        return $this->hasMany(ItemReferencia::class, 'item_id', 'ID');
    }

    protected function casts(): array
    {
        return [
            'ultimocoste' => 'decimal:2',
        ];
    }
}
