<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Mes cerrado de una sede: su captura ya no se edita ni se reimporta.
 */
class IndicadorCierre extends Model
{
    protected $table = 'indicador_cierres';

    protected $fillable = ['sede', 'anio', 'mes', 'cerrado_por'];

    public static function estaCerrado(string $sede, int $anio, int $mes): bool
    {
        return static::where(compact('sede', 'anio', 'mes'))->exists();
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }
}
