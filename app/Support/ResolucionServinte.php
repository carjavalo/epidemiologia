<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Decide a que atencion (episodio) de SERVINTE pertenece un registro de
 * microbiologia, y por que.
 *
 * Hay dos preguntas distintas y conviene no confundirlas, porque una se
 * puede contestar hoy y la otra no:
 *
 *   1. IDENTIDAD — "¿cual es la historia clinica real de este paciente?"
 *      Solo necesita el documento. No depende de fechas. Funciona ya.
 *
 *   2. ANCLAJE — "¿en que servicio estaba, que antibioticos recibia?"
 *      Necesita saber en que atencion ocurrio la muestra, y para eso hace
 *      falta que el extracto cubra la fecha de la toma. Con el extracto del
 *      1-16 de octubre de 2026 esto da cero, porque los datos de
 *      epidemiologia van de junio de 2025 a julio de 2026: no se solapan.
 *
 * Nada se adivina en silencio. Cuando no se puede resolver, queda escrito el
 * motivo exacto en servintec_resoluciones y la pagina muestra el pendiente.
 */
class ResolucionServinte
{
    /**
     * Tope de dias para aceptar el episodio anterior mas cercano cuando la
     * fecha de toma no cae dentro de ninguna ventana.
     *
     * Es una decision de politica, no un numero medido: con el extracto
     * actual no hay ni un caso de este tipo para calibrarlo. Siete dias
     * cubre el desfase tipico entre la toma y el registro sin llegar a
     * atribuir a una atencion una muestra que es claramente de otra.
     * Todo lo que pase de aqui queda como pendiente, no como dato aproximado.
     */
    public const DIAS_TOLERANCIA = 7;

    /** Indice documento => episodios, solo cuando se precarga para un lote. */
    private ?array $indice = null;

    /** Fecha de corte del ultimo extracto cargado. */
    private ?string $corte = null;

    private ?int $cargaId = null;

    /**
     * @param bool $precargar true para procesos por lotes (carga los ~22.000
     *                        episodios una vez); false para una consulta suelta
     *                        desde un controlador (consulta por indice).
     */
    public function __construct(bool $precargar = false)
    {
        $carga = DB::table('servintec_cargas')
            ->where('estado', 'completada')
            ->latest('id')
            ->first();

        $this->cargaId = $carga?->id;
        $this->corte   = $carga?->corte_hasta;

        if ($precargar) {
            $this->precargarIndice();
        }
    }

    public function cargaId(): ?int
    {
        return $this->cargaId;
    }

    public function corte(): ?string
    {
        return $this->corte;
    }

    public function hayExtracto(): bool
    {
        return $this->cargaId !== null;
    }

    // ── 1. identidad: no depende de la fecha ────────────────────────────

    /**
     * Historia clinica real del paciente segun SERVINTE.
     *
     * @return array{historia:?string, historias:array<string>, ambiguo:bool, episodios:int}|null
     *         null si el documento no sirve o no esta en el extracto
     */
    public function identidad(?string $documento): ?array
    {
        $doc = Identidad::documentoCruzable($documento);

        if ($doc === null) {
            return null;
        }

        $episodios = $this->episodiosDe($doc);

        if ($episodios === []) {
            return null;
        }

        $historias = array_values(array_unique(array_filter(
            array_map(fn ($e) => $e->historia, $episodios)
        )));

        return [
            // Si hay una sola historia es la buena. Si hay varias el documento
            // esta duplicado en SERVINTE (se midio: 1 caso en 15.385) y la
            // decision la toma una persona, no el programa.
            'historia'  => count($historias) === 1 ? $historias[0] : null,
            'historias' => $historias,
            'ambiguo'   => count($historias) > 1,
            'episodios' => count($episodios),
        ];
    }

    // ── 2. anclaje: necesita la fecha ───────────────────────────────────

    /**
     * Amarra una muestra a un episodio.
     *
     * @return array{estado:string, motivo:?string, confianza:?string,
     *               episodio:?string, historia:?string, dias:?int,
     *               n_candidatos:int, candidatos:array}
     */
    public function anclar(?string $documento, ?string $fechaToma): array
    {
        if (trim((string) $documento) === '') {
            return $this->pendiente('sin_documento');
        }

        $doc = Identidad::documentoCruzable($documento);

        if ($doc === null) {
            return $this->pendiente('documento_corto');
        }

        $episodios = $this->episodiosDe($doc);

        if ($episodios === []) {
            return $this->pendiente('fuera_de_extracto');
        }

        $toma = $this->soloFecha($fechaToma);

        if ($toma === null) {
            // El paciente si esta: la identidad se puede recuperar igual,
            // pero sin fecha no hay forma de saber en que atencion fue.
            return $this->pendiente('sin_fecha', $episodios);
        }

        $contienen = [];
        $previos = [];
        $posteriores = [];
        $sinFecha = [];

        foreach ($episodios as $ep) {
            if ($ep->fecha_desde === null) {
                $sinFecha[] = $ep;
                continue;
            }

            $desde = $this->soloFecha($ep->fecha_desde);
            $hasta = $this->hastaEfectivo($ep);

            if ($toma >= $desde && $toma <= $hasta) {
                $contienen[] = $ep;
            } elseif ($hasta < $toma) {
                $previos[] = $ep;
            } else {
                $posteriores[] = $ep;
            }
        }

        // Caso ideal: la fecha de toma cae dentro de una sola atencion.
        if (count($contienen) === 1) {
            return $this->resuelto($contienen[0], 'exacta', 0, $episodios);
        }

        // Varias atenciones abiertas el mismo dia: lo decide una persona.
        if (count($contienen) > 1) {
            return $this->pendiente('varios_episodios', $episodios, 'ambiguo');
        }

        // Segunda opcion: la atencion anterior mas cercana, si esta cerca.
        if ($previos !== []) {
            usort($previos, fn ($a, $b) => strcmp(
                (string) $this->hastaEfectivo($b),
                (string) $this->hastaEfectivo($a)
            ));

            $mejor = $previos[0];
            $dias = (int) round(
                (strtotime($toma) - strtotime($this->hastaEfectivo($mejor))) / 86400
            );

            if ($dias <= self::DIAS_TOLERANCIA) {
                return $this->resuelto($mejor, 'aproximada', $dias, $episodios);
            }

            return $this->pendiente('previo_lejano', $episodios);
        }

        // El paciente esta en el extracto, pero sus atenciones son posteriores
        // a la muestra. Es el caso masivo con el extracto actual.
        if ($posteriores !== []) {
            return $this->pendiente('solo_posterior', $episodios);
        }

        return $this->pendiente('episodio_sin_fecha', $episodios);
    }

    // ── apoyo ───────────────────────────────────────────────────────────

    /**
     * Un episodio abierto al corte seguia vigente cuando se extrajo la
     * informacion, asi que su ventana se extiende hasta la fecha de corte.
     * Sin esto, una muestra tomada el ultimo dia del extracto quedaria fuera.
     */
    private function hastaEfectivo(object $ep): ?string
    {
        $hasta = $this->soloFecha($ep->fecha_hasta ?? null);

        if ($ep->abierto_al_corte && $this->corte !== null) {
            $corte = $this->soloFecha($this->corte);

            return ($hasta === null || $corte > $hasta) ? $corte : $hasta;
        }

        return $hasta;
    }

    /** @return array<object> */
    private function episodiosDe(string $doc): array
    {
        if ($this->indice !== null) {
            return $this->indice[$doc] ?? [];
        }

        return DB::table('servintec_episodios')
            ->where('documento_norm', $doc)
            ->orderBy('fecha_desde')
            ->get()
            ->all();
    }

    private function precargarIndice(): void
    {
        $this->indice = [];

        DB::table('servintec_episodios')
            ->select('episodio', 'documento_norm', 'historia', 'fecha_desde',
                     'fecha_hasta', 'abierto_al_corte', 'servicio_actual',
                     'servicio_ingreso', 'tiene_movimiento')
            ->whereNotNull('documento_norm')
            ->orderBy('fecha_desde')
            ->chunk(5000, function ($filas) {
                foreach ($filas as $f) {
                    $this->indice[$f->documento_norm][] = $f;
                }
            });
    }

    private function soloFecha(mixed $valor): ?string
    {
        $texto = trim((string) ($valor ?? ''));

        return $texto === '' ? null : substr($texto, 0, 10);
    }

    /** @param array<object> $candidatos */
    private function resuelto(object $ep, string $confianza, int $dias, array $candidatos): array
    {
        return [
            'estado'       => 'resuelto',
            'motivo'       => null,
            'confianza'    => $confianza,
            'episodio'     => $ep->episodio,
            'historia'     => $ep->historia,
            'dias'         => $dias,
            'n_candidatos' => count($candidatos),
            'candidatos'   => $this->resumirCandidatos($candidatos),
        ];
    }

    /** @param array<object> $candidatos */
    private function pendiente(string $motivo, array $candidatos = [], string $estado = 'pendiente'): array
    {
        return [
            'estado'       => $estado,
            'motivo'       => $motivo,
            'confianza'    => null,
            'episodio'     => null,
            'historia'     => null,
            'dias'         => null,
            'n_candidatos' => count($candidatos),
            'candidatos'   => $this->resumirCandidatos($candidatos),
        ];
    }

    /**
     * Resumen corto de los episodios que se consideraron, para poder auditar
     * la decision despues sin volver a calcularla.
     *
     * @param array<object> $candidatos
     */
    private function resumirCandidatos(array $candidatos): array
    {
        return array_map(fn ($e) => [
            'episodio' => $e->episodio,
            'historia' => $e->historia,
            'desde'    => $this->soloFecha($e->fecha_desde ?? null),
            'hasta'    => $this->soloFecha($e->fecha_hasta ?? null),
            'servicio' => $e->servicio_actual ?? null,
        ], array_slice($candidatos, 0, 10));
    }

    /**
     * Texto que se puede mostrar al usuario para cada motivo de pendiente.
     * Vive aqui para que la pagina y los reportes digan lo mismo.
     */
    public static function explicacion(?string $motivo): string
    {
        return match ($motivo) {
            'sin_documento'      => 'El registro no tiene documento de identidad.',
            'documento_corto'    => 'El documento es demasiado corto para buscarlo sin riesgo de confundir pacientes.',
            'fuera_de_extracto'  => 'El paciente no aparece en el extracto de Servinte cargado.',
            'sin_fecha'          => 'El registro no tiene fecha de toma de muestra, asi que no se puede saber a que atencion corresponde.',
            'solo_posterior'     => 'El paciente si esta en Servinte, pero sus atenciones son posteriores a la muestra. Falta un extracto que cubra la fecha de la toma.',
            'previo_lejano'      => 'La atencion mas cercana termino hace mas de '.self::DIAS_TOLERANCIA.' dias; atribuirle la muestra seria inventar.',
            'varios_episodios'   => 'Hay mas de una atencion abierta en la fecha de la muestra: lo debe decidir una persona.',
            'episodio_sin_fecha' => 'Las atenciones del paciente no tienen ninguna fecha en el extracto.',
            default              => 'Sin resolver.',
        };
    }
}
