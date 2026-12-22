<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Reglas de conteo del módulo de indicadores (clave => valor JSON).
 * Los valores por defecto están en App\Support\Indicadores::REGLAS.
 */
class IndicadorRegla extends Model
{
    protected $table = 'indicador_reglas';

    protected $fillable = ['clave', 'valor'];

    protected $casts = ['valor' => 'array'];

    public static function guardar(string $clave, mixed $valor): void
    {
        static::updateOrCreate(['clave' => $clave], ['valor' => $valor]);
    }
}
