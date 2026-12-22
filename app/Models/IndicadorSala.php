<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Una fila de las hojas de indicadores: un servicio de una sede, con su orden,
 * sus grupos de totales y su historial de camas instaladas.
 */
class IndicadorSala extends Model
{
    protected $table = 'indicador_salas';

    protected $fillable = ['nombre', 'sede', 'orden', 'grupos', 'usa_dispositivos', 'activo'];

    protected $casts = [
        'grupos'           => 'array',
        'usa_dispositivos' => 'boolean',
        'activo'           => 'boolean',
        'orden'            => 'integer',
    ];

    public function capacidades()
    {
        return $this->hasMany(IndicadorCapacidad::class, 'sala_id')->orderBy('vigente_desde');
    }

    public function scopeDeSede(Builder $q, string $sede): Builder
    {
        return $q->where('sede', $sede)->orderBy('orden')->orderBy('nombre');
    }

    public function enGrupo(string $grupo): bool
    {
        return in_array($grupo, $this->grupos ?? [], true);
    }
}
